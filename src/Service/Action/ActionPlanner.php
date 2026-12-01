<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Entity\Action;
use App\Entity\ActionTriggerLog;
use App\Entity\AttentionItem;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Language;
use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\Core\AttentionService;
use App\Service\Core\LookupService;
use App\Service\Core\UserClock;
use App\Service\Versioning\VersionRef;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Plans the actions a trigger matched (contracts C5, C16, C17).
 *
 * {@see planJob()} is the work of one `action_plan` job. It runs inside the transaction in which the runner claimed the
 * job, so the claim, the jobs, the trigger-log rows, the counts and assignments of the draws and the job's own `done`
 * are committed together or not at all (rev. 6, F361). For every action the trigger pinned it
 *
 *  1. reads the action as the pinned version had it (never the live row, rule 5.6b),
 *  2. reads the submitted values from the record version that triggered it (`record_ref`),
 *  3. writes the trigger-log row (one per plan job and action; a retry rewrites it),
 *  4. evaluates the action's condition, resolves the recipients, draws the arm of a randomized action,
 *  5. lets {@see ActionSchedulerService} create the jobs, and
 *  6. records what happened (planned or not, why, block by block, with the values every condition was judged on).
 *
 * An exception from any step leaves nothing behind; the caller turns it into a retry ({@see ActionJobExecutor}).
 *
 * {@see dryRun()} does the same for the current version of one action and writes nothing at all.
 */
final class ActionPlanner
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ActionRevisionService $revisions,
        private readonly ActionConfigRuntimeService $configRuntime,
        private readonly ActionRecipientResolverService $recipients,
        private readonly ActionConditionEvaluatorService $conditions,
        private readonly ActionCleanupService $cleanup,
        private readonly ActionSchedulerService $scheduler,
        private readonly ActionContextBuilderService $contextBuilder,
        private readonly ActionRandomizer $randomizer,
        private readonly DataRevisionService $records,
        private readonly AttentionService $attention,
        private readonly UserClock $clock,
    ) {
    }

    /**
     * Plan every action the job pinned. Runs inside the claim transaction of the job.
     *
     * @throws \Throwable whatever goes wrong; the caller rolls everything back and schedules the retry
     */
    public function planJob(ScheduledJob $planJob): void
    {
        $request = ActionPlanRequest::fromConfig($planJob->getConfig() ?? []);

        foreach ($request->pins as $pin) {
            $reference = VersionRef::parse($pin['action_ref']);
            if ($reference === null || $reference['kind'] !== 'action') {
                throw new \RuntimeException('The planning job names a malformed action reference.');
            }
            $snapshot = $this->revisions->snapshotAt($reference['id'], $reference['version']);
            $this->planSnapshot($request, $snapshot, $pin['paused'], $planJob, false);
        }
    }

    /**
     * What the current version of an action would do for the given inputs, without writing anything (contract C5).
     *
     * @return array<string, mixed> the `TriggerOutcome`, each previewed job in `blocks[].jobs[].preview`
     */
    public function dryRun(int $actionId, ?int $userId, ?string $recordRef): array
    {
        $snapshot = $this->revisions->current($actionId);
        if ($snapshot === null) {
            throw new \RuntimeException('The action does not exist.');
        }

        $recordId = null;
        if ($recordRef !== null) {
            $parsed = VersionRef::parse($recordRef);
            $recordId = $parsed !== null && $parsed['kind'] === 'record' ? $parsed['id'] : null;
        }

        $request = new ActionPlanRequest(
            $snapshot->trigger,
            $snapshot->dataTableId,
            $recordRef,
            $recordId,
            $userId,
            [],
            [],
            LookupService::TRANSACTION_BY_BY_USER,
        );

        return $this->planSnapshot($request, $snapshot, $snapshot->paused, null, true);
    }

    /**
     * The trigger context of a job that was planned earlier: the values of the record version the job names and the
     * participant it is about. "Apply text" (C5) renders the new texts of a queued job against it.
     */
    public function contextOfJob(ScheduledJob $job, ActionSnapshot $snapshot): ActionTriggerContext
    {
        $recordRef = $job->getRecordRef();
        $parsed = $recordRef !== null ? VersionRef::parse($recordRef) : null;
        $recordId = $parsed !== null && $parsed['kind'] === 'record' ? $parsed['id'] : null;
        $request = new ActionPlanRequest(
            $snapshot->trigger,
            $snapshot->dataTableId,
            $recordRef,
            $recordId,
            $job->getSubjectUser()?->getId(),
            [],
            [],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
        );
        $table = $request->tableId !== null ? $this->entityManager->find(DataTable::class, $request->tableId) : null;
        $row = $request->recordId !== null ? $this->entityManager->find(DataRow::class, $request->recordId) : null;

        return $this->contextBuilder->build(
            $table,
            $row,
            $this->valuesOf($request),
            $request->trigger,
            $request->subjectUserId,
            $request->transactionBy,
            $request->recordRef,
            $request->context,
        );
    }

    /**
     * @return array<string, mixed> the trigger outcome
     */
    private function planSnapshot(ActionPlanRequest $request, ActionSnapshot $snapshot, bool $pausedAtEvent, ?ScheduledJob $planJob, bool $dryRun): array
    {
        $log = null;
        if (!$dryRun) {
            $log = $this->triggerLog($request, $snapshot, $planJob);
        }

        $outcome = $this->plan($request, $snapshot, $pausedAtEvent, $log, $dryRun);

        if ($log !== null) {
            $log->setOutcome($outcome);
            $this->entityManager->flush();
        }

        return $outcome;
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(ActionPlanRequest $request, ActionSnapshot $snapshot, bool $paused, ?ActionTriggerLog $log, bool $dryRun): array
    {
        if ($paused) {
            return ['planned' => false, 'reason' => 'paused', 'blocks' => []];
        }

        $values = $this->valuesOf($request);
        $table = $request->tableId !== null ? $this->entityManager->find(DataTable::class, $request->tableId) : null;
        $row = $request->recordId !== null ? $this->entityManager->find(DataRow::class, $request->recordId) : null;
        $context = $this->contextBuilder->build(
            $table,
            $row,
            $values,
            $request->trigger,
            $request->subjectUserId,
            $request->transactionBy,
            $request->recordRef,
            $request->context,
        );

        $runtimeConfig = $this->configRuntime->buildRuntimeConfig($snapshot->config, $values);
        if ($runtimeConfig === []) {
            return ['planned' => false, 'reason' => 'error', 'blocks' => []];
        }

        $root = $this->conditions->evaluate($this->conditionOf($runtimeConfig[ActionConfig::CONDITION] ?? null), $request->subjectUserId, 'action.root');
        if (!$root->passed) {
            $outcome = ['planned' => false, 'reason' => $root->isError() ? 'condition_error' : 'condition_false', 'blocks' => []];
            if ($root->inputs !== []) {
                $outcome['inputs'] = $root->inputs;
            }

            return $outcome;
        }

        $action = $this->entityManager->getReference(Action::class, $snapshot->id);
        if (!$dryRun && $action instanceof Action) {
            if (
                ($runtimeConfig[ActionConfig::CLEAR_EXISTING_JOBS_FOR_RECORD_AND_ACTION] ?? false) === true
                && $request->recordId !== null
                && in_array($request->trigger, [LookupService::ACTION_TRIGGER_TYPES_FINISHED, LookupService::ACTION_TRIGGER_TYPES_UPDATED], true)
            ) {
                $this->cleanup->deleteQueuedJobsForRecordAndAction($action, $request->recordId, LookupService::TRANSACTION_BY_BY_SYSTEM);
            }
            if (($runtimeConfig[ActionConfig::CLEAR_EXISTING_JOBS_FOR_ACTION] ?? false) === true) {
                $this->cleanup->deleteQueuedJobsForAction($action, $request->subjectUserId, LookupService::TRANSACTION_BY_BY_SYSTEM);
            }
        }

        $recipientUserIds = $this->recipients->resolve($runtimeConfig, $values, $request->subjectUserId);
        if ($recipientUserIds === []) {
            return ['planned' => false, 'reason' => 'no_recipient', 'blocks' => []];
        }

        $arm = null;
        $draw = null;
        if (ActionRandomizer::isRandomized($snapshot)) {
            $blockKeys = ActionKeyService::blockKeys($snapshot->config);
            $draw = $this->randomizer->pick($snapshot, $blockKeys, $request->subjectUserId, !$dryRun);
            $arm = array_values(array_intersect($draw->blockKeys, $blockKeys));
            if ($draw->blockKeys !== [] && $arm === []) {
                // The block the participant was assigned no longer exists in this version (a confirmed arm change, C17).
                return ['planned' => false, 'reason' => 'arm_removed', 'blocks' => [], 'arm' => $arm];
            }
        }

        $result = $this->scheduler->schedule($snapshot, $runtimeConfig, $context, $recipientUserIds, $arm, $dryRun, $log?->getId());

        $planned = $result->jobs !== [];
        $outcome = ['planned' => $planned, 'blocks' => $result->blocks];
        if (!$planned) {
            $outcome['reason'] = $result->reasons[0] ?? 'condition_false';
        }
        if ($arm !== null) {
            $outcome['arm'] = $arm;
        }

        if (!$dryRun) {
            $this->settleAttention($request, $snapshot, $result);
        }

        return $outcome;
    }

    /**
     * A missing or invalid record date is something a person has to fix (C13); it closes by itself when a later plan for the
     * same participant and action goes through.
     */
    private function settleAttention(ActionPlanRequest $request, ActionSnapshot $snapshot, ActionPlanResult $result): void
    {
        $cause = [
            'action_id' => $snapshot->id,
            'action_ref' => $snapshot->ref(),
            'record_ref' => $request->recordRef,
            'user_id' => $request->subjectUserId,
        ];

        $dateProblem = array_values(array_intersect($result->reasons, [ActionScheduleException::MISSING_RECORD_DATE, ActionScheduleException::INVALID_RECORD_DATE]));
        if ($dateProblem !== []) {
            $this->attention->open(AttentionItem::KIND_MISSING_RECORD_DATE, $cause, ['reason' => $dateProblem[0]]);

            return;
        }
        if ($result->jobs !== []) {
            $this->attention->closeCause(AttentionItem::KIND_MISSING_RECORD_DATE, $cause);
        }
    }

    /**
     * The trigger-log row of one action of one plan job: the one of an earlier attempt is rewritten (F291).
     */
    private function triggerLog(ActionPlanRequest $request, ActionSnapshot $snapshot, ?ScheduledJob $planJob): ActionTriggerLog
    {
        $action = $this->entityManager->getReference(Action::class, $snapshot->id);
        $log = null;
        if ($planJob?->getId() !== null) {
            $log = $this->entityManager->getRepository(ActionTriggerLog::class)->findOneBy([
                'planJobId' => $planJob->getId(),
                'action' => $action,
            ]);
        }
        if ($log === null) {
            $log = new ActionTriggerLog();
            $this->entityManager->persist($log);
        }

        $log->setAction($action instanceof Action ? $action : throw new \RuntimeException('The action does not exist.'));
        $log->setActionRef($snapshot->ref() ?? '');
        $log->setRecordRef($request->recordRef);
        $log->setUser($request->subjectUserId !== null ? $this->entityManager->getReference(User::class, $request->subjectUserId) : null);
        $log->setTrigger($request->trigger);
        $log->setOccurredAt($this->clock->realNow());
        $log->setPlanJobId($planJob?->getId());
        $log->setOutcome(['planned' => false, 'blocks' => []]);
        $this->entityManager->flush();

        return $log;
    }

    /**
     * The values the record held at the version that triggered the plan, in the shape the action runtime reads
     * (field key => value; a field kept per language is a list of `{language_id, value}`).
     *
     * @return array<string, mixed>
     */
    private function valuesOf(ActionPlanRequest $request): array
    {
        if ($request->recordId === null || $request->recordRef === null) {
            return [];
        }
        $reference = VersionRef::parse($request->recordRef);
        if ($reference === null || $reference['kind'] !== 'record') {
            return [];
        }

        $values = [];
        foreach ($this->records->stateAt($request->recordId, $reference['version']) as $part) {
            if ($part->languageId === null || $part->languageId === Language::INDEPENDENT_ID) {
                $values[$part->path] = $part->value;
                continue;
            }
            $existing = $values[$part->path] ?? [];
            $values[$part->path] = [...(is_array($existing) ? $existing : []), ['language_id' => $part->languageId, 'value' => $part->value]];
        }

        return $values;
    }

    /**
     * @return array<string, mixed>|string|null
     */
    private function conditionOf(mixed $condition): array|string|null
    {
        if ($condition === null || is_string($condition)) {
            return $condition;
        }
        if (!is_array($condition)) {
            return null;
        }
        $out = [];
        foreach ($condition as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }
}

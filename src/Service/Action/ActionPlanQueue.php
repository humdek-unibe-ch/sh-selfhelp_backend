<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Doctrine\AfterCommitConnection;
use App\Entity\Action;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Repository\ActionRepository;
use App\Repository\ScheduledJobRepository;
use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Service\Core\UserClock;
use App\Service\Versioning\VersionRef;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Queues the planning job of a trigger (contract C16, rule 6.2d).
 *
 * Whatever happens (a record is saved, a user joins or leaves a group, registers, stays away, a time of day comes) the
 * caller, still inside the transaction of the change, asks this class to queue one core job of type `action_plan`. The
 * job's config says what happened, to whom, with which record version, and which actions matched at that moment, each
 * pinned to the version it had then (`actions: [{action_ref, paused}]`): an action created, edited, paused or resumed
 * after the event does not change the plan, and a retry plans from the same versions. The planner
 * ({@see ActionPlanner}) runs the job right after the commit and, when that does not happen, the scheduler tick does.
 *
 * Before the job is queued, the cleanup that belongs to the event is done in the same transaction, so a plan queued
 * afterwards is never touched by it: the queued jobs of earlier triggers of a deleted record go (F335), a finished
 * form removes its reminders and applies the `form_finished` stop rules.
 */
final class ActionPlanQueue
{
    public function __construct(
        private readonly ActionRepository $actions,
        private readonly ActionRevisionService $revisions,
        private readonly JobSchedulerService $jobs,
        private readonly ScheduledJobExecutor $jobExecutor,
        private readonly ActionCleanupService $cleanup,
        private readonly ActionStopRuleService $stopRules,
        private readonly UserClock $clock,
        private readonly ScheduledJobRepository $scheduledJobs,
        private readonly LoggerInterface $logger,
        private readonly Connection $connection,
    ) {
    }

    /** When false, a queued plan is only queued: the scheduler tick runs it (tests and maintenance use this; true is normal). */
    private bool $runInProcess = true;

    /** Switch the in-process run after a commit on or off (see {@see runNow()}). */
    public function setRunInProcess(bool $enabled): void
    {
        $this->runInProcess = $enabled;
    }

    /**
     * Run planning jobs once the transaction that queued them has committed (at once when none is open), and never when it
     * rolled back: the way a hook inside someone else's transaction asks for the in-process run.
     *
     * @param list<int|null> $planJobIds
     */
    public function runAfterCommit(array $planJobIds, string $transactionBy): void
    {
        $ids = array_values(array_filter($planJobIds, static fn (?int $id): bool => $id !== null));
        if ($ids === []) {
            return;
        }

        $run = function () use ($ids, $transactionBy): void {
            foreach ($ids as $id) {
                $this->runNow($id, $transactionBy);
            }
        };
        if ($this->connection instanceof AfterCommitConnection) {
            $this->connection->afterCommit($run);

            return;
        }
        $run();
    }

    /**
     * Run a planning job in this process, right after the transaction that queued it committed, and then the jobs it made
     * that are already due (an "immediately" email goes out in the request that caused it).
     *
     * Nothing here is an error for the caller: a plan that fails stays queued with its retry (or is picked up by the
     * scheduler tick), and the record or membership change that caused it is already committed.
     */
    public function runNow(?int $planJobId, string $transactionBy): void
    {
        if ($planJobId === null || !$this->runInProcess) {
            return;
        }

        try {
            $plan = $this->jobExecutor->executeJob($planJobId, $transactionBy);
            if ($plan === false || $plan->getStatus()->getLookupCode() !== LookupService::SCHEDULED_JOBS_STATUS_DONE) {
                return;
            }
            foreach ($this->scheduledJobs->findDueJobIdsOfPlan($planJobId, $this->clock->realNow()) as $jobId) {
                $this->jobExecutor->executeJob($jobId, $transactionBy);
            }
        } catch (\Throwable $e) {
            $this->logger->error('A planning job could not be run right after its commit; the scheduler tick will run it', [
                'planJobId' => $planJobId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Queue the planning job of a record trigger.
     *
     * @return int|null the id of the planning job; null when no action matches (nothing is queued)
     */
    public function queueForRecord(
        DataTable $table,
        DataRow $row,
        string $trigger,
        string $recordRef,
        ?int $subjectUserId,
        string $transactionBy,
    ): ?int {
        $tableId = (int) $table->getId();
        $recordId = (int) $row->getId();

        if ($trigger === LookupService::ACTION_TRIGGER_TYPES_DELETED) {
            // F335: jobs (and unrun planning jobs) of EARLIER triggers of this record go; the plan queued below is newer.
            $this->cleanup->deleteQueuedJobsForRecord($recordId, $transactionBy);
        }
        if ($trigger === LookupService::ACTION_TRIGGER_TYPES_FINISHED && $subjectUserId !== null) {
            // Reminder cleanup for a completed form comes before the new chain is planned, so the new chain survives.
            $this->cleanup->deleteQueuedReminderJobsForUserAndTable($subjectUserId, $tableId, LookupService::TRANSACTION_BY_BY_SYSTEM);
            $this->stopRules->onFormFinished($tableId, $subjectUserId, LookupService::TRANSACTION_BY_BY_SYSTEM);
        }

        $actions = $this->actions->findByDataTableAndTrigger($table, $trigger);

        return $this->queue(
            new ActionPlanRequest($trigger, $tableId, $recordRef, $recordId, $subjectUserId, $this->pin($actions), [], $transactionBy),
            $table,
            $row,
        );
    }

    /**
     * Queue the planning job of a trigger that belongs to no record (a group change, a registration, the inactivity scan,
     * a time of day).
     *
     * @param list<Action>|null $actions the actions to plan; null: every live action of the trigger that matches the context
     * @param array<string, mixed> $context what the trigger adds: `group_id`, `period_key`, `local_date`
     *
     * @return int|null the id of the planning job; null when no action matches
     */
    public function queueForUser(
        string $trigger,
        ?int $subjectUserId,
        string $transactionBy,
        array $context = [],
        ?array $actions = null,
    ): ?int {
        $actions ??= array_values(array_filter(
            $this->actions->findLiveByTrigger($trigger),
            fn (Action $action): bool => $this->matches($action, $trigger, $context),
        ));

        return $this->queue(
            new ActionPlanRequest($trigger, null, null, null, $subjectUserId, $this->pin($actions), $context, $transactionBy),
            null,
            null,
        );
    }

    /**
     * Whether the action reacts to this event: a group trigger (and a registration) names the groups it reacts to (none named:
     * any group).
     *
     * @param array<string, mixed> $context
     */
    public function matches(Action $action, string $trigger, array $context): bool
    {
        $named = $this->groupIdsOf($action);
        if ($trigger === LookupService::ACTION_TRIGGER_TYPES_USER_REGISTERED) {
            // "Registered into one of these groups"; none named: any registration.
            if ($named === []) {
                return true;
            }
            $registeredInto = is_array($context['group_ids'] ?? null) ? array_map('intval', array_filter($context['group_ids'], 'is_numeric')) : [];

            return array_intersect($named, $registeredInto) !== [];
        }
        if ($trigger !== LookupService::ACTION_TRIGGER_TYPES_GROUP_JOINED && $trigger !== LookupService::ACTION_TRIGGER_TYPES_GROUP_LEFT) {
            return true;
        }
        if ($named === []) {
            return true;
        }

        return is_numeric($context['group_id'] ?? null) && in_array((int) $context['group_id'], $named, true);
    }

    /**
     * The group ids an action's `trigger_config` names.
     *
     * @return list<int>
     */
    public function groupIdsOf(Action $action): array
    {
        $ids = $action->getTriggerConfig()['group_ids'] ?? null;
        if (!is_array($ids)) {
            return [];
        }

        return array_values(array_map('intval', array_filter($ids, 'is_numeric')));
    }

    /**
     * @param iterable<Action> $actions
     * @return list<array{action_ref: string, paused: bool}>
     */
    private function pin(iterable $actions): array
    {
        $pins = [];
        foreach ($actions as $action) {
            $version = $this->revisions->ensureVersion((int) $action->getId());
            if ($version < 1) {
                continue;
            }
            $pins[] = ['action_ref' => VersionRef::action((int) $action->getId(), $version), 'paused' => $action->isPaused()];
        }

        return $pins;
    }

    private function queue(ActionPlanRequest $request, ?DataTable $table, ?DataRow $row): ?int
    {
        if ($request->pins === []) {
            return null;
        }

        $job = $this->jobs->scheduleJobStrict([
            'type' => LookupService::JOB_TYPES_ACTION_PLAN,
            'description' => 'Plan the actions of the "' . $request->trigger . '" trigger',
            'date_to_be_executed' => $this->clock->realNow(),
            'user_id' => $request->subjectUserId,
            'subject_user_id' => $request->subjectUserId,
            'dataTable' => $table,
            'dataRow' => $row,
            'record_ref' => $request->recordRef,
            'job_config' => $request->toConfig(),
        ], $request->transactionBy);

        return $job->getId();
    }
}

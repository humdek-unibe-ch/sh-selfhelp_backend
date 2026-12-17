<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Entity\AttentionItem;
use App\Entity\ScheduledJob;
use App\Service\Core\AttentionService;
use App\Service\Core\LookupService;
use App\Service\Core\Retention\RetentionCleanupService;
use App\Service\Core\ScheduledJobExecutionResult;
use App\Service\Core\UserClock;
use App\Service\Versioning\VersionRef;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs the three job types of the action runtime (contract C5, steps 3 and 7): the planning job of a trigger, the daily scan
 * for inactive participants and the frequent check for time triggers.
 *
 * {@see execute()} is called by the job runner inside the transaction in which it claimed the job, so a plan, the jobs it
 * created, its trigger-log rows and the job's own `done` stand or fall together (rev. 6, F361). When that transaction
 * fails, the runner rolls it back and calls {@see onPlanFailure()}, which writes the retry in a transaction of its own:
 * the attempt count in the job's config, a backoff, one trigger-log row `error` per pinned action, and, after the last
 * attempt, status `failed` with the error and a "needs attention" item.
 */
final class ActionJobExecutor
{
    /** A plan that fails this many times is `failed` and needs a person (contract: "after 5 failures"). */
    public const MAX_ATTEMPTS = 5;

    /** The first retry waits this long; every further one doubles it. */
    private const BACKOFF_SECONDS = 30;

    public function __construct(
        private readonly ActionPlanner $planner,
        private readonly ActionTriggerScanner $scanner,
        private readonly CoreRecurringJobs $recurring,
        private readonly EntityManagerInterface $entityManager,
        private readonly ActionRevisionService $revisions,
        private readonly AttentionService $attention,
        private readonly UserClock $clock,
        private readonly LoggerInterface $logger,
        private readonly RetentionCleanupService $retentionCleanup,
    ) {
    }

    /** Whether the job type is one this class runs. */
    public static function handles(string $jobType): bool
    {
        return in_array($jobType, [
            LookupService::JOB_TYPES_ACTION_PLAN,
            LookupService::JOB_TYPES_USER_INACTIVE_SCAN,
            LookupService::JOB_TYPES_TIME_TRIGGER,
            LookupService::JOB_TYPES_RETENTION_CLEANUP,
        ], true);
    }

    /**
     * Run the job. Any exception means nothing of it is kept.
     */
    public function execute(ScheduledJob $job): ScheduledJobExecutionResult
    {
        $type = $job->getJobType()->getLookupCode();

        switch ($type) {
            case LookupService::JOB_TYPES_ACTION_PLAN:
                $this->planner->planJob($job);

                return ScheduledJobExecutionResult::done('Planned');
            case LookupService::JOB_TYPES_USER_INACTIVE_SCAN:
                return ScheduledJobExecutionResult::done(sprintf('%d participant(s) triggered', $this->scanner->scanInactive()));
            case LookupService::JOB_TYPES_TIME_TRIGGER:
                return ScheduledJobExecutionResult::done(sprintf('%d participant(s) triggered', $this->scanner->scanTime()));
            case LookupService::JOB_TYPES_RETENTION_CLEANUP:
                $counts = $this->retentionCleanup->run($this->clock->realNow());
                $parts = [];
                foreach ($counts as $name => $count) {
                    $parts[] = $name . '=' . $count;
                }

                return ScheduledJobExecutionResult::done('retention_cleanup ' . implode(' ', $parts));
        }

        throw new \LogicException('Not a job type of the action runtime: ' . $type);
    }

    /**
     * Why a job of an action must not run any more, when a stop rule of the version it was planned with applies at the
     * moment it was due (the `date` rule, checked when the job runs, contract C5); null when it runs.
     */
    public function stopReason(ScheduledJob $job): ?string
    {
        $reference = $job->getActionRef() !== null ? VersionRef::parse($job->getActionRef()) : null;
        if ($reference === null || $reference['kind'] !== 'action') {
            return null;
        }

        try {
            $snapshot = $this->revisions->snapshotAt($reference['id'], $reference['version']);
        } catch (\Throwable) {
            return null;
        }

        $due = $job->getDateToBeExecuted();

        return ActionStopRuleService::isStoppedByDate($snapshot->config, $due) ? 'stopped' : null;
    }

    /** A run of a recurring core job ended: queue the next one. */
    public function requeueAfterRun(string $jobType): void
    {
        $this->recurring->requeueAfterRun($jobType);
    }

    /**
     * Write the consequence of a failed plan: a retry with backoff, or, after the last attempt, `failed` and an attention item.
     *
     * Called after the failed transaction was rolled back. It uses the database connection only (the entity manager may be
     * closed after a failed flush) and a transaction of its own.
     */
    public function onPlanFailure(int $jobId, \Throwable $error): void
    {
        $connection = $this->entityManager->getConnection();

        try {
            $connection->beginTransaction();

            $row = $connection->fetchAssociative(
                'SELECT config, id_actions FROM scheduled_jobs WHERE id = :id FOR UPDATE',
                ['id' => $jobId],
            );
            if ($row === false) {
                $connection->rollBack();

                return;
            }
            $config = [];
            $decoded = json_decode(is_string($row['config'] ?? null) ? $row['config'] : '{}', true);
            foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
                $config[(string) $key] = $value;
            }
            $request = ActionPlanRequest::fromConfig($config);
            $attempts = $request->attempt;
            $message = mb_substr($error->getMessage(), 0, 500);
            $final = $attempts >= self::MAX_ATTEMPTS;

            foreach ($request->pins as $pin) {
                $this->writeErrorLog($connection, $jobId, $request, $pin['action_ref']);
            }

            $config['attempts'] = $final ? $attempts : $attempts + 1;
            $config['last_error'] = $message;
            $encoded = json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $now = $this->clock->realNow();

            if ($final) {
                $connection->executeStatement(
                    "UPDATE scheduled_jobs
                        SET config = :config,
                            reason = 'planning_failed',
                            date_executed = :now,
                            date_started = NULL,
                            id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'failed')
                      WHERE id = :id",
                    ['config' => $encoded, 'now' => $now->format('Y-m-d H:i:s'), 'id' => $jobId],
                );
            } else {
                $backoff = self::BACKOFF_SECONDS * (2 ** ($attempts - 1));
                $connection->executeStatement(
                    "UPDATE scheduled_jobs
                        SET config = :config,
                            reason = 'planning_retry',
                            date_started = NULL,
                            date_to_be_executed = :due,
                            id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'queued')
                      WHERE id = :id",
                    ['config' => $encoded, 'due' => $now->modify('+' . $backoff . ' seconds')->format('Y-m-d H:i:s'), 'id' => $jobId],
                );
            }

            if ($final) {
                $this->attention->open(
                    AttentionItem::KIND_PLANNING_FAILED,
                    [
                        'action_id' => $this->firstActionId($request),
                        'action_ref' => $request->pins[0]['action_ref'] ?? null,
                        'record_ref' => $request->recordRef,
                        'user_id' => $request->subjectUserId,
                        'job_id' => $jobId,
                    ],
                    ['trigger' => $request->trigger, 'attempts' => $attempts],
                );
            }

            $connection->commit();
        } catch (\Throwable $inner) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->logger->error('Could not record the failure of a planning job', [
                'jobId' => $jobId,
                'error' => $error->getMessage(),
                'recordError' => $inner->getMessage(),
            ]);
        }
    }

    /** The trigger-log row `error` of one action of a failed plan (the retry rewrites it, F291). */
    private function writeErrorLog(Connection $connection, int $jobId, ActionPlanRequest $request, string $actionRef): void
    {
        $reference = VersionRef::parse($actionRef);
        if ($reference === null || $reference['kind'] !== 'action') {
            return;
        }
        $outcome = json_encode(['planned' => false, 'reason' => 'error', 'blocks' => []], JSON_THROW_ON_ERROR);
        $existing = $connection->fetchOne(
            'SELECT id FROM action_trigger_logs WHERE id_scheduled_jobs = :job AND id_actions = :action',
            ['job' => $jobId, 'action' => $reference['id']],
        );
        $now = $this->clock->realNow()->format('Y-m-d H:i:s');

        if ($existing !== false) {
            $connection->executeStatement(
                'UPDATE action_trigger_logs SET outcome = :outcome, occurred_at = :now WHERE id = :id',
                ['outcome' => $outcome, 'now' => $now, 'id' => $existing],
            );

            return;
        }

        $connection->insert('action_trigger_logs', [
            'id_actions' => $reference['id'],
            'action_ref' => $actionRef,
            'record_ref' => $request->recordRef,
            'id_users' => $request->subjectUserId,
            'trigger_type' => $request->trigger,
            'occurred_at' => $now,
            'outcome' => $outcome,
            'id_scheduled_jobs' => $jobId,
        ]);
    }

    private function firstActionId(ActionPlanRequest $request): ?int
    {
        $reference = isset($request->pins[0]) ? VersionRef::parse($request->pins[0]['action_ref']) : null;

        return $reference['id'] ?? null;
    }
}

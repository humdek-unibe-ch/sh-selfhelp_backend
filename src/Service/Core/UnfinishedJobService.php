<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\AttentionItem;
use App\Repository\ScheduledJobRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Ends a job whose run never finished (contracts C18, C22): the tick check for jobs left `running` too long, and the end of
 * a job whose process the runner had to stop at the timeout of its type.
 *
 * A job that sends may or may not have gone out, so it ends `delivery_unknown` and opens an attention item (marking it
 * `failed` would invite a second send); any other job ends `failed`. Every write is guarded by the status, so a job that
 * ended meanwhile is left as it is.
 */
class UnfinishedJobService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TransactionService $transactionService,
        private readonly LoggerInterface $logger,
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly UserClock $clock,
        private readonly AttentionService $attention,
        private readonly ScheduledJobDispatcher $dispatcher,
        private readonly RecurringJobRequeuer $recurring,
        private readonly ScheduledJobCacheInvalidator $invalidator,
    ) {
    }

    /**
     * Mark a job as failed with a reason, for a run that was stopped from outside: the
     * child process of a job ran over the timeout of its type (contract C22) and was killed.
     *
     * A killed run leaves no trace of its own: its transaction (the claim included) is rolled
     * back, so the job is queued again. This writes the end of the story: status `failed`,
     * the time, the reason in the transaction log (`Job executed: failed (timeout)`), and for a
     * recurring job the next run. A job that is already over (done, failed, skipped, cancelled,
     * deleted) is left alone.
     *
     * @param string $reason a short word, for example `timeout`
     *
     * @return bool true when this call marked the job as failed
     */
    public function failJob(int $jobId, string $reason, string $transactionBy): bool
    {
        $marked = false;
        try {
            $this->em->beginTransaction();

            $marked = $this->scheduledJobRepository->markFailedIfPending($jobId, \DateTime::createFromInterface($this->clock->realNow()));
            if ($marked) {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    $transactionBy,
                    'scheduled_jobs',
                    $jobId,
                    false,
                    'Job executed: failed (' . $reason . ')'
                );
                $this->invalidator->invalidateJobCache($jobId);
            }
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->em->rollback();
            $this->logger->error('Failed to mark job as failed', ['jobId' => $jobId, 'reason' => $reason, 'error' => $e->getMessage()]);

            return false;
        }

        if ($marked) {
            $this->recurring->queueNextRecurringRun($jobId);
        }

        return $marked;
    }

    /**
     * The tick check for jobs that were started and never finished (C18): a job of a sending type that stays `running`
     * longer than the limit becomes `delivery_unknown` (nothing ever sends it again by itself) and opens an attention item;
     * any other type becomes `failed` with reason `stale`. The planning job never reaches this rule: it commits its claim,
     * its plan and its end together.
     *
     * @return int how many jobs were marked
     */
    public function markStaleRunningJobs(int $staleAfterSeconds): int
    {
        $threshold = $this->clock->realNow()->modify('-' . max(1, $staleAfterSeconds) . ' seconds');
        $marked = 0;

        foreach ($this->scheduledJobRepository->findStaleRunningRows($threshold, LookupService::JOB_TYPES_ACTION_PLAN) as $row) {
            if ($this->markUnfinished($row['id'], $this->dispatcher->isSendingType($row['type']), 'stale', LookupService::TRANSACTION_BY_BY_CRON_JOB)) {
                ++$marked;
            }
        }

        return $marked;
    }

    /**
     * End a job whose process the runner had to stop because it ran over the timeout of its type (C22).
     *
     * A job that sends and was already claimed may or may not have gone out, so it is `delivery_unknown` exactly as when the
     * tick finds it left running (C18): marking it `failed` would invite a second send. Any other job, and a job that was never
     * claimed (nothing was sent), simply fails with the reason `timeout`.
     *
     * @return bool whether this call changed the job
     */
    public function endTimedOutJob(int $jobId, string $transactionBy): bool
    {
        $row = $this->em->getConnection()->fetchAssociative(
            "SELECT jt.lookup_code AS job_type, st.lookup_code AS status
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = 'jobTypes'
         INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = 'scheduledJobsStatus'
              WHERE sj.id = :id",
            ['id' => $jobId],
        );
        if (
            $row !== false
            && $row['status'] === LookupService::SCHEDULED_JOBS_STATUS_RUNNING
            && is_string($row['job_type'])
            && $this->dispatcher->isSendingType($row['job_type'])
        ) {
            return $this->markUnfinished($jobId, true, 'timeout', $transactionBy);
        }

        return $this->failJob($jobId, 'timeout', $transactionBy);
    }

    /**
     * Mark a job that is `running` and will never finish by itself: `delivery_unknown` with an attention item when it sends,
     * `failed` when it does not. Guarded by the status, so a job that ended meanwhile is left as it is.
     */
    private function markUnfinished(int $jobId, bool $sending, string $reason, string $transactionBy): bool
    {
        $code = $sending ? LookupService::SCHEDULED_JOBS_STATUS_DELIVERY_UNKNOWN : LookupService::SCHEDULED_JOBS_STATUS_FAILED;

        try {
            $this->em->beginTransaction();
            $changed = $this->em->getConnection()->executeStatement(
                "UPDATE scheduled_jobs
                    SET id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = :code),
                        date_executed = :now,
                        reason = :reason
                  WHERE id = :id
                    AND id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'running')",
                ['code' => $code, 'now' => $this->clock->realNow()->format('Y-m-d H:i:s'), 'reason' => $reason, 'id' => $jobId],
            );
            if ($changed > 0) {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    $transactionBy,
                    'scheduled_jobs',
                    $jobId,
                    false,
                    'Job executed: ' . $code . ' [' . $reason . '] (it was started and never finished)'
                );
                if ($sending) {
                    $this->attention->open(AttentionItem::KIND_DELIVERY_UNKNOWN, $this->attentionCauseOf($jobId), ['reason' => $reason]);
                }
                $this->invalidator->invalidateJobCache($jobId);
            }
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            $this->logger->error('Could not mark a running job that never finished', ['jobId' => $jobId, 'reason' => $reason, 'error' => $e->getMessage()]);

            return false;
        }

        if ($changed > 0 && !$sending) {
            $this->recurring->queueNextRecurringRun($jobId);
        }

        return $changed > 0;
    }

    /**
     * The cause an attention item of a job names (C13): the action, the person the job is about, the job.
     *
     * @return array{action_id: int|null, action_ref: string|null, record_ref: string|null, user_id: int|null, job_id: int}
     */
    private function attentionCauseOf(int $jobId): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT id_actions, action_ref, record_ref, COALESCE(id_subject_users, id_users) AS user_id FROM scheduled_jobs WHERE id = :id',
            ['id' => $jobId],
        );

        return [
            'action_id' => is_array($row) && is_numeric($row['id_actions'] ?? null) ? (int) $row['id_actions'] : null,
            'action_ref' => is_array($row) && is_string($row['action_ref'] ?? null) ? $row['action_ref'] : null,
            'record_ref' => is_array($row) && is_string($row['record_ref'] ?? null) ? $row['record_ref'] : null,
            'user_id' => is_array($row) && is_numeric($row['user_id'] ?? null) ? (int) $row['user_id'] : null,
            'job_id' => $jobId,
        ];
    }

    /** Roll the open transaction back, when there is one. */
    private function rollbackQuietly(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->rollback();
        }
    }
}

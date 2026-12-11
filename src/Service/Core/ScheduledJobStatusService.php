<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\AttentionItem;
use App\Entity\ScheduledJob;
use App\Exception\ServiceException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Changes the status of a job from outside its run, on somebody's request: an administrator cancels or deletes a job or
 * says what became of a delivery that is unknown (C18), and resuming a paused action skips the jobs it missed.
 *
 * Each change writes its audit line, closes the attention items whose cause is gone and clears the job's cache, as one
 * unit.
 */
class ScheduledJobStatusService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TransactionService $transactionService,
        private readonly LookupService $lookupService,
        private readonly LoggerInterface $logger,
        private readonly UserClock $clock,
        private readonly AttentionService $attention,
        private readonly JobSchedulerService $scheduler,
        private readonly ScheduledJobCacheInvalidator $invalidator,
    ) {
    }

    /**
     * Resolve a job whose delivery is unknown (C18). `sent`: somebody checked and it was delivered, the job becomes `done`.
     * `resend`: it queues again as the next attempt (the content of a redacted job is gone, so that is refused). Either way
     * the attention items of the job close and the audit row names the person and the note.
     *
     * @param string $outcome `sent` or `resend`
     *
     * @throws ServiceException 404 no such job; 409 `not_delivery_unknown`; 409 `job_redacted`; 400 `invalid_outcome`
     */
    public function resolveDelivery(int $jobId, string $outcome, string $note, ?int $byUserId, string $transactionBy): ScheduledJob
    {
        if (!in_array($outcome, ['sent', 'resend'], true)) {
            throw ServiceException::withText('invalid_outcome', 'The outcome must be "sent" or "resend".', Response::HTTP_BAD_REQUEST, ['reason' => 'invalid_outcome']);
        }

        try {
            $this->em->beginTransaction();

            // The row lock makes two administrators who resolve the same job at once act one after the other.
            $this->em->getConnection()->fetchOne('SELECT id FROM scheduled_jobs WHERE id = :id FOR UPDATE', ['id' => $jobId]);
            $job = $this->em->getRepository(ScheduledJob::class)->find($jobId);
            if (!$job instanceof ScheduledJob) {
                throw ServiceException::withText('scheduled_job_not_found', 'Scheduled job not found.', Response::HTTP_NOT_FOUND);
            }
            $this->em->refresh($job);
            if ($job->getStatus()->getLookupCode() !== LookupService::SCHEDULED_JOBS_STATUS_DELIVERY_UNKNOWN) {
                throw ServiceException::withText('not_delivery_unknown', 'The job is not waiting for a decision about its delivery.', Response::HTTP_CONFLICT, ['reason' => 'not_delivery_unknown']);
            }
            if ($outcome === 'resend' && $job->getRedactedAt() !== null) {
                throw ServiceException::withText('job_redacted', 'The content of the job was removed; it cannot be sent again.', Response::HTTP_CONFLICT, ['reason' => 'job_redacted']);
            }

            $now = $this->clock->realNow();
            if ($outcome === 'sent') {
                $status = $this->lookupService->findByTypeAndCode(LookupService::SCHEDULED_JOBS_STATUS, LookupService::SCHEDULED_JOBS_STATUS_DONE);
                $job->setReason('delivery_confirmed');
            } else {
                $status = $this->lookupService->findByTypeAndCode(LookupService::SCHEDULED_JOBS_STATUS, LookupService::SCHEDULED_JOBS_STATUS_QUEUED);
                $job->setAttempt($job->getAttempt() + 1);
                $job->setReason('resend');
                $job->setDateToBeExecuted($now);
                $job->setDateStarted(null);
                $job->setDateExecuted(null);
            }
            if ($status === null) {
                throw new \RuntimeException('Missing scheduled-job status lookup.');
            }
            $job->setStatus($status);
            $this->em->flush();

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                $transactionBy,
                'scheduled_jobs',
                $jobId,
                false,
                sprintf('Delivery resolved: %s (attempt %d). Note: %s', $outcome, $job->getAttempt(), mb_substr($note, 0, 500))
            );
            $this->attention->closeForJob($jobId, null, AttentionItem::RESOLUTION_HANDLED, $byUserId, $note);
            $this->invalidator->invalidateJobCache($jobId);

            $this->em->commit();
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw $e;
        }

        if ($outcome === 'resend') {
            $this->scheduler->wakeSchedulerWhenDue($job);
        }

        return $job;
    }

    /**
     * Cancel a scheduled job when it has not started execution yet.
     *
     * @param int $jobId
     *   The scheduled job id.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @return bool
     *   `true` on success, otherwise `false`.
     */
    public function cancelJob(int $jobId, string $transactionBy): bool
    {
        try {
            $this->em->beginTransaction();

            $job = $this->em->getRepository(ScheduledJob::class)->find($jobId);
            if (!$job) {
                throw new \RuntimeException('Job not found: ' . $jobId);
            }

            $currentStatus = $job->getStatus()->getLookupCode();
            if (in_array($currentStatus, [
                LookupService::SCHEDULED_JOBS_STATUS_RUNNING,
                LookupService::SCHEDULED_JOBS_STATUS_DONE,
                LookupService::SCHEDULED_JOBS_STATUS_FAILED,
            ], true)) {
                throw new \RuntimeException('Job cannot be cancelled in current status: ' . $currentStatus);
            }

            $cancelledStatus = $this->lookupService->findByTypeAndCode(
                LookupService::SCHEDULED_JOBS_STATUS,
                LookupService::SCHEDULED_JOBS_STATUS_CANCELLED
            );
            if ($cancelledStatus === null) {
                throw new \RuntimeException('Missing scheduled-job status lookup: ' . LookupService::SCHEDULED_JOBS_STATUS_CANCELLED);
            }
            $job->setStatus($cancelledStatus);
            $this->em->flush();

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                $transactionBy,
                'scheduled_jobs',
                $jobId,
                $job,
                'Job cancelled by user'
            );

            // The cause of an open "needs attention" item is gone with the job (C13).
            $this->attention->closeForJob($jobId);
            $this->invalidator->invalidateJobCache($jobId);
            $this->em->commit();

            return true;
        } catch (\Throwable $e) {
            $this->em->rollback();
            $this->logger->error('Failed to cancel job', [
                'jobId' => $jobId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Mark a scheduled job as deleted without physically removing it.
     *
     * @param int $jobId
     *   The scheduled job id.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @return bool
     *   `true` on success, otherwise `false`.
     */
    public function deleteJob(int $jobId, string $transactionBy): bool
    {
        try {
            $this->em->beginTransaction();

            $job = $this->em->getRepository(ScheduledJob::class)->find($jobId);
            if (!$job) {
                throw new \RuntimeException('Job not found: ' . $jobId);
            }

            $deletedStatus = $this->lookupService->findByTypeAndCode(
                LookupService::SCHEDULED_JOBS_STATUS,
                LookupService::SCHEDULED_JOBS_STATUS_DELETED
            );
            if ($deletedStatus === null) {
                throw new \RuntimeException('Missing scheduled-job status lookup: ' . LookupService::SCHEDULED_JOBS_STATUS_DELETED);
            }
            $job->setStatus($deletedStatus);
            $this->em->flush();

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                $transactionBy,
                'scheduled_jobs',
                $jobId,
                false,
                'Job marked as deleted'
            );

            // The cause of an open "needs attention" item is gone with the job (C13).
            $this->attention->closeForJob($jobId);
            $this->invalidator->invalidateJobCache($jobId);
            $this->em->commit();

            return true;
        } catch (\Throwable $e) {
            $this->em->rollback();
            $this->logger->error('Failed to delete job', [
                'jobId' => $jobId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * End a queued job that is overdue without running it: status `skipped` with the reason (`paused_skipped`: the editor
     * resumed a paused action and chose to skip what it missed). Guarded by the status, so a job the runner has claimed
     * meanwhile is left alone.
     *
     * @return bool whether the job was queued and is skipped now
     */
    public function skipQueuedJob(int $jobId, string $reason, string $transactionBy): bool
    {
        $skippedId = $this->lookupService->getLookupIdByCode(LookupService::SCHEDULED_JOBS_STATUS, LookupService::SCHEDULED_JOBS_STATUS_SKIPPED);
        $queuedId = $this->lookupService->getLookupIdByCode(LookupService::SCHEDULED_JOBS_STATUS, LookupService::SCHEDULED_JOBS_STATUS_QUEUED);
        if ($skippedId === null || $queuedId === null) {
            throw new \RuntimeException('Missing scheduled-job status lookup.');
        }

        $affected = (int) $this->em->getConnection()->executeStatement(
            'UPDATE scheduled_jobs SET id_job_status = :skipped, reason = :reason, date_executed = :now
              WHERE id = :id AND id_job_status = :queued',
            [
                'skipped' => $skippedId,
                'queued' => $queuedId,
                'reason' => $reason,
                'now' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'id' => $jobId,
            ],
        );
        if ($affected !== 1) {
            return false;
        }

        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_UPDATE,
            $transactionBy,
            'scheduled_jobs',
            $jobId,
            false,
            'Job skipped: queued [' . $reason . ']'
        );
        $this->invalidator->invalidateJobCache($jobId);

        return true;
    }

    /** Roll the open transaction back, when there is one. */
    private function rollbackQuietly(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->rollback();
        }
    }
}

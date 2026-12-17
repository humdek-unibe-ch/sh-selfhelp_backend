<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Action;

use App\Entity\Action;
use App\Entity\ScheduledJob;
use App\Repository\ScheduledJobRepository;
use App\Service\Core\AttentionService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Core\UserClock;

/**
 * Applies action-driven cleanup rules to queued scheduled jobs.
 *
 * Cleanup covers action-wide replacement, record-scoped replacement, deleted-record cleanup, reminder cancellation
 * after the target form has been completed, stop rules, and the cancel choice of an action edit or delete. A cancelled
 * job is never removed: it is marked deleted and says why (`reason`), so the job list and the audit still show it
 * (rule 5.6c).
 */
class ActionCleanupService
{
    /** The record the job was planned from was deleted. */
    public const REASON_RECORD_DELETED = 'record_deleted';

    /** The same action planned the job again for the same record or participant (`clear_existing_jobs_*`). */
    public const REASON_REPLACED = 'replaced';

    /** A stop rule of the action applied (the form was finished, the participant left the group). */
    public const REASON_STOPPED = 'stopped';

    /** The form it reminds of was completed. */
    public const REASON_FORM_COMPLETED = 'form_completed';

    /** The editor chose to cancel the queued jobs when the action was edited or deleted. */
    public const REASON_ACTION_CHANGED = 'action_changed';

    public function __construct(
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupService $lookupService,
        private readonly TransactionService $transactionService,
        private readonly AttentionService $attention,
        private readonly UserClock $userClock,
    ) {
    }

    /**
     * Delete queued jobs for a given action, optionally scoped to one user.
     *
     * @param Action $action
     *   The action whose queued jobs should be deleted.
     * @param int|null $userId
     *   Optional user restriction for the queued jobs being deleted.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     */
    public function deleteQueuedJobsForAction(Action $action, ?int $userId, string $transactionBy, string $reason = self::REASON_REPLACED): void
    {
        $jobs = $this->scheduledJobRepository->findQueuedJobsForAction((int) $action->getId(), $userId);
        $this->markJobsDeleted($jobs, $transactionBy, $reason);
    }

    /**
     * Delete queued jobs for one action and one data-row source record.
     *
     * @param Action $action
     *   The action whose queued jobs should be deleted.
     * @param int $recordId
     *   The data-row id linked to the queued jobs.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     */
    public function deleteQueuedJobsForRecordAndAction(Action $action, int $recordId, string $transactionBy): void
    {
        $jobs = $this->scheduledJobRepository->findQueuedJobsForActionAndRow((int) $action->getId(), $recordId);
        $this->markJobsDeleted($jobs, $transactionBy, self::REASON_REPLACED);
    }

    /**
     * Delete all queued jobs linked to a deleted source record: the jobs of EARLIER triggers, the planning jobs that
     * have not run yet included (F335). The planning job of the `deleted` trigger is queued after this runs, so it and
     * the jobs it plans are never cancelled by it.
     *
     * @param int $recordId
     *   The deleted data-row id.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     */
    public function deleteQueuedJobsForRecord(int $recordId, string $transactionBy): void
    {
        $jobs = $this->scheduledJobRepository->findQueuedJobsForRow($recordId);
        $this->markJobsDeleted($jobs, $transactionBy, self::REASON_RECORD_DELETED);
    }

    /**
     * Delete queued reminder jobs for a user and reminder target table.
     *
     * @param int $userId
     *   The user whose reminder jobs should be inspected.
     * @param int $tableId
     *   The reminder target data-table id.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     */
    public function deleteQueuedReminderJobsForUserAndTable(int $userId, int $tableId, string $transactionBy): void
    {
        $jobs = $this->scheduledJobRepository->findQueuedReminderJobsForUserAndTable(
            $userId,
            $tableId,
            $this->userClock->now($userId),
        );
        $this->markJobsDeleted($jobs, $transactionBy, self::REASON_FORM_COMPLETED);
    }

    /**
     * Cancel the queued jobs of one action that are about one participant (a stop rule applied).
     *
     * @return int how many jobs were cancelled
     */
    public function cancelQueuedForActionAndSubject(int $actionId, int $userId, string $transactionBy, string $reason = self::REASON_STOPPED): int
    {
        $jobs = $this->scheduledJobRepository->findQueuedJobsForActionAndSubject($actionId, $userId);
        $this->markJobsDeleted($jobs, $transactionBy, $reason);

        return count($jobs);
    }

    /**
     * Cancel every queued job of one action (the editor chose `cancel`, or the action was deleted with that choice).
     *
     * @return int how many jobs were cancelled
     */
    public function cancelQueuedForAction(int $actionId, string $transactionBy, string $reason = self::REASON_ACTION_CHANGED): int
    {
        $jobs = $this->scheduledJobRepository->findQueuedJobsForAction($actionId);
        $this->markJobsDeleted($jobs, $transactionBy, $reason);

        return count($jobs);
    }

    /**
     * @param ScheduledJob[] $jobs
     *   The queued jobs that should be marked deleted.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     * @param string $reason
     *   Why they were cancelled (stored on the job and named in the audit text).
     */
    public function markJobsDeleted(array $jobs, string $transactionBy, string $reason = self::REASON_REPLACED): void
    {
        if ($jobs === []) {
            return;
        }

        $deletedStatus = $this->lookupService->findByTypeAndCode(
            LookupService::SCHEDULED_JOBS_STATUS,
            LookupService::SCHEDULED_JOBS_STATUS_DELETED
        );
        if ($deletedStatus === null) {
            throw new \RuntimeException('Missing scheduled job status lookup: ' . LookupService::SCHEDULED_JOBS_STATUS_DELETED);
        }

        foreach ($jobs as $job) {
            $job->setStatus($deletedStatus);
            $job->setReason($reason);
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                'Scheduled job marked as deleted (' . $reason . ')'
            );
        }

        $this->entityManager->flush();

        // The cause of a job's attention item is gone with the job.
        foreach ($jobs as $job) {
            if ($job->getId() !== null) {
                $this->attention->closeForJob($job->getId());
            }
        }
    }
}

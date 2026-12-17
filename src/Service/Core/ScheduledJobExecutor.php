<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\AttentionItem;
use App\Entity\Lookup;
use App\Entity\ScheduledJob;
use App\Repository\ScheduledJobRepository;
use App\Service\Action\ActionJobExecutor;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Claims one scheduled job, runs it and writes how it ended (contracts C13, C18).
 *
 * A job of a sending type (an email, a push, a plugin type that delivers) is claimed in a transaction of its own, sent
 * outside any transaction and its result recorded in a second one, so a commit that fails after the send leaves the job
 * `running`, never `queued` again, and nothing is sent twice. Every other job (a task, the planning job, the scans) is
 * claimed, run and finished in one transaction. What running a job of a type means is {@see ScheduledJobDispatcher}'s
 * work; the next run of a recurring job is queued by {@see RecurringJobRequeuer}.
 */
class ScheduledJobExecutor extends BaseService
{
    /**
     * @param \Closure(): ActionJobExecutor $actionJobs gives the executor of the action runtime's own job types when it is first needed
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TransactionService $transactionService,
        private readonly ConditionService $conditionService,
        private readonly LoggerInterface $logger,
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly UserClock $clock,
        private readonly AttentionService $attention,
        private readonly ScheduledJobDispatcher $dispatcher,
        private readonly RecurringJobRequeuer $recurring,
        private readonly ScheduledJobCacheInvalidator $invalidator,
        // The stop rules of an action and the failure of a planning job: a closure, because the action runtime creates its
        // jobs through the scheduler and queues its plans through this class.
        #[AutowireServiceClosure(ActionJobExecutor::class)]
        private readonly \Closure $actionJobs,
    ) {
    }

    /**
     * Execute a scheduled job by id and update its execution status.
     *
     * @param int $jobId
     *   The scheduled job id.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @return ScheduledJob|false
     *   The updated job entity after execution, or `false` on failure.
     */
    public function executeJob(int $jobId, string $transactionBy): ScheduledJob|false
    {
        $claimed = false;
        $result = $this->runJob($jobId, $transactionBy, $claimed);

        // A recurring job queues its next run after every run it won, whatever the outcome (C25).
        if ($claimed) {
            $this->recurring->queueNextRecurringRun($jobId);
        }

        return $result;
    }

    /**
     * Claim and execute one job (see {@see executeJob()}).
     *
     * A job of a sending type (an email, a push, a plugin type that delivers) is claimed in a transaction of its own, sent
     * outside any transaction and its result recorded in a second one (F338, C18): a commit that fails after the send leaves
     * the job `running`, never `queued` again, so nothing is sent twice. Every other job (a task, the planning job, the
     * scans) is claimed, run and finished in ONE transaction: a process that dies leaves it `queued` and nothing else
     * (rev. 6, F361).
     *
     * @param bool $claimed set to true once this call won the claim, so the caller knows a run took place
     */
    private function runJob(int $jobId, string $transactionBy, bool &$claimed): ScheduledJob|false
    {
        $type = $this->jobTypeOf($jobId);
        if ($type !== null && $this->dispatcher->isSendingType($type)) {
            return $this->runSendingJob($jobId, $transactionBy, $claimed);
        }

        try {
            $this->em->beginTransaction();

            $job = $this->claimInOpenTransaction($jobId);
            if ($job === null) {
                return false;
            }
            $claimed = true;
            // Reflect the claimed running state + date_started in the managed entity.
            $this->em->refresh($job);

            $result = $this->runClaimedJob($job, $transactionBy);
            $this->finishJob($job, $result, $transactionBy);
            $this->em->commit();

            return $job;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();

            $this->logger->error('Failed to execute job', [
                'jobId' => $jobId,
                'error' => $e->getMessage(),
            ]);

            if ($type === LookupService::JOB_TYPES_ACTION_PLAN) {
                // The plan was rolled back as a whole (nothing of it is kept). The retry, or the end of the retries, is
                // written in a transaction of its own.
                ($this->actionJobs)()->onPlanFailure($jobId, $e);

                return false;
            }

            $this->markFailedAfterError($jobId);

            return false;
        }
    }

    /**
     * Inside the caller's open transaction: load the job and claim it (queued -> running, guarded by its current status)
     * so overlapping scheduler ticks or manual triggers never execute the same job twice. A lost claim is not an error:
     * the transaction is rolled back and the answer is null.
     *
     * @throws \RuntimeException when the job does not exist
     */
    private function claimInOpenTransaction(int $jobId): ?ScheduledJob
    {
        $job = $this->em->getRepository(ScheduledJob::class)->find($jobId);
        if (!$job) {
            throw new \RuntimeException('Job not found: ' . $jobId);
        }

        if (!$this->scheduledJobRepository->claimQueuedJobForExecution($jobId, $this->clock->realNow())) {
            $this->em->rollback();
            $this->logger->info('Scheduled job already claimed or not queued; skipping execution', [
                'jobId' => $jobId,
            ]);

            return null;
        }

        return $job;
    }

    /**
     * Claim, send and record a job of a sending type in three steps (C18): claim and commit; run the job outside any
     * transaction; record the result in a transaction of its own. A job whose run raised an exception, or whose result could
     * not be recorded, is not sent again: it ends `delivery_unknown` (at once, or at the stale tick).
     */
    private function runSendingJob(int $jobId, string $transactionBy, bool &$claimed): ScheduledJob|false
    {
        try {
            $this->em->beginTransaction();

            $job = $this->claimInOpenTransaction($jobId);
            if ($job === null) {
                return false;
            }
            $claimed = true;
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            $this->logger->error('Failed to claim job', ['jobId' => $jobId, 'error' => $e->getMessage()]);

            return false;
        }

        $this->em->refresh($job);

        try {
            $result = $this->runClaimedJob($job, $transactionBy);
        } catch (\Throwable $e) {
            // Whether the message left is not known: never run it again by itself.
            $this->logger->error('A sending job raised an exception; whether it was delivered is unknown', [
                'jobId' => $jobId,
                'error' => $e->getMessage(),
            ]);
            $result = ScheduledJobExecutionResult::deliveryUnknown('The job raised an exception while sending', 'exception');
        }

        try {
            $this->em->beginTransaction();
            $this->recordSendingResult($job, $result, $transactionBy);
            $this->em->commit();
        } catch (\Throwable $e) {
            // The send happened and its result is lost. The job stays `running`: no runner picks it up again, and the stale
            // tick turns it into `delivery_unknown` for a person to resolve.
            $this->rollbackQuietly();
            $this->logger->error('Could not record the result of a sent job; it stays running until the stale tick', [
                'jobId' => $jobId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return $job;
    }

    /**
     * What a claimed job does: a stop rule or a false execution condition ends it `skipped` (with its reason), a condition
     * that raised an error ends it `failed` (`condition_error`), anything else is run by its type.
     */
    private function runClaimedJob(ScheduledJob $job, string $transactionBy): ScheduledJobExecutionResult
    {
        $stopped = ($this->actionJobs)()->stopReason($job);
        if ($stopped !== null) {
            return ScheduledJobExecutionResult::skippedFor($stopped, 'A stop rule of the action applies');
        }

        $condition = $this->executionCondition($job);
        if ($condition['error']) {
            $this->logJobAudit($job, $transactionBy, 'Job failed: its condition could not be evaluated', $condition['inputs']);

            return ScheduledJobExecutionResult::failed('Job condition could not be evaluated', 'condition_error');
        }
        if (!$condition['passed']) {
            $this->logJobAudit($job, $transactionBy, 'Job skipped: its condition is false', $condition['inputs']);

            return ScheduledJobExecutionResult::skippedFor('condition_false', 'Job condition not met');
        }

        return $this->dispatcher->executeByType($job, $transactionBy);
    }

    /**
     * The terminal write of a job that ran inside its claim transaction: status, reason, time, audit, attention.
     */
    private function finishJob(ScheduledJob $job, ScheduledJobExecutionResult $result, string $transactionBy): void
    {
        $finalStatus = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::SCHEDULED_JOBS_STATUS,
            'lookupCode' => $result->getFinalStatusCode(),
        ]);
        if ($finalStatus === null) {
            throw new \RuntimeException('Missing scheduled-job status lookup: ' . $result->getFinalStatusCode());
        }

        // All terminal statuses (done, failed, skipped) record an execution time.
        $job->setStatus($finalStatus);
        $job->setReason($result->getReason());
        $job->setDateExecuted(\DateTime::createFromInterface($this->clock->realNow()));
        $this->em->flush();

        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_UPDATE,
            $transactionBy,
            'scheduled_jobs',
            $job->getId(),
            false,
            'Job executed: ' . $result->getFinalStatusCode()
            . ($result->getReason() !== null ? ' [' . $result->getReason() . ']' : '')
            . ($result->getMessage() !== '' ? ' (' . $result->getMessage() . ')' : '')
        );

        $this->settleAttention($job, $result);
        $this->invalidator->invalidateJobCache((int) $job->getId());
    }

    /**
     * The terminal write of a sent job, in the transaction that follows the send. Guarded by the status: a job that is no
     * longer `running` (the stale tick marked it meanwhile) is left as it is.
     */
    private function recordSendingResult(ScheduledJob $job, ScheduledJobExecutionResult $result, string $transactionBy): void
    {
        $jobId = (int) $job->getId();
        $changed = $this->em->getConnection()->executeStatement(
            "UPDATE scheduled_jobs
                SET id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = :code),
                    date_executed = :now,
                    reason = :reason
              WHERE id = :id
                AND id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'running')",
            [
                'code' => $result->getFinalStatusCode(),
                'now' => $this->clock->realNow()->format('Y-m-d H:i:s'),
                'reason' => $result->getReason(),
                'id' => $jobId,
            ],
        );
        if ($changed === 0) {
            $this->logger->warning('A sent job was no longer running when its result was recorded', ['jobId' => $jobId]);

            return;
        }
        $this->em->refresh($job);

        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_UPDATE,
            $transactionBy,
            'scheduled_jobs',
            $jobId,
            false,
            'Job executed: ' . $result->getFinalStatusCode()
            . ($result->getReason() !== null ? ' [' . $result->getReason() . ']' : '')
            . ($result->getMessage() !== '' ? ' (' . $result->getMessage() . ')' : '')
        );

        $this->settleAttention($job, $result);
        $this->invalidator->invalidateJobCache($jobId);
    }

    /**
     * Open or close the "needs attention" item of a job after it ended (C13): a failed delivery, an unknown delivery and a
     * condition that raised an error open one; a job that ended well closes what its earlier runs left open.
     */
    private function settleAttention(ScheduledJob $job, ScheduledJobExecutionResult $result): void
    {
        $jobId = (int) $job->getId();
        $cause = [
            'action_id' => $job->getAction()?->getId(),
            'action_ref' => $job->getActionRef(),
            'record_ref' => $job->getRecordRef(),
            'user_id' => $job->getSubjectUser()?->getId() ?? $job->getUser()?->getId(),
            'job_id' => $jobId,
        ];

        if ($result->getFinalStatusCode() === LookupService::SCHEDULED_JOBS_STATUS_DELIVERY_UNKNOWN) {
            $this->attention->open(AttentionItem::KIND_DELIVERY_UNKNOWN, $cause, ['reason' => $result->getReason()]);

            return;
        }
        if ($result->getReason() === 'condition_error') {
            $this->attention->open(AttentionItem::KIND_CONDITION_ERROR, $cause, ['reason' => 'condition_error']);

            return;
        }
        if ($result->isFailed() && $this->dispatcher->isSendingType((string) $job->getJobType()->getLookupCode())) {
            $this->attention->open(AttentionItem::KIND_DELIVERY_FAILED, $cause, ['message' => mb_substr($result->getMessage(), 0, 200)]);

            return;
        }
        if (!$result->isFailed()) {
            $this->attention->closeForJob($jobId);
        }
    }

    /**
     * Evaluate the execution condition stored on a job.
     *
     * @return array{passed: bool, error: bool, inputs: array<string, mixed>}
     *   `error` is true when the condition could not be evaluated (F330): that is not "the condition is false".
     */
    private function executionCondition(ScheduledJob $job): array
    {
        $condition = $job->getConfig()['condition'] ?? null;
        if ($condition === null || $condition === '') {
            return ['passed' => true, 'error' => false, 'inputs' => []];
        }
        if (!is_string($condition)) {
            // A job stores the condition builder's text; any other shape is an error, never a pass.
            return ['passed' => false, 'error' => true, 'inputs' => []];
        }

        $outcome = $this->conditionService->evaluateCondition(
            $condition,
            $job->getUser()?->getId(),
            'scheduled-job'
        );
        $inputs = is_array($outcome['inputs'] ?? null) ? $this->asAssocArray($outcome['inputs']) : [];

        return [
            'passed' => (bool) ($outcome['result'] ?? false),
            'error' => ($outcome['error'] ?? false) === true,
            'inputs' => $inputs,
        ];
    }

    /**
     * Write one audit line about a job, with the values its condition was judged on.
     *
     * @param array<string, mixed> $inputs
     */
    private function logJobAudit(ScheduledJob $job, string $transactionBy, string $text, array $inputs): void
    {
        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_UPDATE,
            $transactionBy,
            'scheduled_jobs',
            $job->getId(),
            false,
            $text . ($inputs !== [] ? ' ' . json_encode(['inputs' => $inputs], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : '')
        );
    }

    /**
     * After an error the claim was rolled back and the job reads as `queued` again: mark it `failed`, through the connection
     * (the entity manager may be closed after a failed flush). The UPDATE is guarded: a job that is over is left alone.
     */
    private function markFailedAfterError(int $jobId): void
    {
        try {
            $this->em->getConnection()->executeStatement(
                "UPDATE scheduled_jobs
                    SET id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'failed'),
                        date_executed = :now,
                        reason = 'error'
                  WHERE id = :id
                    AND id_job_status IN (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code IN ('queued', 'running'))",
                ['now' => $this->clock->realNow()->format('Y-m-d H:i:s'), 'id' => $jobId],
            );
        } catch (\Throwable $statusError) {
            $this->logger->error('Failed to update job status after execution error', [
                'jobId' => $jobId,
                'error' => $statusError->getMessage(),
            ]);
        }
    }

    /** Roll the open transaction back, when there is one. */
    private function rollbackQuietly(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->rollback();
        }
    }

    /** The job type code of a job, read from the database; null when no such job exists. */
    private function jobTypeOf(int $jobId): ?string
    {
        $code = $this->em->getConnection()->fetchOne(
            "SELECT jt.lookup_code FROM scheduled_jobs sj INNER JOIN lookups jt ON jt.id = sj.id_job_types WHERE sj.id = :id",
            ['id' => $jobId],
        );

        return is_string($code) ? $code : null;
    }
}

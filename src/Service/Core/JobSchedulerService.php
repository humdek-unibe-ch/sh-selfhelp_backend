<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\Action;
use App\Entity\ActionTriggerLog;
use App\Entity\AttentionItem;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Lookup;
use App\Entity\ScheduledJob;
use App\Repository\AssetRepository;
use App\Repository\ScheduledJobRepository;
use App\Entity\ScheduledJobRecipient;
use App\Entity\ScheduledJobReminder;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Plugin\ScheduledJob\PluginRecurringJobs;
use App\Plugin\ScheduledJob\PluginScheduledJobDeliveryAwareInterface;
use App\Plugin\ScheduledJob\PluginScheduledJobDeliveryGate;
use App\Plugin\ScheduledJob\PluginScheduledJobRegistry;
use App\Service\Action\ActionJobExecutor;
use App\Service\Auth\MailHtmlRenderer;
use App\Service\Auth\MailTemplateDefaults;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Admin\AssetVersionService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Revision\RevisionOrigin;
use App\Service\Revision\RevisionTraceResolver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Address;
use Symfony\Component\HttpFoundation\Response;

/**
 * Central service for creating, persisting, and executing scheduled jobs.
 *
 * This service acts as the single execution backbone for action jobs,
 * user-validation emails, direct emails, notifications, task jobs, and
 * reminder metadata persistence.
 */
class JobSchedulerService extends BaseService
{
    /**
     * @param \Closure(): PluginRecurringJobs $recurringJobs gives the recurring-job service (C25) when it is first needed
     * @param \Closure(): ActionJobExecutor $actionJobs gives the executor of the action runtime's own job types when it is first needed
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TransactionService $transactionService,
        private readonly LookupService $lookupService,
        private readonly CmsPreferenceService $cmsPreferences,
        private readonly ConditionService $conditionService,
        private readonly TaskJobExecutorService $taskJobExecutorService,
        private readonly LoggerInterface $logger,
        private readonly CacheService $cache,
        private readonly MailerInterface $mailer,
        private readonly PluginScheduledJobRegistry $pluginScheduledJobs,
        private readonly PluginScheduledJobDeliveryGate $pluginDeliveryGate,
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly MailHtmlRenderer $mailHtmlRenderer,
        private readonly AssetRepository $assetRepository,
        private readonly AssetStorageService $assetStorage,
        private readonly ScheduledJobWakeSignal $wakeSignal,
        private readonly RevisionOrigin $revisionOrigin,
        private readonly AssetVersionService $assetVersions,
        // A closure, not the service: PluginRecurringJobs creates its jobs through this class (C25).
        #[AutowireServiceClosure(PluginRecurringJobs::class)]
        private readonly \Closure $recurringJobs,
        private readonly UserClock $clock,
        private readonly AttentionService $attention,
        // The three job types of the action runtime (the planning job, the inactivity scan, time triggers): a closure,
        // because they create their jobs through this class.
        #[AutowireServiceClosure(ActionJobExecutor::class)]
        private readonly \Closure $actionJobs,
    ) {
    }

    /**
     * Resolve an email attachment, given as the asset's delivery URL, to the
     * stored file and the name to attach it under. Null when it is not an
     * uploaded asset or its file is gone.
     *
     * Only assets can be attached. A server file path is never read: an action
     * author must not be able to mail out `.env` or another asset's bytes by
     * naming a path. Which assets an author may attach is checked when the
     * action is saved (see ActionAttachmentValidator).
     *
     * An attachment queued with the version it was queued with (`asset_ref`, F285) sends the bytes of that
     * version, also when the asset has been replaced or marked deleted since. One queued without a version (an
     * older job) sends the bytes the asset has now, and only while the asset is not deleted.
     *
     * @return array{0: string, 1: string}|null
     */
    private function resolveAssetAttachment(string $reference, ?string $assetRef = null): ?array
    {
        $uuid = $this->assetStorage->uuidFromReference($reference);
        $asset = $uuid !== null ? $this->assetRepository->findOneByUuid($uuid) : null;
        if ($asset === null) {
            return null;
        }

        $path = $assetRef !== null ? $this->assetVersions->fileOf($assetRef) : null;
        if ($path === null && !$asset->isDeleted()) {
            $path = $this->assetStorage->resolveAsset($asset);
        }
        if ($path === null) {
            return null;
        }

        return [$path, $this->assetStorage->downloadName($asset)];
    }

    /**
     * Pin each asset attachment of a mail job to the version the asset has when the job is queued (F285): the job
     * keeps `asset:<id>@v<n>` next to the asset's URL and sends that version's bytes when it runs, whatever happens to
     * the asset in between. A deleted asset is not pinned: it is no longer available to attach.
     *
     * @param array<string, mixed> $jobData
     * @return array<string, mixed>
     */
    private function pinAttachments(array $jobData): array
    {
        $emailConfig = $jobData['email_config'] ?? null;
        if (!is_array($emailConfig) || !is_array($emailConfig['attachments'] ?? null)) {
            return $jobData;
        }

        $attachments = $emailConfig['attachments'];
        foreach ($attachments as $index => $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $reference = $attachment['path'] ?? null;
            $uuid = is_string($reference) ? $this->assetStorage->uuidFromReference($reference) : null;
            $asset = $uuid !== null ? $this->assetRepository->findOneByUuid($uuid) : null;
            if ($asset === null || $asset->isDeleted()) {
                continue;
            }
            $ref = $this->assetVersions->currentRef((int) $asset->getId());
            if ($ref !== null) {
                $attachment['asset_ref'] = $ref;
                $attachments[$index] = $attachment;
            }
        }
        $emailConfig['attachments'] = $attachments;
        $jobData['email_config'] = $emailConfig;

        return $jobData;
    }

    /**
     * Resolve the primary user entity associated with a scheduling payload.
     *
     * @param array<string, mixed> $jobData
     *   The job payload passed into the scheduler.
     *
     * @return User|null
     *   The resolved user entity or `null` for system-scoped jobs.
     */
    private function getUserForJob(array $jobData): ?User
    {
        if (isset($jobData['user_id'])) {
            return $this->em->getRepository(User::class)->find($jobData['user_id']);
        }

        if (isset($jobData['users']) && is_array($jobData['users']) && $jobData['users'] !== []) {
            return $this->em->getRepository(User::class)->find($jobData['users'][0]);
        }

        return null;
    }

    /**
     * Persist a scheduled job and its structured config payload.
     *
     * @param array<string, mixed> $jobData
     *   The normalized job payload to schedule.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @return ScheduledJob|false
     *   The created scheduled job or `false` when scheduling fails.
     */
    public function scheduleJob(array $jobData, string $transactionBy): ScheduledJob|false
    {
        try {
            return $this->scheduleJobStrict($jobData, $transactionBy);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to schedule job', [
                'error' => $e->getMessage(),
                'type' => is_string($jobData['type'] ?? null) ? $jobData['type'] : null,
            ]);

            return false;
        }
    }

    /**
     * Persist a scheduled job and its structured config payload, and throw when that is not possible.
     *
     * The planner uses this one: it creates the jobs of a whole trigger in one transaction, and a job that could not be
     * created must undo the plan, never be skipped quietly ({@see scheduleJob()} answers `false`).
     *
     * Besides the fields every job has, `jobData` may carry what the action runtime knows (contracts C5, C16, C17):
     * `action_ref` (`action:<id>@v<n>`), `position` (keys and indexes), `arm` (the blocks the participant got),
     * `trigger_log_id`, `subject_user_id` (the person the job is about), `attempt`, and `job_config` (the config of a
     * core job such as `action_plan`).
     *
     * @param array<string, mixed> $jobData
     *   The normalized job payload to schedule.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @throws \Throwable when the job, its config or its recipients cannot be stored
     */
    public function scheduleJobStrict(array $jobData, string $transactionBy): ScheduledJob
    {
        $this->assertEmailHasRecipients($jobData);
        $jobData = $this->pinAttachments($jobData);
        $user = $this->getUserForJob($jobData);

        $job = $this->createScheduledJob($jobData, $user);
        $this->storeJobConfig($job, $jobData);

        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_INSERT,
            $transactionBy,
            'scheduled_jobs',
            $job->getId(),
            $job,
            'Job scheduled: ' . $this->asString($jobData['description'] ?? $jobData['type'] ?? '')
        );

        $this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->invalidateAllListsInCategory();

        $this->wakeSchedulerWhenDue($job);

        return $job;
    }

    /**
     * Ring the scheduler's doorbell for a job that is due now or earlier (contract C13).
     *
     * The signal is pushed after the commit that creates the job (at once when no
     * transaction is open) and never when that transaction rolls back. A job that is
     * due later waits for its time as before. This is the one place jobs are created, so
     * it is the one place that wakes the scheduler.
     */
    private function wakeSchedulerWhenDue(ScheduledJob $job): void
    {
        if ($job->getDateToBeExecuted() <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
            $this->wakeSignal->pushAfterCommit();
        }
    }

    /**
     * Schedule the built-in user-validation email job.
     *
     * @param int $userId
     *   The user that should receive the validation email.
     * @param string $token
     *   The validation token embedded in the email body.
     * @param array<string, mixed> $emailConfig
     *   Optional overrides for the default email payload.
     *
     * @return ScheduledJob|false
     *   The created scheduled job or `false` when scheduling fails.
     */
    public function scheduleUserValidationEmail(int $userId, string $token, array $emailConfig = []): ScheduledJob|false
    {
        $defaultConfig = array_merge(
            [
                'from_email'       => MailTemplateDefaults::FROM_EMAIL,
                'from_name'        => MailTemplateDefaults::FROM_NAME,
                'reply_to'         => MailTemplateDefaults::REPLY_TO,
                'recipient_emails' => null,
                'subject'          => MailTemplateDefaults::getSubject(MailTemplateDefaults::TYPE_CONFIRM, 'en-GB'),
                'body'             => MailTemplateDefaults::getBody(MailTemplateDefaults::TYPE_CONFIRM, 'en-GB'),
                'is_html'          => MailTemplateDefaults::IS_HTML,
                'attachments'      => [],
                // Account validation must always be delivered (issue #29).
                'delivery_policy'  => LookupService::SCHEDULED_JOB_DELIVERY_POLICY_REQUIRED_SYSTEM,
            ],
            $emailConfig
        );

        $jobData = [
            'type' => LookupService::JOB_TYPES_EMAIL,
            'description' => 'User account validation email',
            'date_to_be_executed' => new \DateTime('now', new \DateTimeZone('UTC')),
            'users' => [$userId],
            'email_config' => $defaultConfig,
            'recipients' => $this->systemEmailRecipients($defaultConfig, $this->em->getRepository(User::class)->find($userId)),
        ];

        return $this->scheduleJob($jobData, LookupService::TRANSACTION_BY_BY_SYSTEM);
    }

    /**
     * The recipient snapshot of a mail the system itself sends (account validation, password reset, 2FA): the first
     * address of `recipient_emails`, else the email of the person the job belongs to, with the delivery policy of the
     * mail. An email job is always created with its snapshot ({@see assertEmailHasRecipients()}); a mail that has no
     * address answers an empty list, which refuses the job.
     *
     * @param array<string, mixed> $emailConfig
     *
     * @return list<array<string, mixed>>
     */
    private function systemEmailRecipients(array $emailConfig, ?User $owner): array
    {
        $primaryEmail = $this->firstRecipientEmail($this->asString($emailConfig['recipient_emails'] ?? ''));
        if ($primaryEmail === '') {
            $primaryEmail = (string) ($owner?->getEmail() ?? '');
        }
        if ($primaryEmail === '') {
            return [];
        }

        $policy = $this->asString($emailConfig['delivery_policy'] ?? '');
        if ($policy === '') {
            $policy = LookupService::SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES;
        }

        return [[
            'channel' => ScheduledJobRecipient::CHANNEL_EMAIL,
            'recipient_type' => ScheduledJobRecipient::RECIPIENT_TYPE_TO,
            'recipient_email' => $primaryEmail,
            'delivery_policy' => $policy,
        ]];
    }

    /**
     * An email job is created with its recipient snapshot: every producer writes it (`recipients`), and nothing derives
     * one later. Checked before the job row exists, so a refused job leaves nothing behind.
     *
     * @param array<string, mixed> $jobData
     *
     * @throws \InvalidArgumentException when an email job brings no recipient
     */
    private function assertEmailHasRecipients(array $jobData): void
    {
        if (($jobData['type'] ?? null) !== LookupService::JOB_TYPES_EMAIL) {
            return;
        }

        $recipients = $jobData['recipients'] ?? null;
        if (!is_array($recipients) || $recipients === []) {
            throw new \InvalidArgumentException('An email job needs its recipient snapshot (`recipients`): no recipient address was given.');
        }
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
            $this->queueNextRecurringRun($jobId);
        }

        return $result;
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

            $marked = $this->scheduledJobRepository->markFailedIfPending($jobId, new \DateTime('now', new \DateTimeZone('UTC')));
            if ($marked) {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    $transactionBy,
                    'scheduled_jobs',
                    $jobId,
                    false,
                    'Job executed: failed (' . $reason . ')'
                );
                $this->invalidateJobCache($jobId);
            }
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->em->rollback();
            $this->logger->error('Failed to mark job as failed', ['jobId' => $jobId, 'reason' => $reason, 'error' => $e->getMessage()]);

            return false;
        }

        if ($marked) {
            $this->queueNextRecurringRun($jobId);
        }

        return $marked;
    }

    /**
     * Queue the next run of a recurring plugin job after a run of it ended (C25).
     * Nothing for any other job; a failure here never changes the outcome of the run.
     */
    private function queueNextRecurringRun(int $jobId): void
    {
        try {
            // Read through the connection, not the entity manager: a handler that failed on a
            // database error may have closed the manager, and the next run is still due.
            $row = $this->em->getConnection()->fetchAssociative(
                "SELECT jt.lookup_code AS job_type, sj.config AS config
                   FROM scheduled_jobs sj
             INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = 'jobTypes'
                  WHERE sj.id = :id",
                ['id' => $jobId]
            );
            if ($row === false || !is_string($row['job_type'] ?? null) || !is_string($row['config'] ?? null)) {
                return;
            }

            $config = json_decode($row['config'], true);
            $name = is_array($config) ? ($config['recurring'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                if (ActionJobExecutor::handles($row['job_type'])) {
                    // A recurring job of the core itself (the inactivity scan, time triggers).
                    ($this->actionJobs)()->requeueAfterRun($row['job_type']);
                } else {
                    ($this->recurringJobs)()->requeueAfterRun($row['job_type'], $name);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Failed to queue the next run of a recurring job', ['jobId' => $jobId, 'error' => $e->getMessage()]);
        }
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
        if ($type !== null && $this->isSendingType($type)) {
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

        return $this->executeByType($job, $transactionBy);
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
        $job->setDateExecuted(new \DateTime('now', new \DateTimeZone('UTC')));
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
        $this->invalidateJobCache((int) $job->getId());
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
        $this->invalidateJobCache($jobId);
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
        if ($result->isFailed() && $this->isSendingType((string) $job->getJobType()->getLookupCode())) {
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

    /**
     * Whether the job type sends something outside the database (C18): an email, a push, or a plugin type whose handler
     * declares that it delivers user-facing email or notifications.
     */
    public function isSendingType(string $jobType): bool
    {
        if ($jobType === LookupService::JOB_TYPES_EMAIL || $jobType === LookupService::JOB_TYPES_NOTIFICATION) {
            return true;
        }

        return $this->pluginScheduledJobs->get($jobType) instanceof PluginScheduledJobDeliveryAwareInterface;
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

        foreach ($this->scheduledJobRepository->findStaleRunningRows($threshold) as $row) {
            if ($this->markUnfinished($row['id'], $this->isSendingType($row['type']), 'stale', LookupService::TRANSACTION_BY_BY_CRON_JOB)) {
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
            && $this->isSendingType($row['job_type'])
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
                $this->invalidateJobCache($jobId);
            }
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            $this->logger->error('Could not mark a running job that never finished', ['jobId' => $jobId, 'reason' => $reason, 'error' => $e->getMessage()]);

            return false;
        }

        if ($changed > 0 && !$sending) {
            $this->queueNextRecurringRun($jobId);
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
            throw new ServiceException('The outcome must be "sent" or "resend".', Response::HTTP_BAD_REQUEST, ['reason' => 'invalid_outcome']);
        }

        try {
            $this->em->beginTransaction();

            // The row lock makes two administrators who resolve the same job at once act one after the other.
            $this->em->getConnection()->fetchOne('SELECT id FROM scheduled_jobs WHERE id = :id FOR UPDATE', ['id' => $jobId]);
            $job = $this->em->getRepository(ScheduledJob::class)->find($jobId);
            if (!$job instanceof ScheduledJob) {
                throw new ServiceException('Scheduled job not found.', Response::HTTP_NOT_FOUND);
            }
            $this->em->refresh($job);
            if ($job->getStatus()->getLookupCode() !== LookupService::SCHEDULED_JOBS_STATUS_DELIVERY_UNKNOWN) {
                throw new ServiceException('The job is not waiting for a decision about its delivery.', Response::HTTP_CONFLICT, ['reason' => 'not_delivery_unknown']);
            }
            if ($outcome === 'resend' && $job->getRedactedAt() !== null) {
                throw new ServiceException('The content of the job was removed; it cannot be sent again.', Response::HTTP_CONFLICT, ['reason' => 'job_redacted']);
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
            $this->invalidateJobCache($jobId);

            $this->em->commit();
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw $e;
        }

        if ($outcome === 'resend') {
            $this->wakeSchedulerWhenDue($job);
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
            $this->invalidateJobCache($jobId);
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
            $this->invalidateJobCache($jobId);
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
        $this->invalidateJobCache($jobId);

        return true;
    }

    /**
     * Schedule a standalone email job outside of the action runtime.
     *
     * @param array<string, mixed> $emailConfig
     *   The email payload to persist on the job.
     * @param \DateTimeInterface|null $dateToExecute
     *   Optional execution date; defaults to now (UTC).
     * @param int|null $userId
     *   Optional user id owning the email job.
     *
     * @return int|false
     *   The scheduled job id or `false` when scheduling fails.
     */
    public function scheduleDirectEmailJob(
        array $emailConfig,
        ?\DateTimeInterface $dateToExecute = null,
        ?int $userId = null
    ): int|false {
        $jobData = [
            'type' => LookupService::JOB_TYPES_EMAIL,
            'description' => $emailConfig['subject'] ?? 'Email job',
            'date_to_be_executed' => $dateToExecute ?? new \DateTime('now', new \DateTimeZone('UTC')),
            'email_config' => $emailConfig,
        ];

        if ($userId) {
            $jobData['users'] = [$userId];
        }
        $jobData['recipients'] = $this->systemEmailRecipients($emailConfig, $userId ? $this->em->getRepository(User::class)->find($userId) : null);

        $job = $this->scheduleJob($jobData, LookupService::TRANSACTION_BY_BY_SYSTEM);

        return $job ? (int) $job->getId() : false;
    }

    /**
     * Create the base scheduled-job entity from normalized job data.
     *
     * @param array<string, mixed> $jobData
     *   The normalized job payload to persist.
     * @param User|null $user
     *   The resolved user entity, if any.
     *
     * @return ScheduledJob
     *   The persisted job.
     *
     * @throws \RuntimeException when the job type or the queued status is unknown
     */
    private function createScheduledJob(array $jobData, ?User $user): ScheduledJob
    {
        $jobType = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::JOB_TYPES,
            'lookupCode' => $jobData['type'],
        ]);

        if (!$jobType) {
            throw new \RuntimeException('Invalid job type: ' . $this->asString($jobData['type'] ?? ''));
        }

        $status = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::SCHEDULED_JOBS_STATUS,
            'lookupCode' => LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
        ]);
        if ($status === null) {
            throw new \RuntimeException('Missing scheduled-job status lookup: ' . LookupService::SCHEDULED_JOBS_STATUS_QUEUED);
        }

        $dateToBeExecuted = $jobData['date_to_be_executed'] ?? null;

        $scheduledJob = new ScheduledJob();
        $scheduledJob->setUser($user);
        $scheduledJob->setJobType($jobType);
        $scheduledJob->setStatus($status);
        $scheduledJob->setDescription($this->asString($jobData['description'] ?? ''));
        $scheduledJob->setDateToBeExecuted(
            $dateToBeExecuted instanceof \DateTimeInterface
                ? $dateToBeExecuted
                : new \DateTime('now', new \DateTimeZone('UTC'))
        );

        if (isset($jobData['action']) && $jobData['action'] instanceof Action) {
            $scheduledJob->setAction($jobData['action']);
            $scheduledJob->setDataTable($jobData['action']->getDataTable());
        }

        if (isset($jobData['dataTable']) && $jobData['dataTable'] instanceof DataTable) {
            $scheduledJob->setDataTable($jobData['dataTable']);
        }

        if (isset($jobData['dataRow']) && $jobData['dataRow'] instanceof DataRow) {
            $scheduledJob->setDataRow($jobData['dataRow']);
        }

        // C26: which record version triggered the job (`record:<id>@v<n>`); null when none.
        if (array_key_exists('record_ref', $jobData)) {
            $recordRef = $jobData['record_ref'];
            $scheduledJob->setRecordRef(is_string($recordRef) ? $recordRef : null);
        }

        // C5, C16, C17: which version of the action made the job, where in the action it comes from, which
        // participant arm it belongs to, which trigger planned it and which person it is about.
        if (is_string($jobData['action_ref'] ?? null)) {
            $scheduledJob->setActionRef($jobData['action_ref']);
        }
        $position = $this->positionOf($jobData['position'] ?? null);
        if ($position !== null) {
            $scheduledJob->setPosition($position);
        }
        if (is_array($jobData['arm'] ?? null)) {
            $scheduledJob->setArm(array_values(array_filter($jobData['arm'], 'is_string')));
        }
        if (is_int($jobData['trigger_log_id'] ?? null)) {
            $scheduledJob->setTriggerLog($this->em->getReference(ActionTriggerLog::class, $jobData['trigger_log_id']));
        }
        if (is_int($jobData['subject_user_id'] ?? null) && $jobData['subject_user_id'] > 0) {
            $scheduledJob->setSubjectUser($this->em->getReference(User::class, $jobData['subject_user_id']));
        }
        if (is_int($jobData['attempt'] ?? null) && $jobData['attempt'] > 1) {
            $scheduledJob->setAttempt($jobData['attempt']);
        }

        $this->em->persist($scheduledJob);
        $this->em->flush();

        return $scheduledJob;
    }

    /**
     * The position of a job in its action (C5) as the entity stores it; null when the payload does not carry a complete one.
     *
     * @return array{block_key: string, job_key: string, reminder_key: string|null, block: int, job: int, reminder: int|null, iteration: int}|null
     */
    private function positionOf(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $blockKey = $raw['block_key'] ?? null;
        $jobKey = $raw['job_key'] ?? null;
        $block = $raw['block'] ?? null;
        $job = $raw['job'] ?? null;
        $iteration = $raw['iteration'] ?? null;
        if (!is_string($blockKey) || !is_string($jobKey) || !is_int($block) || !is_int($job) || !is_int($iteration)) {
            return null;
        }
        $reminderKey = $raw['reminder_key'] ?? null;
        $reminder = $raw['reminder'] ?? null;

        return [
            'block_key' => $blockKey,
            'job_key' => $jobKey,
            'reminder_key' => is_string($reminderKey) ? $reminderKey : null,
            'block' => $block,
            'job' => $job,
            'reminder' => is_int($reminder) ? $reminder : null,
            'iteration' => $iteration,
        ];
    }

    /**
     * Persist structured config sections and reminder metadata for a scheduled job.
     *
     * @param ScheduledJob $job
     *   The scheduled job being updated.
     * @param array<string, mixed> $jobData
     *   The normalized job payload used to derive stored config.
     */
    private function storeJobConfig(ScheduledJob $job, array $jobData): void
    {
        $config = [];

        switch ($job->getJobType()->getLookupCode()) {
            case LookupService::JOB_TYPES_EMAIL:
                $config['email'] = $jobData['email_config'] ?? [];
                break;
            case LookupService::JOB_TYPES_NOTIFICATION:
                $config['notification'] = $jobData['notification_config'] ?? [];
                break;
            case LookupService::JOB_TYPES_TASK:
                $config['task'] = $jobData['task_config'] ?? [];
                break;
        }

        if (array_key_exists('condition', $jobData)) {
            $config['condition'] = $jobData['condition'];
        }

        // Every job has its schedule intent: an action job brings the one it was planned with; any other job (a mail the
        // system sends, a plugin job, a recurring or planning job) is stamped here with its instant, so nothing reads a
        // job without one.
        $config['schedule'] = is_array($jobData['schedule'] ?? null) ? $jobData['schedule'] : $this->instantSchedule($job);

        if (array_key_exists('action_job_type', $jobData)) {
            $config['action_job_type'] = $jobData['action_job_type'];
        }

        // A plugin job: its own config (C12: `plugin_config`, `record_id`, `data_table_id`, `trigger`;
        // C13/C25: what the plugin or the recurring entry gave) first, so a key of the host above wins.
        if (isset($jobData['plugin_job_config']) && is_array($jobData['plugin_job_config'])) {
            $config = array_merge($this->asAssocArray($jobData['plugin_job_config']), $config);
        }

        // A core job of the action runtime keeps its own config (the planning job: what was triggered, by whom, and
        // which versions of which actions to plan).
        if (isset($jobData['job_config']) && is_array($jobData['job_config'])) {
            $config = array_merge($this->asAssocArray($jobData['job_config']), $config);
        }

        $job->setConfig($config);
        $this->storeReminderMetadata($job, $jobData);
        $this->storeRecipients($job, $jobData);
        $this->em->flush();
    }

    /**
     * The schedule intent of a job whose producer brought none: its execution instant in the timezone of the person
     * it belongs to (the CMS default timezone for a job without a person), never wall-clock. Same keys as the intent
     * an action job carries.
     *
     * @return array<string, mixed>
     */
    private function instantSchedule(ScheduledJob $job): array
    {
        $userTimezone = $job->getUser()?->getTimezone()?->getLookupCode();
        $hasUserTimezone = is_string($userTimezone) && $userTimezone !== '';
        $timezone = $hasUserTimezone ? $userTimezone : $this->cmsPreferences->getDefaultTimezoneCode();

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        return [
            'wall_clock' => false,
            'kind' => 'relative',
            'local_datetime' => \DateTimeImmutable::createFromInterface($job->getDateToBeExecuted())->setTimezone($zone)->format('Y-m-d\TH:i:s'),
            'timezone' => $zone->getName(),
            'timezone_source' => $hasUserTimezone ? 'user' : 'cms_default',
            'rule' => [],
        ];
    }

    /**
     * Persist the per-delivery recipient snapshots of a scheduled job: the `recipients` list its producer brought,
     * verbatim. An email job always brings one ({@see assertEmailHasRecipients()}); no snapshot is derived here.
     *
     * @param array<string, mixed> $jobData
     *   The normalized job payload.
     */
    private function storeRecipients(ScheduledJob $job, array $jobData): void
    {
        $explicit = $jobData['recipients'] ?? null;
        if (!is_array($explicit)) {
            return;
        }

        foreach ($explicit as $recipient) {
            if (is_array($recipient)) {
                $this->persistRecipientSnapshot($job, $this->asAssocArray($recipient));
            }
        }
    }

    /**
     * Persist one recipient snapshot, resolving its linked user by id or email.
     *
     * @param array<string, mixed> $recipient
     *   The recipient descriptor (channel, recipient_type, recipient_email,
     *   user_id, delivery_policy, resolved_from).
     */
    private function persistRecipientSnapshot(ScheduledJob $job, array $recipient): void
    {
        $email = $this->asStringOrNull($recipient['recipient_email'] ?? null);
        $email = $email !== null ? trim($email) : null;

        $user = null;
        $userId = $this->asIntOrNull($recipient['user_id'] ?? null);
        if ($userId !== null && $userId > 0) {
            $user = $this->em->getRepository(User::class)->find($userId);
        }
        if ($user === null && $email !== null && $email !== '') {
            $user = $this->resolveUserByEmail($email);
        }

        $policy = $this->asString($recipient['delivery_policy'] ?? '');
        if ($policy === '') {
            $policy = LookupService::SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES;
        }

        $resolvedFrom = $this->asStringOrNull($recipient['resolved_from'] ?? null);
        if ($resolvedFrom === null) {
            $resolvedFrom = $user instanceof User
                ? ScheduledJobRecipient::RESOLVED_FROM_USER
                : ScheduledJobRecipient::RESOLVED_FROM_EXTERNAL_EMAIL;
        }

        $snapshot = new ScheduledJobRecipient();
        $snapshot->setScheduledJob($job);
        $snapshot->setUser($user);
        $snapshot->setChannel($this->asString($recipient['channel'] ?? ScheduledJobRecipient::CHANNEL_EMAIL));
        $snapshot->setRecipientType($this->asString($recipient['recipient_type'] ?? ScheduledJobRecipient::RECIPIENT_TYPE_TO));
        $snapshot->setRecipientEmail($email === '' ? null : $email);
        $snapshot->setDeliveryPolicy($policy);
        $snapshot->setResolvedFrom($resolvedFrom);

        $job->addRecipient($snapshot);
        $this->em->persist($snapshot);
    }

    /**
     * Resolve the primary email delivery target for a scheduled job: its first email recipient snapshot. An email job
     * always has one (every producer writes it); a job without one has no recipient, and the run fails on the empty
     * address.
     *
     * @return array{email: string, user: ?User, policy: string}
     */
    private function resolvePrimaryEmailRecipient(ScheduledJob $job): array
    {
        foreach ($job->getRecipients() as $recipient) {
            if ($recipient->getChannel() !== ScheduledJobRecipient::CHANNEL_EMAIL) {
                continue;
            }
            $email = (string) ($recipient->getRecipientEmail() ?? $recipient->getUser()?->getEmail() ?? '');

            return [
                'email' => $email,
                'user' => $recipient->getUser() ?? $job->getUser(),
                'policy' => $recipient->getDeliveryPolicy(),
            ];
        }

        return ['email' => '', 'user' => null, 'policy' => LookupService::SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES];
    }

    /**
     * Extract the first address from a comma/semicolon separated recipient list.
     */
    private function firstRecipientEmail(string $recipientEmails): string
    {
        $parts = preg_split('/[;,]/', $recipientEmails) ?: [];
        foreach ($parts as $part) {
            $candidate = trim($part);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * Resolve a user by email address (case-insensitive via the DB collation).
     */
    private function resolveUserByEmail(string $email): ?User
    {
        $email = trim($email);
        if ($email === '') {
            return null;
        }

        return $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    /**
     * Persist reminder-only metadata in the dedicated reminder entity when present.
     *
     * @param ScheduledJob $job
     *   The reminder job that may own reminder metadata.
     * @param array<string, mixed> $jobData
     *   The normalized job payload carrying reminder lineage/window data.
     */
    private function storeReminderMetadata(ScheduledJob $job, array $jobData): void
    {
        $hasReminderMetadata =
            (isset($jobData['parent_job']) && $jobData['parent_job'] instanceof ScheduledJob) ||
            (isset($jobData['reminder_data_table']) && $jobData['reminder_data_table'] instanceof DataTable) ||
            (isset($jobData['reminder_session_start']) && $jobData['reminder_session_start'] instanceof \DateTimeInterface) ||
            (isset($jobData['reminder_session_end']) && $jobData['reminder_session_end'] instanceof \DateTimeInterface);

        if (!$hasReminderMetadata) {
            return;
        }

        $metadata = $job->getReminderMetadata() ?? new ScheduledJobReminder();
        $metadata->setScheduledJob($job);

        if (isset($jobData['parent_job']) && $jobData['parent_job'] instanceof ScheduledJob) {
            $metadata->setParentJob($jobData['parent_job']);
        }

        if (isset($jobData['reminder_data_table']) && $jobData['reminder_data_table'] instanceof DataTable) {
            $metadata->setReminderDataTable($jobData['reminder_data_table']);
        }

        if (isset($jobData['reminder_session_start']) && $jobData['reminder_session_start'] instanceof \DateTimeInterface) {
            $metadata->setSessionStartDate($jobData['reminder_session_start']);
        }

        if (isset($jobData['reminder_session_end']) && $jobData['reminder_session_end'] instanceof \DateTimeInterface) {
            $metadata->setSessionEndDate($jobData['reminder_session_end']);
        }

        $job->setReminderMetadata($metadata);
        $this->em->persist($metadata);
    }

    /**
     * Dispatch execution to the job-type specific executor.
     *
     * @param ScheduledJob $job
     *   The scheduled job being executed.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @return ScheduledJobExecutionResult
     *   The typed execution outcome used to pick the terminal job status.
     */
    private function executeByType(ScheduledJob $job, string $transactionBy): ScheduledJobExecutionResult
    {
        // Every revision a handler writes while the job runs names this job (F286) and the software that
        // runs it (F289): the plugin that contributed the job type, or the core.
        $plugin = $job->getJobType()->getPlugin();

        return $this->revisionOrigin->run(
            $job->getId(),
            $plugin !== null ? RevisionTraceResolver::pluginWriter($plugin->getPluginId(), $plugin->getVersion()) : null,
            fn (): ScheduledJobExecutionResult => $this->dispatchByType($job, $transactionBy),
        );
    }

    /**
     * The job-type specific executor behind {@see executeByType()}, run inside the job's revision origin.
     */
    private function dispatchByType(ScheduledJob $job, string $transactionBy): ScheduledJobExecutionResult
    {
        $jobType = (string) $job->getJobType()->getLookupCode();
        // The planning job and the scans of the action runtime (contract C5).
        if (ActionJobExecutor::handles($jobType)) {
            return ($this->actionJobs)()->execute($job);
        }
        // Plugin-contributed job types take precedence so plugins can
        // shadow a core type when they need to (rare but allowed —
        // e.g. a survey plugin wrapping `email` with extra
        // pre/post hooks). The registry is built from services tagged
        // `selfhelp.plugin.scheduled_job_handler` so it stays empty on
        // hosts that have no plugin contributions. A plugin handler answers a
        // bool (the plugin job contract); the bool is wrapped into a typed result here.
        $pluginHandler = $this->pluginScheduledJobs->get($jobType);
        if ($pluginHandler !== null) {
            // Issue #36: a plugin job that declares it delivers user-facing
            // email/notifications is held to the SAME communication-preference
            // contract as core email/notification jobs. A disabled channel is
            // an audited skip and the handler is never invoked, so a plugin can
            // never silently bypass receivesEmails()/receivesNotifications().
            $blockedChannel = $this->pluginDeliveryGate->blockedChannel($pluginHandler, $job);
            if ($blockedChannel !== null) {
                return $this->skipPluginDeliveryForPreference($job, $transactionBy, $blockedChannel);
            }

            return $pluginHandler->execute($job, $transactionBy)
                ? ScheduledJobExecutionResult::done('Executed by plugin handler')
                : ScheduledJobExecutionResult::failed('Plugin handler reported failure');
        }

        return match ($jobType) {
            LookupService::JOB_TYPES_EMAIL => $this->executeEmailJob($job, $transactionBy),
            LookupService::JOB_TYPES_NOTIFICATION => $this->executeNotificationJob($job, $transactionBy),
            LookupService::JOB_TYPES_TASK => $this->executeTaskJob($job, $transactionBy)
                ? ScheduledJobExecutionResult::done()
                : ScheduledJobExecutionResult::failed('Task execution failed'),
            default => ScheduledJobExecutionResult::failed('Unknown job type: ' . $jobType),
        };
    }

    /**
     * Turn a blocked plugin delivery channel into the same audited `skipped_*`
     * outcome a core email/notification job produces when the recipient disabled
     * the channel (issue #36). The plugin handler is NOT invoked.
     */
    private function skipPluginDeliveryForPreference(
        ScheduledJob $job,
        string $transactionBy,
        string $blockedChannel,
    ): ScheduledJobExecutionResult {
        if ($blockedChannel === PluginScheduledJobDeliveryAwareInterface::CHANNEL_NOTIFICATION) {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_SKIPPED,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                sprintf('Plugin notification skipped: user %d disabled notifications', (int) $job->getUser()?->getId())
            );

            return ScheduledJobExecutionResult::skipped(
                LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_NOTIFICATIONS,
                'Recipient disabled notifications'
            );
        }

        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_SEND_MAIL_SKIPPED,
            $transactionBy,
            'scheduled_jobs',
            $job->getId(),
            false,
            sprintf('Plugin email skipped: user %d disabled emails', (int) $job->getUser()?->getId())
        );

        return ScheduledJobExecutionResult::skipped(
            LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_EMAILS,
            'Recipient disabled emails'
        );
    }

    /**
     * Execute a scheduled email job using the stored email config.
     *
     * @param ScheduledJob $job
     *   The scheduled email job being executed.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @return ScheduledJobExecutionResult
     *   `done` on success, `failed` on send error, or a skipped result when
     *   the recipient disabled emails and the policy respects preferences.
     */
    private function executeEmailJob(ScheduledJob $job, string $transactionBy): ScheduledJobExecutionResult
    {
        $config = $job->getConfig() ?? [];
        $emailConfig = $this->asAssocArray($config['email'] ?? null);

        $target = $this->resolvePrimaryEmailRecipient($job);
        $recipients = trim($target['email']);
        if ($recipients === '') {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SEND_MAIL_FAIL,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                'No email recipients were resolved for the scheduled job'
            );
            return ScheduledJobExecutionResult::failed('No email recipients resolved');
        }

        // Issue #29: respect the recipient's email preference unless the job is
        // explicitly flagged as required system mail (account/security).
        if (
            $target['policy'] !== LookupService::SCHEDULED_JOB_DELIVERY_POLICY_REQUIRED_SYSTEM
            && $target['user'] instanceof User
            && !$target['user']->receivesEmails()
        ) {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SEND_MAIL_SKIPPED,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                sprintf('Email skipped: user %d disabled emails', (int) $target['user']->getId())
            );
            return ScheduledJobExecutionResult::skipped(
                LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_EMAILS,
                'Recipient disabled emails'
            );
        }

        $subject = $this->asString($emailConfig['subject'] ?? '');
        $body = $this->asString($emailConfig['body'] ?? '');
        $fromEmail = $this->asString($emailConfig['from_email'] ?? MailTemplateDefaults::FROM_EMAIL);
        $fromName = $this->asString($emailConfig['from_name'] ?? MailTemplateDefaults::FROM_NAME);
        $replyTo = $this->asString($emailConfig['reply_to'] ?? $fromEmail);
        $isHtml = (bool) ($emailConfig['is_html'] ?? MailTemplateDefaults::IS_HTML);
        $attachments = is_array($emailConfig['attachments'] ?? null) ? $emailConfig['attachments'] : [];

        try {
            $email = (new Email())
                ->from(new Address($fromEmail, $fromName))
                ->replyTo($replyTo)
                ->to($recipients)
                ->subject($subject);

            // HTML mail is rendered into the branded, email-client-safe shell
            // (inline styles + the named email-style presets); plain text is
            // sent verbatim (issue #56 mail editor).
            $isHtml ? $email->html($this->mailHtmlRenderer->render($body)) : $email->text($body);

            // C18: a trace id to find the mail in a mailbox. It is not a duplicate guard (nothing deduplicates by it).
            $email->getHeaders()->addTextHeader('X-SelfHelp-Job', $job->getId() . '/' . $job->getAttempt());
            $domain = str_contains($fromEmail, '@') ? substr($fromEmail, (int) strrpos($fromEmail, '@') + 1) : 'selfhelp.invalid';
            $email->getHeaders()->addIdHeader('Message-ID', sprintf('job-%d-%d@%s', (int) $job->getId(), $job->getAttempt(), $domain !== '' ? $domain : 'selfhelp.invalid'));

            foreach ($attachments as $attachment) {
                // Action configs store the asset delivery URL (assets live
                // outside the docroot under a uuid, so it is never a file path).
                $reference = is_array($attachment) ? ($attachment['path'] ?? null) : null;
                $assetRef = is_array($attachment) && is_string($attachment['asset_ref'] ?? null) ? $attachment['asset_ref'] : null;
                $resolved = is_string($reference) && $reference !== '' ? $this->resolveAssetAttachment($reference, $assetRef) : null;
                if ($resolved === null) {
                    $this->logger->warning('Email attachment skipped: it is not an available asset', [
                        'jobId' => $job->getId(),
                        'attachment' => is_string($reference) ? $reference : null,
                    ]);
                    continue;
                }
                $email->attachFromPath($resolved[0], $resolved[1]);
            }

            $this->mailer->send($email);
            $success = true;
        } catch (\Throwable $e) {
            $this->logger->error('Mailer send failed', [
                'jobId' => $job->getId(),
                'error' => $e->getMessage(),
            ]);
            $success = false;
        }

        $this->transactionService->logTransaction(
            $success ? LookupService::TRANSACTION_TYPES_SEND_MAIL_OK : LookupService::TRANSACTION_TYPES_SEND_MAIL_FAIL,
            $transactionBy,
            'scheduled_jobs',
            $job->getId(),
            false,
            sprintf('Email %s to %s', $success ? 'sent' : 'failed', $recipients)
        );

        return $success
            ? ScheduledJobExecutionResult::done(sprintf('Email sent to %s', $recipients))
            : ScheduledJobExecutionResult::failed(sprintf('Email send failed to %s', $recipients));
    }

    /**
     * Execute a scheduled push-notification job using Firebase HTTP v1.
     *
     * @param ScheduledJob $job
     *   The scheduled notification job being executed.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @return ScheduledJobExecutionResult
     *   `done` on success, `failed` on error, or a skipped result when the
     *   target user disabled notifications.
     */
    private function executeNotificationJob(ScheduledJob $job, string $transactionBy): ScheduledJobExecutionResult
    {
        $config = $job->getConfig() ?? [];
        $notificationConfig = isset($config['notification']) && is_array($config['notification']) ? $config['notification'] : [];
        $user = $job->getUser();

        // Issue #29: never push to a known user who disabled notifications.
        // Push notifications have no `required_system` escape hatch.
        if ($user instanceof User && !$user->receivesNotifications()) {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_SKIPPED,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                sprintf('Notification skipped: user %d disabled notifications', (int) $user->getId())
            );
            return ScheduledJobExecutionResult::skipped(
                LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_NOTIFICATIONS,
                'Recipient disabled notifications'
            );
        }

        if (!$user || !$user->getDeviceToken()) {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_FAIL,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                'Notification failed because the user does not have a device token'
            );
            return ScheduledJobExecutionResult::failed('User has no device token');
        }

        $firebaseConfig = $this->cmsPreferences->getFirebaseConfig();
        if (!$firebaseConfig) {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_FAIL,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                'Notification failed because Firebase config is not available'
            );
            return ScheduledJobExecutionResult::failed('Firebase config unavailable');
        }

        $serviceAccount = $this->decodeFirebaseServiceAccount($firebaseConfig);
        if ($serviceAccount === null) {
            return ScheduledJobExecutionResult::failed('Invalid Firebase service account');
        }

        $accessToken = $this->createFirebaseAccessToken($serviceAccount);
        if ($accessToken === null) {
            return ScheduledJobExecutionResult::failed('Failed to obtain Firebase access token');
        }

        $payload = [
            'message' => [
                'token' => $user->getDeviceToken(),
                'notification' => [
                    'title' => $this->asString($notificationConfig['subject'] ?? ''),
                    'body' => $this->asString($notificationConfig['body'] ?? ''),
                ],
                'data' => [
                    'url' => $this->asString($notificationConfig['url'] ?? ''),
                ],
            ],
        ];

        $response = $this->postJson(
            sprintf('https://fcm.googleapis.com/v1/projects/%s/messages:send', $this->asString($serviceAccount['project_id'] ?? '')),
            $payload,
            [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ]
        );

        $result = $response['status'] >= 200 && $response['status'] < 300;

        $this->transactionService->logTransaction(
            $result ? LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_OK : LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_FAIL,
            $transactionBy,
            'scheduled_jobs',
            $job->getId(),
            false,
            sprintf('Push notification %s for user %d', $result ? 'sent' : 'failed', $user->getId())
        );

        return $result
            ? ScheduledJobExecutionResult::done(sprintf('Notification sent to user %d', (int) $user->getId()))
            : ScheduledJobExecutionResult::failed(sprintf('Notification failed for user %d', (int) $user->getId()));
    }

    /**
     * Execute a scheduled task job such as add/remove group membership.
     *
     * @param ScheduledJob $job
     *   The scheduled task job being executed.
     * @param string $transactionBy
     *   The transaction origin recorded in the audit trail.
     *
     * @return bool
     *   `true` when task execution succeeds, otherwise `false`.
     */
    private function executeTaskJob(ScheduledJob $job, string $transactionBy): bool
    {
        return $this->taskJobExecutorService->execute($job, $transactionBy);
    }

    /**
     * @return array<string, mixed>|null
     *   Decoded Firebase service-account config or `null` when invalid.
     */
    private function decodeFirebaseServiceAccount(string $firebaseConfig): ?array
    {
        $configString = is_file($firebaseConfig) ? (string) file_get_contents($firebaseConfig) : $firebaseConfig;
        $decoded = json_decode($configString, true);

        if (!is_array($decoded) || !isset($decoded['project_id'], $decoded['client_email'], $decoded['private_key'])) {
            $this->logger->error('Invalid Firebase configuration for notification job');
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $serviceAccount
     *   The decoded Firebase service-account config.
     *
     * @return string|null
     *   An OAuth access token for Firebase Messaging, or `null` on failure.
     */
    private function createFirebaseAccessToken(array $serviceAccount): ?string
    {
        $now = time();
        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode((string) json_encode([
            'iss' => $serviceAccount['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'exp' => $now + 3600,
            'iat' => $now,
        ]));

        $unsignedJwt = $header . '.' . $payload;
        $privateKey = openssl_pkey_get_private($this->asString($serviceAccount['private_key'] ?? ''));
        if ($privateKey === false) {
            $this->logger->error('Failed to load Firebase private key');
            return null;
        }

        $signature = '';
        if (!openssl_sign($unsignedJwt, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            $this->logger->error('Failed to sign Firebase JWT');
            return null;
        }

        $assertion = $unsignedJwt . '.' . $this->base64UrlEncode($this->asString($signature));
        $response = $this->postForm('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded) || !isset($decoded['access_token'])) {
            $this->logger->error('Failed to exchange Firebase JWT for access token', ['response' => $response['body']]);
            return null;
        }

        return $this->asString($decoded['access_token']);
    }

    /**
     * Encode binary data using base64url formatting required by JWT.
     *
     * @param string $value
     *   The raw value to encode.
     *
     * @return string
     *   The base64url-encoded representation.
     */
    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param array<string, string> $data
     *   Form fields to send.
     * @return array{status: int, body: string}
     *   HTTP status and response body.
     */
    private function postForm(string $url, array $data): array
    {
        return $this->sendHttpRequest($url, http_build_query($data), [
            'Content-Type: application/x-www-form-urlencoded',
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     *   JSON payload to send.
     * @param list<string> $headers
     *   HTTP headers to include with the request.
     * @return array{status: int, body: string}
     *   HTTP status and response body.
     */
    private function postJson(string $url, array $payload, array $headers): array
    {
        return $this->sendHttpRequest($url, (string) json_encode($payload), $headers);
    }

    /**
     * @param list<string> $headers
     *   HTTP headers to include with the request.
     * @return array{status: int, body: string}
     *   HTTP status and response body.
     */
    private function sendHttpRequest(string $url, string $body, array $headers): array
    {
        $status = 0;
        $responseBody = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
            ]);
            $responseBody = (string) curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);

            return ['status' => $status, 'body' => $responseBody];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'ignore_errors' => true,
                'timeout' => 30,
            ],
        ]);
        $responseBody = (string) @file_get_contents($url, false, $context);
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $matches)) {
            $status = (int) $matches[1];
        }

        return ['status' => $status, 'body' => $responseBody];
    }

    /**
     * Invalidate scheduled-job cache entries after a state change.
     *
     * @param int $jobId
     *   The scheduled job id whose cache should be invalidated.
     */
    private function invalidateJobCache(int $jobId): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->invalidateItemAndLists("scheduledJob_{$jobId}");

        $this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SCHEDULED_JOB, $jobId);
    }

}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\Action;
use App\Entity\ActionTriggerLog;
use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Lookup;
use App\Entity\ScheduledJob;
use App\Entity\ScheduledJobRecipient;
use App\Entity\ScheduledJobReminder;
use App\Entity\User;
use App\Repository\AssetRepository;
use App\Service\Auth\MailTemplateDefaults;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Admin\AssetVersionService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Text\SystemTextResolver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Email;

/**
 * Creates scheduled jobs: it persists a job with its structured config, its recipient snapshots and its reminder
 * metadata, and rings the scheduler's doorbell when the job is due.
 *
 * This is the one place jobs are created (action jobs, user-validation emails, direct emails, notifications, task jobs,
 * plugin jobs, the planning job). Running a job is the work of {@see ScheduledJobExecutor}; ending or changing a job from
 * outside its run is the work of {@see ScheduledJobStatusService} and {@see UnfinishedJobService}.
 */
class JobSchedulerService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TransactionService $transactionService,
        private readonly CmsPreferenceService $cmsPreferences,
        private readonly LoggerInterface $logger,
        private readonly CacheService $cache,
        private readonly AssetRepository $assetRepository,
        private readonly AssetStorageService $assetStorage,
        private readonly ScheduledJobWakeSignal $wakeSignal,
        private readonly AssetVersionService $assetVersions,
        private readonly SystemTextResolver $systemTexts,
        private readonly TranslationResolver $translations,
        private readonly ClockInterface $clock,
        private readonly UserClock $userClock,
    ) {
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
    public function wakeSchedulerWhenDue(ScheduledJob $job): void
    {
        $dueAt = \DateTimeImmutable::createFromInterface($job->getDateToBeExecuted())->setTimezone(new \DateTimeZone('UTC'));
        if ($dueAt <= $this->userClock->now($job->getUser()?->getId())) {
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
        $languageId = $this->translations->effectiveDefaultLanguageId();
        $defaultConfig = array_merge(
            [
                'from_email'       => MailTemplateDefaults::FROM_EMAIL,
                'from_name'        => MailTemplateDefaults::FROM_NAME,
                'reply_to'         => MailTemplateDefaults::REPLY_TO,
                'recipient_emails' => null,
                'subject'          => $this->systemTexts->resolve('mail.confirm.subject', $languageId),
                'body'             => $this->systemTexts->resolve('mail.confirm.body', $languageId),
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
            'date_to_be_executed' => \DateTime::createFromInterface($this->userClock->now($userId))->setTimezone(new \DateTimeZone('UTC')),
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
            'date_to_be_executed' => $dateToExecute ?? \DateTime::createFromInterface($this->userClock->now($userId))->setTimezone(new \DateTimeZone('UTC')),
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

        $scheduledJob = new ScheduledJob(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), PublicId::generate());
        $scheduledJob->setUser($user);
        $scheduledJob->setJobType($jobType);
        $scheduledJob->setStatus($status);
        $scheduledJob->setDescription($this->asString($jobData['description'] ?? ''));
        $scheduledJob->setDateToBeExecuted(
            $dateToBeExecuted instanceof \DateTimeInterface
                ? $dateToBeExecuted
                : \DateTime::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))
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
        if (is_array($explicit)) {
            foreach ($explicit as $recipient) {
                if (is_array($recipient)) {
                    $this->persistRecipientSnapshot($job, $this->asAssocArray($recipient));
                }
            }
        }

        if ($job->getJobType()->getLookupCode() !== LookupService::JOB_TYPES_NOTIFICATION) {
            return;
        }
        $user = $job->getUser();
        if (!$user instanceof User) {
            return;
        }
        foreach ($job->getRecipients() as $existing) {
            if ($existing->getChannel() === ScheduledJobRecipient::CHANNEL_NOTIFICATION) {
                return;
            }
        }
        $this->persistRecipientSnapshot($job, [
            'channel' => ScheduledJobRecipient::CHANNEL_NOTIFICATION,
            'recipient_type' => ScheduledJobRecipient::RECIPIENT_TYPE_TO,
            'user_id' => $user->getId(),
            'resolved_from' => ScheduledJobRecipient::RESOLVED_FROM_USER,
        ]);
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

        $snapshot = new ScheduledJobRecipient(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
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
}

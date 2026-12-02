<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Action;

use App\Entity\Action;
use App\Entity\DataTable;
use App\Entity\Language;
use App\Entity\User;
use App\Plugin\ScheduledJob\PluginActionJobTypes;
use App\Repository\DataTableRepository;
use App\Repository\UserRepository;
use App\Service\Auth\MailTemplateDefaults;
use App\Service\Auth\MailTemplateService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\BaseService;
use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Service\Core\UserClock;
use App\Service\Core\VariableResolverService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Expands one pinned version of an action into concrete scheduled jobs (contracts C5, C16, C17).
 *
 * The scheduler iterates the blocks the participant got, evaluates block/job/reminder conditions (recording the values
 * they were judged on), calculates execution times on the clock of the participant (C11), and persists the parent
 * jobs and their reminder children with everything that lets a later reader say where they came from: `action_ref`,
 * `record_ref`, `position` by stable keys, `arm`, the trigger log and the person the job is about.
 *
 * It plans from the {@see ActionSnapshot} it is given and never reads the live action. A failure to create a job is
 * an exception (the planner rolls the whole plan back); with `$dryRun` nothing is written and every job that would
 * have been created is described instead.
 */
class ActionSchedulerService extends BaseService
{
    public function __construct(
        private readonly ActionConditionEvaluatorService $conditionEvaluator,
        private readonly ActionScheduleCalculatorService $scheduleCalculator,
        private readonly ActionConfigRuntimeService $configRuntimeService,
        private readonly JobSchedulerService $jobSchedulerService,
        private readonly UserRepository $userRepository,
        private readonly DataTableRepository $dataTableRepository,
        private readonly ActionTemplateContextBuilder $templateContextBuilder,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly MailTemplateService $mailTemplateService,
        private readonly VariableResolverService $variableResolverService,
        private readonly UserClock $clock,
        private readonly EntityManagerInterface $entityManager,
        // The job types of enabled plugins (C12). Optional so a scheduler built by hand plans core jobs only.
        private readonly ?PluginActionJobTypes $pluginJobTypes = null
    ) {
    }

    /**
     * Schedule every job produced by a resolved action runtime configuration.
     *
     * @param array<string, mixed> $runtimeConfig
     *   The fully interpolated configuration of the pinned version.
     * @param int[] $recipientUserIds
     *   The recipient user ids selected for this action execution.
     * @param list<string>|null $arm
     *   The keys of the blocks the participant got (C9); null when the action is not randomized and every block applies.
     * @param bool $dryRun
     *   Describe the jobs instead of creating them.
     * @param int|null $triggerLogId
     *   The trigger log row the jobs belong to.
     */
    public function schedule(
        ActionSnapshot $snapshot,
        array $runtimeConfig,
        ActionTriggerContext $context,
        array $recipientUserIds,
        ?array $arm,
        bool $dryRun = false,
        ?int $triggerLogId = null,
    ): ActionPlanResult {
        /** @var list<PlannedJob> $planned */
        $planned = [];
        $outcomes = new ActionOutcomeBuilder();
        /** @var array<string, true> $reasons */
        $reasons = [];

        $blocksConfig = array_values($this->asArray($runtimeConfig[ActionConfig::BLOCKS] ?? null));
        $storedBlocks = array_values($this->asArray($snapshot->config[ActionConfig::BLOCKS] ?? null));
        $firstBlock = $this->toConfigArray($blocksConfig[0] ?? null);
        $firstBlockJobs = array_values($this->asArray($firstBlock[ActionConfig::JOBS] ?? null));
        $firstJob = $this->toConfigArray($firstBlockJobs[0] ?? null);
        try {
            $firstJobDates = $this->scheduleCalculator->calculateDates(
                $runtimeConfig,
                $firstJob,
                ActionScheduleContext::forTimezone(null, $this->clock->realNow(), $context->submittedValues),
            );
        } catch (ActionScheduleException) {
            $firstJobDates = [];
        }
        $iterations = $this->configRuntimeService->getIterationCount($runtimeConfig, count($firstJobDates));

        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            foreach ($blocksConfig as $blockIndex => $blockRaw) {
                $block = $this->toConfigArray($blockRaw);
                $blockKey = $this->asString($block[ActionConfig::KEY] ?? '');
                $outcomes->block($blockIndex);

                if ($arm !== null && !in_array($blockKey, $arm, true)) {
                    $outcomes->blockNotPicked($blockIndex);
                    continue;
                }

                $blockCondition = $this->conditionEvaluator->evaluate($this->conditionArg($block[ActionConfig::CONDITION] ?? null), $context->userId, 'action.block');
                if (!$blockCondition->passed) {
                    $outcomes->blockSkipped($blockIndex, $blockCondition->isError() ? 'condition_error' : 'condition_false', $blockCondition->inputs);
                    if ($blockCondition->isError()) {
                        $reasons['condition_error'] = true;
                    }
                    continue;
                }

                $storedBlock = $this->toConfigArray($storedBlocks[$blockIndex] ?? null);
                $storedJobs = array_values($this->asArray($storedBlock[ActionConfig::JOBS] ?? null));

                foreach (array_values($this->asArray($block[ActionConfig::JOBS] ?? null)) as $jobIndex => $jobRaw) {
                    if (!is_array($jobRaw)) {
                        continue;
                    }
                    $job = $this->toConfigArray($jobRaw);
                    $storedJob = $this->toConfigArray($storedJobs[$jobIndex] ?? null);
                    $jobKey = $this->asString($job[ActionConfig::KEY] ?? '');

                    foreach ($recipientUserIds as $recipientUserId) {
                        $jobCondition = $this->conditionEvaluator->evaluate($this->conditionArg($job[ActionConfig::CONDITION] ?? null), $recipientUserId, 'action.job');
                        if (!$jobCondition->passed) {
                            $outcomes->jobSkipped($blockIndex, $jobIndex, $recipientUserId, $jobCondition->isError() ? 'condition_error' : 'condition_false', $jobCondition->inputs);
                            if ($jobCondition->isError()) {
                                $reasons['condition_error'] = true;
                            }
                            continue;
                        }

                        $recipientUser = $this->userRepository->find($recipientUserId);
                        $clockUserId = $this->clock->isTestUser($context->userId) ? $context->userId : $recipientUserId;
                        $scheduleContext = ActionScheduleContext::forTimezone(
                            $this->resolveRecipientTimezoneId($recipientUser instanceof User ? $recipientUser : null),
                            $this->clock->now($clockUserId),
                            $context->submittedValues,
                        );

                        try {
                            $executionDates = $this->scheduleCalculator->calculateDates($runtimeConfig, $job, $scheduleContext);
                        } catch (ActionScheduleException $e) {
                            $outcomes->jobSkipped($blockIndex, $jobIndex, $recipientUserId, $e->reason);
                            $reasons[$e->reason] = true;
                            continue;
                        }
                        $executionDate = $executionDates[$iteration] ?? end($executionDates);
                        if (!$executionDate instanceof \DateTimeImmutable) {
                            continue;
                        }

                        $position = [
                            'block_key' => $blockKey,
                            'job_key' => $jobKey,
                            'reminder_key' => null,
                            'block' => $blockIndex,
                            'job' => $jobIndex,
                            'reminder' => null,
                            'iteration' => $iteration,
                        ];
                        $createdJobs = $this->scheduleSingleJob(
                            $snapshot,
                            $runtimeConfig,
                            $context,
                            $job,
                            $recipientUserId,
                            $executionDate,
                            $position,
                            $arm,
                            $dryRun,
                            $triggerLogId,
                            scheduleContext: $scheduleContext,
                            storedPluginConfig: $this->toConfigArray($storedJob[ActionConfig::PLUGIN_CONFIG] ?? null),
                        );
                        if ($createdJobs === null) {
                            $outcomes->jobSkipped($blockIndex, $jobIndex, $recipientUserId, 'plugin_missing');
                            $reasons['plugin_missing'] = true;
                            continue;
                        }
                        if ($createdJobs === []) {
                            $outcomes->jobSkipped($blockIndex, $jobIndex, $recipientUserId, 'no_recipient');
                            continue;
                        }

                        foreach ($createdJobs as $createdJob) {
                            $planned[] = $createdJob;
                        }

                        // Reminders attach to the primary (first) materialized
                        // job; fanned-out hardcoded recipients do not get their
                        // own reminder chains.
                        $reminders = $this->scheduleReminders(
                            $snapshot,
                            $runtimeConfig,
                            $context,
                            $job,
                            $recipientUserId,
                            $createdJobs[0],
                            $executionDate,
                            $position,
                            $arm,
                            $dryRun,
                            $triggerLogId,
                            $outcomes,
                            $blockIndex,
                            $jobIndex,
                        );
                        foreach ($reminders as $reminderJob) {
                            $planned[] = $reminderJob;
                            $createdJobs[] = $reminderJob;
                        }

                        foreach ($createdJobs as $createdJob) {
                            $outcomes->jobPlanned($blockIndex, $jobIndex, $recipientUserId, $createdJob->id(), $createdJob->preview);
                        }
                    }
                }
            }
        }

        return new ActionPlanResult($planned, $outcomes->toArray(), array_keys($reasons));
    }

    /**
     * Create a single scheduled job entity from an action job definition.
     *
     * @param array<string, mixed> $runtimeConfig
     *   The fully interpolated action configuration.
     * @param array<string, mixed> $job
     *   The action job definition being materialized.
     * @param array<string, mixed> $position
     *   Where the job comes from in the action (C5): the keys of its block, job and reminder, their indexes, the iteration.
     * @param list<string>|null $arm
     *   The blocks the participant got.
     * @param array<string, mixed> $storedPluginConfig
     *   The `plugin_config` of the job as it is saved (not interpolated); only plugin jobs read it.
     *
     * @return list<PlannedJob>|null
     *   The created scheduled jobs. Email jobs fan out into one job per
     *   resolved recipient address; all other job types yield a single job.
     *   Empty when nothing could be scheduled; null when the job belongs to a plugin that is not enabled.
     */
    private function scheduleSingleJob(
        ActionSnapshot $snapshot,
        array $runtimeConfig,
        ActionTriggerContext $context,
        array $job,
        int $recipientUserId,
        \DateTimeImmutable $executionDate,
        array $position,
        ?array $arm,
        bool $dryRun,
        ?int $triggerLogId,
        ?PlannedJob $parentJob = null,
        ?DataTable $reminderDataTable = null,
        ?\DateTimeImmutable $reminderSessionStart = null,
        ?\DateTimeImmutable $reminderSessionEnd = null,
        ?ActionScheduleContext $scheduleContext = null,
        array $storedPluginConfig = []
    ): ?array {
        $user = $this->userRepository->find($recipientUserId);
        if (!$user instanceof User) {
            return [];
        }

        $actionJobType = $this->asString($job[ActionConfig::JOB_TYPE] ?? '');
        $notificationConfig = $this->toConfigArray($job[ActionConfig::NOTIFICATION] ?? null);
        $onJobExecute = $this->toConfigArray($job[ActionConfig::ON_JOB_EXECUTE] ?? null);

        // C12: a job whose type is not one of the core types belongs to an enabled plugin. A reminder
        // (it has a parent job) is always a core job.
        $pluginJobType = null;
        if ($parentJob === null && !PluginActionJobTypes::isCoreType($actionJobType)) {
            $pluginJobType = $this->pluginJobTypes?->find($actionJobType);
            if ($pluginJobType === null) {
                // The plugin was disabled or removed after the action was saved: plan nothing rather than a core job.
                return null;
            }
        }

        // C26: a job planned from a record trigger keeps the version reference; a reminder too (F339).
        $recordRef = $context->recordRef;

        $jobData = [
            'type' => $this->resolveScheduledJobType($job, $notificationConfig),
            'description' => $this->asString($job[ActionConfig::JOB_NAME] ?? sprintf('Scheduled job for action %s', $snapshot->name)),
            'date_to_be_executed' => $executionDate,
            'user_id' => $recipientUserId,
            'action' => $this->entityManager->getReference(Action::class, $snapshot->id),
            'action_ref' => $snapshot->ref(),
            'position' => $position,
            'arm' => $arm,
            'trigger_log_id' => $triggerLogId,
            'subject_user_id' => $context->userId,
            'dataTable' => $context->dataTable,
            'dataRow' => $context->dataRow,
            'record_ref' => $recordRef,
            'parent_job' => $parentJob?->job,
            'reminder_data_table' => $reminderDataTable,
            'reminder_session_start' => $reminderSessionStart,
            'reminder_session_end' => $reminderSessionEnd,
            'condition' => $this->normalizeExecutionCondition($this->conditionArg($onJobExecute[ActionConfig::CONDITION] ?? null)),
            'schedule' => $this->buildScheduleMetadata($job, $user, $scheduleContext, $executionDate),
            'action_job_type' => $actionJobType,
            'is_reminder' => $parentJob !== null,
        ];

        if ($pluginJobType !== null) {
            $jobData['type'] = $actionJobType;
            $jobData['plugin_job_config'] = [
                'plugin_config' => $this->renderPluginConfig($pluginJobType['config_schema'], $storedPluginConfig, $user, $context),
                'record_id' => $context->dataRow?->getId(),
                'record_ref' => $recordRef,
                'data_table_id' => $context->dataTable?->getId(),
                'trigger' => $context->triggerType,
            ];

            return [$this->persist($jobData, $context, $dryRun)];
        }

        if ($jobData['type'] === LookupService::JOB_TYPES_EMAIL) {
            return $this->scheduleEmailJobs($snapshot, $jobData, $runtimeConfig, $notificationConfig, $user, $recipientUserId, $context, $dryRun);
        }

        if ($jobData['type'] === LookupService::JOB_TYPES_TASK) {
            $jobData['task_config'] = [
                'task_type' => $actionJobType,
                'groups' => $job[ActionConfig::JOB_ADD_REMOVE_GROUPS] ?? [],
                'reason' => $snapshot->name,
            ];
        } else {
            $jobData['notification_config'] = $this->buildNotificationConfig($snapshot, $notificationConfig, $user, $context);
        }

        return [$this->persist($jobData, $context, $dryRun)];
    }

    /**
     * Create the job, or, in a dry run, only describe it. A failure to create is an exception: the plan is one transaction
     * and either all of it is there or none of it.
     *
     * @param array<string, mixed> $jobData
     */
    private function persist(array $jobData, ActionTriggerContext $context, bool $dryRun): PlannedJob
    {
        if ($dryRun) {
            return new PlannedJob(null, $this->previewOf($jobData));
        }

        return new PlannedJob($this->jobSchedulerService->scheduleJobStrict($jobData, $context->transactionBy), []);
    }

    /**
     * What a dry run reports for one job it would create: its type, recipient, date and rendered subject.
     *
     * @param array<string, mixed> $jobData
     * @return array<string, mixed>
     */
    private function previewOf(array $jobData): array
    {
        $date = $jobData['date_to_be_executed'] ?? null;
        $email = $this->toConfigArray($jobData['email_config'] ?? null);
        $notification = $this->toConfigArray($jobData['notification_config'] ?? null);
        $task = $this->toConfigArray($jobData['task_config'] ?? null);
        $subject = $email['subject'] ?? $notification['subject'] ?? null;

        return [
            'type' => $this->asString($jobData['type'] ?? ''),
            'action_job_type' => $this->asString($jobData['action_job_type'] ?? ''),
            'description' => $this->asString($jobData['description'] ?? ''),
            'recipient_user_id' => isset($jobData['user_id']) ? $this->asInt($jobData['user_id']) : null,
            'recipient_email' => is_string($email['recipient_emails'] ?? null) ? $email['recipient_emails'] : null,
            'execute_at' => $date instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM) : null,
            'subject' => is_string($subject) ? $subject : null,
            'is_reminder' => ($jobData['is_reminder'] ?? false) === true,
            'task' => $task === [] ? null : $this->asString($task['task_type'] ?? ''),
            'position' => $jobData['position'] ?? null,
        ];
    }

    /**
     * Materialize one email scheduled job per resolved recipient address.
     *
     * The recipient field is rendered against the action recipient, then split
     * on `;`/`,` so an admin can address several mailboxes (e.g.
     * `{{recipient.email}};therapist@example.org`). Each address becomes its own
     * job with its own recipient snapshot, and is linked to a SelfHelp user when
     * the address matches one (so issue-#29 preference enforcement applies per
     * address). External addresses are scheduled with no linked user.
     *
     * @param array<string, mixed> $baseJobData
     *   The shared job payload (type/description/schedule/condition/links).
     * @param array<string, mixed> $runtimeConfig
     *   The fully interpolated action configuration.
     * @param array<string, mixed> $notificationConfig
     *   The action notification section for the email job.
     * @param int $recipientUserId
     *   The action recipient user id (owner of the `{{recipient.*}}` context).
     * @param ActionTriggerContext $context
     *   The trigger context, source of the `{{record.*}}` submitted values.
     *
     * @return list<PlannedJob>
     *   One scheduled job per resolved address (empty when none resolve).
     */
    private function scheduleEmailJobs(
        ActionSnapshot $snapshot,
        array $baseJobData,
        array $runtimeConfig,
        array $notificationConfig,
        User $recipient,
        int $recipientUserId,
        ActionTriggerContext $context,
        bool $dryRun,
    ): array {
        $emailConfig = $this->buildEmailConfig($snapshot, $notificationConfig, $recipient, $context);
        $addresses = $this->resolveRecipientAddresses($runtimeConfig, $notificationConfig, $recipient, $context);
        if ($addresses === []) {
            return [];
        }

        $policy = $this->asString($emailConfig['delivery_policy'] ?? LookupService::SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES);
        $recipientEmail = (string) ($recipient->getEmail() ?? '');

        $jobs = [];
        foreach ($addresses as $address) {
            // The action recipient's own mailbox keeps their user id; any extra
            // hardcoded address is matched to a user by email (preference
            // enforcement) or scheduled unlinked when it is external.
            if ($recipientEmail !== '' && strcasecmp($address, $recipientEmail) === 0) {
                $addressUserId = $recipientUserId;
            } else {
                $addressUser = $this->userRepository->findOneBy(['email' => $address]);
                $addressUserId = $addressUser instanceof User ? (int) $addressUser->getId() : null;
            }
            $hasUser = $addressUserId !== null && $addressUserId > 0;

            $jobData = $baseJobData;
            $jobData['email_config'] = $emailConfig + ['recipient_emails' => $address];

            if ($hasUser) {
                $jobData['user_id'] = $addressUserId;
            } else {
                // External address: keep the job unlinked so it is delivered
                // unconditionally (no user preference to honour).
                unset($jobData['user_id']);
            }

            $jobData['recipients'] = [[
                'channel' => 'email',
                'recipient_type' => 'to',
                'recipient_email' => $address,
                'user_id' => $hasUser ? $addressUserId : null,
                'delivery_policy' => $policy,
                'resolved_from' => $hasUser ? 'user_email' : 'external_email',
            ]];

            $jobs[] = $this->persist($jobData, $context, $dryRun);
        }

        return $jobs;
    }

    /**
     * Build the persisted schedule metadata for a scheduled job.
     *
     * Stores the schedule kind (`wall_clock`: the job was planned for a local time of day, so it moves with the
     * recipient's timezone; a relative job ("after N hours") keeps its instant, F104) and the wall-clock intent
     * (timezone + rule) so queued future wall-clock jobs can be recalculated when the recipient changes timezone.
     *
     * @param array<string, mixed> $job
     *   The action job definition being materialized.
     * @param \DateTimeImmutable $executionDate
     *   The resolved UTC execution instant, used to derive the wall-clock
     *   `local_datetime` intent for the recipient timezone.
     *
     * @return array<string, mixed>
     *   The schedule metadata stored under `config.schedule`.
     */
    private function buildScheduleMetadata(array $job, User $user, ?ActionScheduleContext $scheduleContext, \DateTimeImmutable $executionDate): array
    {
        $scheduleRule = $this->toConfigArray($job[ActionConfig::SCHEDULE_TIME] ?? null);
        $timezone = $scheduleContext->timezone ?? new \DateTimeZone('UTC');
        $userTz = $user->getTimezone()?->getLookupCode();
        $timezoneSource = (is_string($userTz) && $userTz !== '') ? 'user' : 'cms_default';
        $isWallClock = $scheduleContext !== null && $this->scheduleCalculator->isWallClockSchedule($scheduleRule);

        return [
            'wall_clock' => $isWallClock,
            'kind' => $isWallClock ? 'wall_clock' : 'relative',
            'local_datetime' => $executionDate->setTimezone($timezone)->format('Y-m-d\TH:i:s'),
            'timezone' => $timezone->getName(),
            'timezone_source' => $timezoneSource,
            'rule' => $scheduleRule,
        ];
    }

    /**
     * Schedule reminder jobs that belong to a previously scheduled parent job.
     *
     * @param array<string, mixed> $runtimeConfig
     *   The fully interpolated action configuration.
     * @param array<string, mixed> $job
     *   The parent job definition containing reminder settings.
     * @param array<string, mixed> $parentPosition
     *   The position of the parent job.
     * @param list<string>|null $arm
     *   The blocks the participant got.
     * @param ActionOutcomeBuilder $outcomes
     *   The account of the plan; a reminder whose condition does not hold is noted there, under the parent's block and job.
     *
     * @return list<PlannedJob>
     *   The reminder jobs created for the parent job.
     */
    private function scheduleReminders(
        ActionSnapshot $snapshot,
        array $runtimeConfig,
        ActionTriggerContext $context,
        array $job,
        int $recipientUserId,
        PlannedJob $parentJob,
        \DateTimeImmutable $parentExecutionDate,
        array $parentPosition,
        ?array $arm,
        bool $dryRun,
        ?int $triggerLogId,
        ActionOutcomeBuilder $outcomes,
        int $blockIndex,
        int $jobIndex,
    ): array {
        $scheduledJobs = [];
        $reminders = $job[ActionConfig::REMINDERS] ?? [];
        if (!is_array($reminders) || $reminders === []) {
            return [];
        }

        $reminderDataTable = $this->resolveReminderDataTable($job[ActionConfig::REMINDER_FORM_ID] ?? null);

        foreach (array_values($reminders) as $reminderIndex => $reminder) {
            if (!is_array($reminder)) {
                continue;
            }
            $reminder = $this->toConfigArray($reminder);

            $condition = $this->conditionEvaluator->evaluate($this->conditionArg($reminder[ActionConfig::CONDITION] ?? null), $recipientUserId, 'action.reminder');
            if (!$condition->passed) {
                $outcomes->reminderSkipped(
                    $blockIndex,
                    $jobIndex,
                    $recipientUserId,
                    $reminderIndex,
                    $condition->isError() ? 'condition_error' : 'condition_false',
                    $condition->inputs,
                );
                continue;
            }

            $schedule = $this->toConfigArray($reminder[ActionConfig::SCHEDULE_TIME] ?? null);
            $executionDate = $this->scheduleCalculator->calculateReminderDate($parentExecutionDate, $schedule);
            $sessionWindow = $this->scheduleCalculator->calculateReminderSessionWindow($parentExecutionDate, $executionDate, $schedule);

            $position = $parentPosition;
            $position['reminder_key'] = $this->asString($reminder[ActionConfig::KEY] ?? '');
            $position['reminder'] = $reminderIndex;

            $reminderJobs = $this->scheduleSingleJob(
                $snapshot,
                $runtimeConfig,
                $context,
                $reminder,
                $recipientUserId,
                $executionDate,
                $position,
                $arm,
                $dryRun,
                $triggerLogId,
                $parentJob,
                $reminderDataTable,
                $sessionWindow['start'],
                $sessionWindow['end']
            );

            foreach ($reminderJobs ?? [] as $reminderJob) {
                $scheduledJobs[] = $reminderJob;
            }
        }

        return $scheduledJobs;
    }

    /**
     * Resolve an action subject/body value.
     *
     * Admin-authored subjects/bodies are stored as CMS translation keys (the key based
     * `block_<block key>.job_<job key>.notification.subject`, C17); this maps the key to the
     * recipient's language content of the pinned version (falling back to the CMS default language).
     * Literal text and `{{...}}` placeholders that are not translation keys
     * pass through unchanged, so the value is always safe to render afterwards.
     */
    private function resolveActionText(ActionSnapshot $snapshot, string $value, User $recipient): string
    {
        if ($value === '') {
            return $value;
        }

        $languageIds = [];
        foreach ([$recipient->getLanguage()?->getId(), $this->cmsPreferenceService->getEffectiveDefaultLanguageId()] as $languageId) {
            if (is_int($languageId) && $languageId > 0 && !in_array($languageId, $languageIds, true)) {
                $languageIds[] = $languageId;
            }
        }

        foreach ($languageIds as $languageId) {
            $content = $snapshot->text($value, $languageId);
            if ($content !== null) {
                return $content;
            }
        }

        return $value;
    }

    /**
     * Build the structured action template context for one recipient, populating
     * all three documented scopes so every token the picker offers actually
     * resolves at render time (issue #56 v2):
     *  - `recipient.*` from the recipient user + active validation code,
     *  - `record.<field_key>` from the trigger's submitted values (already keyed
     *    by the immutable storage field_key, so it matches the picker tokens),
     *  - `system.*` (+ global values) from {@see VariableResolverService} — the
     *    same source a page/section render uses, so `{{system.*}}` interpolates
     *    identically everywhere.
     *
     * @return array<string, mixed>
     *   The structured context keyed by scope (`recipient`, `record`, `system`).
     */
    private function buildTemplateContext(User $recipient, ActionTriggerContext $context): array
    {
        return $this->templateContextBuilder->buildContext(
            $recipient,
            $this->getActiveValidationCode($recipient),
            $context->submittedValues,
            $this->resolveSystemScope($recipient)
        );
    }

    /**
     * Resolve the `system.*` scope values (project name, date/time, user,
     * platform, maintenance note + global values) via the shared resolver, so
     * action templates interpolate the same `{{system.*}}` set as page/section
     * content. Localised to the recipient's language for global-value
     * translation, falling back to the CMS default language.
     *
     * @return array<string, mixed>
     */
    private function resolveSystemScope(User $recipient): array
    {
        $languageId = $recipient->getLanguage()?->getId();
        if (!is_int($languageId) || $languageId <= Language::INDEPENDENT_ID) {
            $languageId = $this->cmsPreferenceService->getEffectiveDefaultLanguageId();
        }

        return $this->variableResolverService->getAllVariables(null, $languageId, true);
    }

    /**
     * Resolve the timezone identifier used to interpret a recipient's
     * wall-clock action schedules. Falls back to the CMS default, then UTC.
     */
    private function resolveRecipientTimezoneId(?User $user): string
    {
        $userTz = $user?->getTimezone()?->getLookupCode();
        if (is_string($userTz) && $userTz !== '') {
            return $userTz;
        }

        $default = $this->cmsPreferenceService->getDefaultTimezoneCode();

        return $default !== '' ? $default : 'UTC';
    }

    /**
     * Coerce a mixed JSON-config section into a string-keyed array.
     *
     * Action configuration sections are decoded JSON objects, so their keys are
     * always strings at runtime; this normalizes PHPStan's view accordingly and
     * returns an empty array for non-array inputs.
     *
     * @return array<string, mixed>
     */
    private function toConfigArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }

    /**
     * Coerce a mixed condition payload into the shape accepted by the evaluator.
     *
     * @return array<string, mixed>|string|null
     */
    private function conditionArg(mixed $condition): array|string|null
    {
        if ($condition === null || is_string($condition)) {
            return $condition;
        }

        return is_array($condition) ? $this->toConfigArray($condition) : null;
    }

    /**
     * The `plugin_config` of a plugin job for one recipient (contract C12): the properties the
     * plugin's schema marks `format: variable-text` get their `{{variables}}` resolved like the
     * texts of core jobs (`{{recipient.*}}`, `{{record.<field>}}`, `{{system.*}}`); every other
     * property is passed on as stored.
     *
     * @param array<string, mixed> $configSchema
     *   The job type's flat JSON Schema.
     * @param array<string, mixed> $storedConfig
     *   The `plugin_config` as the editor saved it.
     *
     * @return array<string, mixed>
     */
    private function renderPluginConfig(array $configSchema, array $storedConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        $properties = $this->asArray($configSchema['properties'] ?? null);
        $rendered = $storedConfig;
        $context = null;

        foreach ($storedConfig as $name => $value) {
            $property = $this->asArray($properties[$name] ?? null);
            if (($property['format'] ?? null) !== 'variable-text' || !is_string($value) || $value === '') {
                continue;
            }

            $context ??= $this->buildTemplateContext($recipient, $triggerContext);
            $rendered[$name] = $this->templateContextBuilder->render($value, $context);
        }

        return $rendered;
    }

    /**
     * Resolve the concrete delivery addresses for an email job.
     *
     * For group/user-targeted actions each recipient user is already iterated,
     * so we deliver to that user's own mailbox. Otherwise the configured
     * recipient template is rendered per recipient and split into addresses.
     *
     * @param array<string, mixed> $runtimeConfig
     *   The fully interpolated action configuration.
     * @param array<string, mixed> $notificationConfig
     *   The action notification section for the email job.
     *
     * @return list<string>
     *   The trimmed, de-duplicated, non-empty recipient addresses.
     */
    private function resolveRecipientAddresses(array $runtimeConfig, array $notificationConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        if (($runtimeConfig[ActionConfig::TARGET_GROUPS] ?? false) === true) {
            return $this->splitAddresses((string) ($recipient->getEmail() ?? ''));
        }

        $context = $this->buildTemplateContext($recipient, $triggerContext);
        $rendered = $this->templateContextBuilder->render(
            $this->asString($notificationConfig[ActionConfig::RECIPIENT] ?? ''),
            $context
        );

        return $this->splitAddresses($rendered);
    }

    /**
     * Split a `;`/`,` separated recipient string into clean, unique addresses.
     *
     * @return list<string>
     */
    private function splitAddresses(string $value): array
    {
        $parts = preg_split('/[;,]/', $value) ?: [];
        $seen = [];
        $addresses = [];
        foreach ($parts as $part) {
            $candidate = trim($part);
            if ($candidate === '') {
                continue;
            }
            $key = strtolower($candidate);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $addresses[] = $candidate;
        }

        return $addresses;
    }

    /**
     * Map an action job definition to the persisted scheduled-job type code.
     *
     * @param array<string, mixed> $job
     *   The raw action job definition.
     * @param array<string, mixed> $notificationConfig
     *   The normalized notification section of the job definition.
     *
     * @return string
     *   The lookup code for the scheduled job type.
     */
    private function resolveScheduledJobType(array $job, array $notificationConfig): string
    {
        $actionJobType = $job[ActionConfig::JOB_TYPE] ?? '';

        if (in_array($actionJobType, [ActionConfig::JOB_TYPE_ADD_GROUP, ActionConfig::JOB_TYPE_REMOVE_GROUP], true)) {
            return LookupService::JOB_TYPES_TASK;
        }

        if (($notificationConfig[ActionConfig::NOTIFICATION_TYPES] ?? null) === LookupService::NOTIFICATION_TYPES_EMAIL) {
            return LookupService::JOB_TYPES_EMAIL;
        }

        return LookupService::JOB_TYPES_NOTIFICATION;
    }

    /**
     * Build the persisted email configuration for a scheduled email job.
     *
     * @param array<string, mixed> $notificationConfig
     *   The action notification section for the email job.
     *
     * @return array<string, mixed>
     *   The shared email configuration (without `recipient_emails`, which is set
     *   per address by {@see scheduleEmailJobs()}).
     */
    private function buildEmailConfig(ActionSnapshot $snapshot, array $notificationConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        // Sender identity defaults to the CMS mail config (sh-mail-config page)
        // so admins control From/Reply-To centrally; the action may still
        // override per notification. Hardcoded fallbacks are a last resort only.
        $global = $this->mailTemplateService->resolveGlobalConfig();
        $fromEmail = $this->firstNonEmpty(
            $this->asString($notificationConfig[ActionConfig::FROM_EMAIL] ?? ''),
            $this->asString($global['from_email'] ?? ''),
            MailTemplateDefaults::FROM_EMAIL
        );
        $fromName = $this->firstNonEmpty(
            $this->asString($notificationConfig[ActionConfig::FROM_NAME] ?? ''),
            $this->asString($global['from_name'] ?? ''),
            MailTemplateDefaults::FROM_NAME
        );
        $replyTo = $this->firstNonEmpty(
            $this->asString($notificationConfig[ActionConfig::REPLY_TO] ?? ''),
            $this->asString($global['reply_to'] ?? ''),
            $fromEmail
        );

        $texts = $this->renderNotificationTexts($snapshot, $notificationConfig, $recipient, $triggerContext);

        return [
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'reply_to' => $replyTo,
            'subject' => $texts['subject'],
            'body' => $texts['body'],
            'attachments' => $this->normalizeAttachments($notificationConfig[ActionConfig::ATTACHMENTS] ?? []),
            'is_html' => true,
            // Normal action mail respects recipient communication preferences (issue #29).
            'delivery_policy' => LookupService::SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES,
        ];
    }

    /**
     * The subject and body of a job (or reminder) definition of one version of an action, rendered for a recipient: the
     * text keys are looked up in the version's translations and the `{{...}}` placeholders are filled from the trigger
     * context. The planner stores this on the job; "apply text" (C5) stores it again on a queued job.
     *
     * @param array<string, mixed> $element the job or reminder definition (it holds the `notification` section)
     * @return array{subject: string, body: string}
     */
    public function renderTextsOf(ActionSnapshot $snapshot, array $element, User $recipient, ActionTriggerContext $triggerContext): array
    {
        return $this->renderNotificationTexts($snapshot, $this->toConfigArray($element[ActionConfig::NOTIFICATION] ?? null), $recipient, $triggerContext);
    }

    /**
     * @param array<string, mixed> $notificationConfig the `notification` section of a job or reminder
     * @return array{subject: string, body: string}
     */
    private function renderNotificationTexts(ActionSnapshot $snapshot, array $notificationConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        $context = $this->buildTemplateContext($recipient, $triggerContext);

        return [
            'subject' => $this->templateContextBuilder->render(
                $this->resolveActionText($snapshot, $this->asString($notificationConfig[ActionConfig::SUBJECT] ?? ''), $recipient),
                $context
            ),
            'body' => $this->templateContextBuilder->render(
                $this->resolveActionText($snapshot, $this->asString($notificationConfig[ActionConfig::BODY] ?? ''), $recipient),
                $context
            ),
        ];
    }

    /**
     * Return the first non-empty trimmed value, or an empty string.
     */
    private function firstNonEmpty(string ...$values): string
    {
        foreach ($values as $value) {
            $trimmed = trim($value);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return '';
    }

    /**
     * Build the persisted notification configuration for a scheduled notification job.
     *
     * @param array<string, mixed> $notificationConfig
     *   The action notification section for the job.
     *
     * @return array<string, mixed>
     *   The normalized notification configuration stored on the scheduled job.
     */
    private function buildNotificationConfig(ActionSnapshot $snapshot, array $notificationConfig, User $recipient, ActionTriggerContext $triggerContext): array
    {
        $texts = $this->renderNotificationTexts($snapshot, $notificationConfig, $recipient, $triggerContext);

        return [
            'subject' => $texts['subject'],
            'body' => $texts['body'],
            'url' => $this->asString($notificationConfig[ActionConfig::REDIRECT_URL] ?? ''),
            'notification_type' => $this->asString($notificationConfig[ActionConfig::NOTIFICATION_TYPES] ?? LookupService::NOTIFICATION_TYPES_PUSH_NOTIFICATION),
        ];
    }

    /**
     * Normalize attachment inputs into persisted attachment descriptors.
     *
     * @param mixed $attachments
     *   The raw attachment payload from the action config.
     *
     * @return array<int, array<string, string>>
     *   A list of attachment metadata arrays keyed by filename and path.
     */
    private function normalizeAttachments(mixed $attachments): array
    {
        if (!is_array($attachments)) {
            return [];
        }

        $normalized = [];
        foreach ($attachments as $attachment) {
            if (!is_string($attachment) || trim($attachment) === '') {
                continue;
            }

            $normalized[] = [
                'filename' => basename($attachment),
                'path' => $attachment,
            ];
        }

        return $normalized;
    }

    /**
     * Fetch the first active validation code for the given recipient.
     *
     * @param User $recipient
     *   The user whose validation codes should be inspected.
     *
     * @return string
     *   The first unconsumed validation code, or an empty string if none exist.
     */
    private function getActiveValidationCode(User $recipient): string
    {
        foreach ($recipient->getValidationCodes() as $validationCode) {
            if ($validationCode->getConsumed() === null) {
                return (string) $validationCode->getCode();
            }
        }

        return '';
    }

    /**
     * Resolve the reminder target data table referenced by an action job.
     *
     * @param mixed $value
     *   The reminder-form identifier from the action config.
     *
     * @return DataTable|null
     *   The matching data table entity, or `null` when no match is found.
     */
    private function resolveReminderDataTable(mixed $value): ?DataTable
    {
        if (is_numeric($value)) {
            return $this->dataTableRepository->find((int) $value);
        }

        if (is_string($value) && trim($value) !== '') {
            return $this->dataTableRepository->findOneBy(['name' => $value, 'deletedAt' => null])
                ?? $this->dataTableRepository->findOneBy(['displayName' => $value, 'deletedAt' => null]);
        }

        return null;
    }

    /**
     * @param array<string, mixed>|string|null $condition
     *   The raw `on_job_execute.condition` payload from action config.
     *
     * @return array<string, mixed>|string|null
     *   A normalized condition value suitable for persistence and later execution checks.
     */
    private function normalizeExecutionCondition(array|string|null $condition): array|string|null
    {
        if ($condition === null) {
            return null;
        }

        if (is_string($condition)) {
            $condition = trim($condition);
            return $condition === '' ? null : $condition;
        }

        if ($condition === []) {
            return null;
        }

        $jsonLogic = $condition[ActionConfig::JSON_LOGIC] ?? null;
        if (is_array($jsonLogic)) {
            return $this->toConfigArray($jsonLogic);
        }
        if (is_string($jsonLogic)) {
            return $jsonLogic;
        }

        return $condition;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\ScheduledJob;
use App\Entity\ScheduledJobRecipient;
use App\Service\CMS\CmsPreferenceService;

/**
 * Shapes a scheduled job for the admin screens: the row of the list and the payload of the detail, with the dates in the
 * CMS timezone, the summary of the recipients, and the config with the translation keys of the action resolved in the CMS
 * default language, so both views show readable content.
 *
 * A job whose participant was erased shows that it existed, not what it said (C20).
 */
class AdminScheduledJobFormatter
{
    /** What a job whose participant was erased shows instead of its content (C20). */
    public const REDACTED_TEXT = "Content removed: the participant's data was erased";

    public function __construct(
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly AdminActionTranslationService $adminActionTranslationService,
        private readonly AdminScheduledJobTransactionService $transactions,
    ) {
    }

    /**
     * Format a scheduled job for the admin list view.
     *
     * @param ScheduledJob $job
     *   The scheduled job entity to format.
     *
     * @return array<string, mixed>
     *   The lightweight scheduled-job payload returned to the list endpoint.
     */
    public function formatScheduledJobForList(ScheduledJob $job, bool $includeTransactions = false): array
    {
        // Convert timezone for datetime fields
        $cmsTimezone = new \DateTimeZone($this->cmsPreferenceService->getDefaultTimezoneCode());
        $displayConfig = $this->resolveConfigForDisplay($job);

        $dateCreate = \DateTime::createFromInterface($job->getDateCreate())->setTimezone($cmsTimezone);
        $dateToBeExecuted = \DateTime::createFromInterface($job->getDateToBeExecuted())->setTimezone($cmsTimezone);

        $dateExecuted = $job->getDateExecuted();
        if ($dateExecuted) {
            $dateExecuted = \DateTime::createFromInterface($dateExecuted)->setTimezone($cmsTimezone);
        }

        $jobTransactions = $includeTransactions ? $this->transactions->getJobTransactions((int) $job->getId()) : [];
        $recipientInfo = $this->extractPrimaryRecipientInfo($job);

        return [
            'id' => $job->getId(),
            'id_users' => $job->getUser()?->getId(),
            'user_email' => $job->getUser()?->getEmail(),
            'action_name' => $job->getAction()?->getName(),
            'data_table_name' => $job->getDataTable()?->getDisplayName(),
            'data_row' => $job->getDataRow()?->getId(),
            'record_ref' => $job->getRecordRef(),
            'action_ref' => $job->getActionRef(),
            'position' => $job->getPosition(),
            'arm' => $job->getArm(),
            'arm_hidden' => false,
            'attempt' => $job->getAttempt(),
            'reason' => $job->getReason(),
            'trigger_log_id' => $job->getTriggerLog()?->getId(),
            'subject_user_id' => $job->getSubjectUser()?->getId(),
            'redacted_at' => $job->getRedactedAt()?->format(\DateTimeInterface::ATOM),
            'job_types' => $job->getJobType()->getLookupValue(),
            'status' => $job->getStatus()->getLookupValue(),
            'status_code' => $job->getStatus()->getLookupCode(),
            'recipient_email' => $recipientInfo['recipient_email'],
            'recipient_user_id' => $recipientInfo['recipient_user_id'],
            'recipient_is_external' => $recipientInfo['recipient_is_external'],
            'delivery_policy' => $recipientInfo['delivery_policy'],
            'description' => $job->getDescription(),
            'user_timezone' => $job->getUser()?->getTimezone()?->getLookupCode() ?? 'Europe/Zurich',
            'date_scheduled' => $dateToBeExecuted->format('Y-m-d H:i:s'),
            'date_created' => $dateCreate->format('Y-m-d H:i:s'),
            'date_to_be_executed' => $dateToBeExecuted->format('Y-m-d H:i:s'),
            'date_executed' => $dateExecuted?->format('Y-m-d H:i:s'),
            'email_subject' => $this->extractEmailSubjectForList($displayConfig),
            'schedule' => $this->extractScheduleMetadata($displayConfig),
            'config' => $displayConfig,
            'transactions' => $jobTransactions
        ];
    }

    /**
     * Surface the timezone-aware schedule intent for a job so the admin UI can
     * show, per job, the timezone it was calculated in and the intended local
     * ("wall-clock") execution time alongside the UTC-derived
     * `date_to_be_executed`. Every job carries its `config.schedule` (an action
     * job the intent it was planned with, any other job the one
     * `JobSchedulerService` stamps at creation), and this reads it as stored.
     *
     * @param array<string, mixed>|null $config
     *   The display-ready job config (already decoded), or null when absent.
     *
     * @return array{timezone: string, timezone_source: ?string, local_datetime: ?string, is_wall_clock: bool}
     */
    private function extractScheduleMetadata(?array $config): array
    {
        $schedule = is_array($config) && is_array($config['schedule'] ?? null) ? $config['schedule'] : [];

        $timezone = $schedule['timezone'] ?? null;
        $localDatetime = $schedule['local_datetime'] ?? null;
        $timezoneSource = $schedule['timezone_source'] ?? null;

        return [
            'timezone' => is_string($timezone) ? $timezone : '',
            'timezone_source' => is_string($timezoneSource) ? $timezoneSource : null,
            'local_datetime' => is_string($localDatetime) && $localDatetime !== '' ? $localDatetime : null,
            'is_wall_clock' => ($schedule['wall_clock'] ?? false) === true,
        ];
    }

    /**
     * Format a scheduled job for the admin detail view.
     *
     * @param ScheduledJob $job
     *   The scheduled job entity to format.
     *
     * @return array<string, mixed>
     *   The full scheduled-job detail payload.
     */
    public function formatScheduledJobForDetail(ScheduledJob $job): array
    {
        // Convert timezone for datetime fields
        $cmsTimezone = new \DateTimeZone($this->cmsPreferenceService->getDefaultTimezoneCode());
        $displayConfig = $this->resolveConfigForDisplay($job);

        $dateCreate = \DateTime::createFromInterface($job->getDateCreate())->setTimezone($cmsTimezone);
        $dateToBeExecuted = \DateTime::createFromInterface($job->getDateToBeExecuted())->setTimezone($cmsTimezone);

        $dateExecuted = $job->getDateExecuted();
        if ($dateExecuted) {
            $dateExecuted = \DateTime::createFromInterface($dateExecuted)->setTimezone($cmsTimezone);
        }

        return [
            'id' => $job->getId(),
            'user' => [
                'id' => $job->getUser()?->getId(),
                'email' => $job->getUser()?->getEmail(),
            ],
            'action' => [
                'id' => $job->getAction()?->getId(),
                'name' => $job->getAction()?->getName(),
            ],
            'source' => [
                'data_table_id' => $job->getDataTable()?->getId(),
                'data_table_name' => $job->getDataTable()?->getName(),
                'data_row_id' => $job->getDataRow()?->getId(),
            ],
            'record_ref' => $job->getRecordRef(),
            'action_ref' => $job->getActionRef(),
            'position' => $job->getPosition(),
            'arm' => $job->getArm(),
            'arm_hidden' => false,
            'attempt' => $job->getAttempt(),
            'reason' => $job->getReason(),
            'trigger_log_id' => $job->getTriggerLog()?->getId(),
            'subject_user_id' => $job->getSubjectUser()?->getId(),
            'redacted_at' => $job->getRedactedAt()?->format(\DateTimeInterface::ATOM),
            'parent_job_id' => $job->getReminderMetadata()?->getParentJob()?->getId(),
            'reminder_data_table_id' => $job->getReminderMetadata()?->getReminderDataTable()?->getId(),
            'reminder_session_start_date' => $job->getReminderMetadata()?->getSessionStartDate()?->format('Y-m-d H:i:s'),
            'reminder_session_end_date' => $job->getReminderMetadata()?->getSessionEndDate()?->format('Y-m-d H:i:s'),
            'status' => [
                'id' => $job->getStatus()->getId(),
                'value' => $job->getStatus()->getLookupValue(),
                'code' => $job->getStatus()->getLookupCode()
            ],
            'job_type' => [
                'id' => $job->getJobType()->getId(),
                'value' => $job->getJobType()->getLookupValue(),
                'code' => $job->getJobType()->getLookupCode()
            ],
            'description' => $job->getDescription(),
            'date_create' => $dateCreate->format('Y-m-d H:i:s'),
            'date_to_be_executed' => $dateToBeExecuted->format('Y-m-d H:i:s'),
            'date_executed' => $dateExecuted?->format('Y-m-d H:i:s'),
            'user_timezone' => $job->getUser()?->getTimezone()?->getLookupCode() ?? $this->cmsPreferenceService->getDefaultTimezoneCode(),
            'schedule' => $this->extractScheduleMetadata($displayConfig),
            'recipients' => $this->formatRecipientsForDetail($job),
            'config' => $displayConfig
        ];
    }

    /**
     * Build the recipient-info summary for the primary email recipient of a job.
     *
     * The first email recipient snapshot (every email job has one). A job of
     * another type (a task, a notification) has none: its recipient is the
     * person it belongs to.
     *
     * @return array{recipient_email: ?string, recipient_user_id: ?int, recipient_is_external: bool, delivery_policy: ?string}
     */
    private function extractPrimaryRecipientInfo(ScheduledJob $job): array
    {
        foreach ($job->getRecipients() as $recipient) {
            if ($recipient->getChannel() !== ScheduledJobRecipient::CHANNEL_EMAIL) {
                continue;
            }

            $linkedUser = $recipient->getUser();

            return [
                'recipient_email' => $recipient->getRecipientEmail() ?? $linkedUser?->getEmail(),
                'recipient_user_id' => $linkedUser?->getId(),
                'recipient_is_external' => $linkedUser === null,
                'delivery_policy' => $recipient->getDeliveryPolicy(),
            ];
        }

        $user = $job->getUser();

        return [
            'recipient_email' => $user?->getEmail(),
            'recipient_user_id' => $user?->getId(),
            'recipient_is_external' => false,
            'delivery_policy' => null,
        ];
    }

    /**
     * Build the full recipients array for the job detail payload.
     *
     * @return list<array{id: ?int, channel: string, recipient_type: string, recipient_email: ?string, id_users: ?int, delivery_policy: string, resolved_from: ?string}>
     */
    private function formatRecipientsForDetail(ScheduledJob $job): array
    {
        $recipients = [];
        foreach ($job->getRecipients() as $recipient) {
            $recipients[] = [
                'id' => $recipient->getId(),
                'channel' => $recipient->getChannel(),
                'recipient_type' => $recipient->getRecipientType(),
                'recipient_email' => $recipient->getRecipientEmail(),
                'id_users' => $recipient->getUser()?->getId(),
                'delivery_policy' => $recipient->getDeliveryPolicy(),
                'resolved_from' => $recipient->getResolvedFrom(),
            ];
        }

        return $recipients;
    }

    /**
     * Build a display-only scheduled-job config with translated content.
     *
     * The persisted config stored on the job remains unchanged; this method returns
     * a translated copy for admin list/detail rendering.
     *
     * @param ScheduledJob $job
     *   The scheduled job whose config should be resolved for display.
     *
     * @return array<string, mixed>|null
     *   The translated display config, or the original non-array payload.
     */
    private function resolveConfigForDisplay(ScheduledJob $job): ?array
    {
        $config = $job->getConfig();
        if ($job->getRedactedAt() !== null) {
            // The participant's data was erased (C20): the job shows that it existed, not what it said.
            $redacted = ['redacted' => true, 'message' => self::REDACTED_TEXT];
            if (is_array($config) && is_array($config['schedule'] ?? null)) {
                $redacted['schedule'] = $config['schedule'];
            }

            return $redacted;
        }
        if (!is_array($config)) {
            return $config;
        }

        $actionId = $job->getAction()?->getId();
        if (!$actionId) {
            return $config;
        }

        if (isset($config['email']) && is_array($config['email'])) {
            $config['email'] = $this->resolveTranslatedConfigFields(
                $actionId,
                $config['email'],
                ['subject', 'body', 'from_name', 'from_email']
            );
        }

        if (isset($config['notification']) && is_array($config['notification'])) {
            $config['notification'] = $this->resolveTranslatedConfigFields(
                $actionId,
                $config['notification'],
                ['subject', 'body']
            );
        }

        return $config;
    }

    /**
     * Resolve configured translation keys for the specified config fields.
     *
     * @param array<array-key, mixed> $config
     *   The config subsection containing translatable fields.
     * @param string[] $fields
     *   The field names that should be translated when present.
     *
     * @return array<array-key, mixed>
     *   The config subsection with translated field values.
     */
    private function resolveTranslatedConfigFields(int $actionId, array $config, array $fields): array
    {
        foreach ($fields as $field) {
            if (!isset($config[$field]) || !is_string($config[$field]) || trim($config[$field]) === '') {
                continue;
            }

            $config[$field] = $this->adminActionTranslationService->resolveTranslationForDefaultLanguage(
                $actionId,
                $config[$field]
            );
        }

        return $config;
    }

    /**
     * Extract the translated subject used by the scheduled-jobs list view.
     *
     * @param array<string, mixed>|null $config
     *   The display-ready scheduled-job config.
     *
     * @return string|null
     *   The translated email or notification subject, or `null` when unavailable.
     */
    private function extractEmailSubjectForList(?array $config): ?string
    {
        if (!is_array($config)) {
            return null;
        }
        if (($config['redacted'] ?? false) === true) {
            return self::REDACTED_TEXT;
        }

        $email = $config['email'] ?? null;
        $emailSubject = is_array($email) ? ($email['subject'] ?? null) : null;
        if (is_string($emailSubject) && trim($emailSubject) !== '') {
            return $emailSubject;
        }

        $notification = $config['notification'] ?? null;
        $notificationSubject = is_array($notification) ? ($notification['subject'] ?? null) : null;
        if (is_string($notificationSubject) && trim($notificationSubject) !== '') {
            return $notificationSubject;
        }

        return null;
    }
}

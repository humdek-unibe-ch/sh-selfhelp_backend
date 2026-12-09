<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Service\CMS\CmsPreferenceService;

/**
 * Sends a scheduled push-notification job to the device of its user through Firebase HTTP v1, unless the user disabled
 * notifications (issue #29). The dispatcher calls it for every job of type `notification`; the HTTP calls are
 * {@see FirebaseMessagingClient}'s work.
 */
class NotificationJobExecutor extends BaseService
{
    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly CmsPreferenceService $cmsPreferences,
        private readonly FirebaseMessagingClient $firebase,
    ) {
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
    public function execute(ScheduledJob $job, string $transactionBy): ScheduledJobExecutionResult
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

        $serviceAccount = $this->firebase->decodeFirebaseServiceAccount($firebaseConfig);
        if ($serviceAccount === null) {
            return ScheduledJobExecutionResult::failed('Invalid Firebase service account');
        }

        $accessToken = $this->firebase->createFirebaseAccessToken($serviceAccount);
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

        $response = $this->firebase->postJson(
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
}

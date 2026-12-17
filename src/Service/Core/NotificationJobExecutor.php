<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\ScheduledJob;
use App\Entity\ScheduledJobRecipient;
use App\Entity\User;
use App\Service\Push\DeviceService;
use App\Service\Push\FirebaseAppService;

/**
 * Sends a scheduled push-notification job to every device of its recipients, with the Firebase key of each
 * device's app (D315). One person per job; the job succeeds when at least one device answers `ok`.
 */
class NotificationJobExecutor extends BaseService
{
    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly FirebaseMessagingClient $firebase,
        private readonly DeviceService $devices,
        private readonly FirebaseAppService $firebaseApps,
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
        $users = $this->notificationUsers($job);

        if ($users === []) {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_FAIL,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                'Notification failed because the job has no recipient user'
            );

            return ScheduledJobExecutionResult::failed('no_device', 'no_device');
        }

        $deliverable = [];
        foreach ($users as $user) {
            if (!$user->receivesNotifications()) {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_SKIPPED,
                    $transactionBy,
                    'scheduled_jobs',
                    $job->getId(),
                    false,
                    sprintf('Notification skipped: user %d disabled notifications', (int) $user->getId())
                );
                continue;
            }
            $deliverable[] = $user;
        }

        if ($deliverable === []) {
            return ScheduledJobExecutionResult::skipped(
                LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_NOTIFICATIONS,
                'Recipient disabled notifications'
            );
        }

        $title = $this->asString($notificationConfig['subject'] ?? '');
        $body = $this->asString($notificationConfig['body'] ?? '');
        $url = $this->asString($notificationConfig['url'] ?? '');
        $data = [
            'url' => $url,
            'job' => $job->getPublicId(),
        ];

        $sent = 0;
        $noKey = 0;
        $unregistered = 0;
        $error = 0;
        $deviceCount = 0;

        foreach ($deliverable as $user) {
            foreach ($this->devices->devicesOf((int) $user->getId()) as $device) {
                ++$deviceCount;
                $credentials = $this->firebaseApps->credentialsFor($device->getAppId());
                if ($credentials === null) {
                    ++$noKey;
                    continue;
                }
                $result = $this->firebase->send($credentials, $device->getToken(), $title, $body, $data);
                if ($result === 'ok') {
                    ++$sent;
                    continue;
                }
                if ($result === 'unregistered') {
                    ++$unregistered;
                    $this->devices->removeById($device);
                    continue;
                }
                ++$error;
            }
        }

        $counts = sprintf('sent %d, no_key %d, unregistered %d, error %d', $sent, $noKey, $unregistered, $error);

        if ($sent > 0) {
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_OK,
                $transactionBy,
                'scheduled_jobs',
                $job->getId(),
                false,
                'Push notification sent: ' . $counts
            );

            return ScheduledJobExecutionResult::done('Notification sent: ' . $counts);
        }

        $reason = $deviceCount === 0 ? 'no_device' : ($noKey > 0 && $unregistered === 0 && $error === 0 ? 'no_key' : ($noKey === $deviceCount ? 'no_key' : 'error'));
        if ($deviceCount > 0 && $noKey === 0 && $unregistered + $error === $deviceCount) {
            $reason = $unregistered === $deviceCount ? 'unregistered' : 'error';
        }

        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_SEND_NOTIFICATION_FAIL,
            $transactionBy,
            'scheduled_jobs',
            $job->getId(),
            false,
            'Push notification failed (' . $reason . '): ' . $counts
        );

        return ScheduledJobExecutionResult::failed($reason, $reason);
    }

    /**
     * Recipients of channel `notification`, else the job's user.
     *
     * @return list<User>
     */
    private function notificationUsers(ScheduledJob $job): array
    {
        $users = [];
        $seen = [];
        foreach ($job->getRecipients() as $recipient) {
            if ($recipient->getChannel() !== ScheduledJobRecipient::CHANNEL_NOTIFICATION) {
                continue;
            }
            $user = $recipient->getUser();
            if (!$user instanceof User || $user->getId() === null) {
                continue;
            }
            $id = (int) $user->getId();
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $users[] = $user;
        }
        if ($users !== []) {
            return $users;
        }
        $fallback = $job->getUser();

        return $fallback instanceof User ? [$fallback] : [];
    }
}

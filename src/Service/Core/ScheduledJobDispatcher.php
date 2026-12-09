<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\ScheduledJob;
use App\Plugin\ScheduledJob\PluginScheduledJobDeliveryAwareInterface;
use App\Plugin\ScheduledJob\PluginScheduledJobDeliveryGate;
use App\Plugin\ScheduledJob\PluginScheduledJobRegistry;
use App\Service\Action\ActionJobExecutor;
use App\Service\Revision\RevisionOrigin;
use App\Service\Revision\RevisionTraceResolver;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Runs a claimed job by its type: the planning job and the scans of the action runtime, a plugin handler (held to the
 * recipient's communication preferences when it delivers), an email, a push notification or a task.
 *
 * It also knows which types send something outside the database (C18), the question the claim of a job and the check for
 * jobs that never finished are decided by.
 */
class ScheduledJobDispatcher
{
    /**
     * @param \Closure(): ActionJobExecutor $actionJobs gives the executor of the action runtime's own job types when it is first needed
     */
    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly TaskJobExecutorService $taskJobExecutorService,
        private readonly PluginScheduledJobRegistry $pluginScheduledJobs,
        private readonly PluginScheduledJobDeliveryGate $pluginDeliveryGate,
        private readonly RevisionOrigin $revisionOrigin,
        private readonly EmailJobExecutor $emailJobs,
        private readonly NotificationJobExecutor $notificationJobs,
        // The three job types of the action runtime (the planning job, the inactivity scan, time triggers): a closure,
        // because they create their jobs through the scheduler.
        #[AutowireServiceClosure(ActionJobExecutor::class)]
        private readonly \Closure $actionJobs,
    ) {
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
    public function executeByType(ScheduledJob $job, string $transactionBy): ScheduledJobExecutionResult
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
            LookupService::JOB_TYPES_EMAIL => $this->emailJobs->execute($job, $transactionBy),
            LookupService::JOB_TYPES_NOTIFICATION => $this->notificationJobs->execute($job, $transactionBy),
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
}

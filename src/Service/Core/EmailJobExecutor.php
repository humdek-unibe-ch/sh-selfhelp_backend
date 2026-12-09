<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Entity\ScheduledJob;
use App\Entity\ScheduledJobRecipient;
use App\Entity\User;
use App\Repository\AssetRepository;
use App\Service\Auth\MailHtmlRenderer;
use App\Service\Auth\MailTemplateDefaults;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Admin\AssetVersionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Sends a scheduled email job from its stored config: the recipient snapshot, the recipient's email preference (issue
 * #29), the branded HTML shell (issue #56) and the attachments, which are assets only (F285). The dispatcher calls it for
 * every job of type `email`.
 */
class EmailJobExecutor extends BaseService
{
    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly LoggerInterface $logger,
        private readonly MailerInterface $mailer,
        private readonly MailHtmlRenderer $mailHtmlRenderer,
        private readonly AssetRepository $assetRepository,
        private readonly AssetStorageService $assetStorage,
        private readonly AssetVersionService $assetVersions,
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
    public function execute(ScheduledJob $job, string $transactionBy): ScheduledJobExecutionResult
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
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Factories;

use App\Entity\Lookup;
use App\Entity\ScheduledJob;
use App\Entity\ScheduledJobRecipient;
use App\Entity\User;
use App\Service\Core\LookupService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds `qa_`-described scheduled jobs directly (bypassing the action runtime)
 * for tests that need a job in a specific state — e.g. a queued job that is due
 * now so a test can exercise `app:scheduled-jobs:execute-due`, or a job in a
 * failed state for retry/failure coverage (Slice 2).
 *
 * All jobs are described with a `qa_` prefix and persisted through the real
 * EntityManager; the DAMA transaction rolls them back at tearDown.
 */
final class ScheduledJobFactory
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Create a queued email job due `now` (so it is picked up by both the
     * immediate executor and `app:scheduled-jobs:execute-due`).
     */
    public function createDueQueuedEmailJob(
        User $user,
        string $description = 'qa_scheduled_job',
        ?\DateTimeInterface $dueAt = null,
    ): ScheduledJob {
        return $this->create(
            LookupService::JOB_TYPES_EMAIL,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $user,
            $dueAt ?? new \DateTime('now', new \DateTimeZone('UTC')),
            $description,
            ['email' => [
                'recipient_emails' => (string) $user->getEmail(),
                'subject' => 'QA scheduled email',
                'body' => 'QA scheduled email body',
                'from_email' => 'qa-noreply@tpfwb.test',
                'from_name' => 'QA',
                'is_html' => false,
            ]],
        );
    }

    /**
     * Create a queued email job due `now` that is GUARANTEED to fail on
     * execution: its recipient snapshot has no address, so
     * {@see \App\Service\Core\EmailJobExecutor::execute()} resolves no
     * recipients and returns false (status -> failed, send_mail_fail logged).
     *
     * This is a deterministic failure (no time/network dependency) used to cover
     * the real failure path. NOTE: the current backend has no Mercure failure
     * event and no auto-retry — tests assert that real behaviour, not aspirational
     * features.
     */
    public function createFailingEmailJob(
        User $user,
        string $description = 'qa_failing_email_job',
        ?\DateTimeInterface $dueAt = null,
    ): ScheduledJob {
        return $this->create(
            LookupService::JOB_TYPES_EMAIL,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $user,
            $dueAt ?? new \DateTime('now', new \DateTimeZone('UTC')),
            $description,
            ['email' => [
                // An empty address: the snapshot `create()` writes for it has no
                // address either, which forces a deterministic failure.
                'recipient_emails' => '',
                'subject' => 'QA failing email',
                'body' => 'QA failing email body',
                'from_email' => 'qa-noreply@tpfwb.test',
                'from_name' => 'QA',
                'is_html' => false,
            ]],
        );
    }

    /**
     * Create a job the way a producer does: every job has its `config.schedule` (taken from `$config` when it brings
     * one, else the plain instant of `$dueAt`), and an email job its recipient snapshot (one row, with the address
     * of `config.email.recipient_emails`; empty when that is empty).
     *
     * @param array<string, mixed> $config
     */
    public function create(
        string $jobTypeCode,
        string $statusCode,
        ?User $user,
        \DateTimeInterface $dueAt,
        string $description,
        array $config = [],
    ): ScheduledJob {
        if (!is_array($config['schedule'] ?? null)) {
            $config['schedule'] = [
                'wall_clock' => false,
                'kind' => 'relative',
                'local_datetime' => \DateTimeImmutable::createFromInterface($dueAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),
                'timezone' => 'UTC',
                'timezone_source' => 'cms_default',
                'rule' => [],
            ];
        }

        $job = new ScheduledJob(new \DateTimeImmutable('now'), \App\Service\Core\PublicId::generate());
        $job->setUser($user);
        $job->setJobType($this->lookup(LookupService::JOB_TYPES, $jobTypeCode));
        $job->setStatus($this->lookup(LookupService::SCHEDULED_JOBS_STATUS, $statusCode));
        $job->setDescription($description);
        $job->setDateToBeExecuted($dueAt);
        $job->setConfig($config);

        $this->em->persist($job);
        if ($jobTypeCode === LookupService::JOB_TYPES_EMAIL) {
            $this->addRecipientSnapshot($job, $user, $config);
        }
        if ($jobTypeCode === LookupService::JOB_TYPES_NOTIFICATION && $user instanceof User) {
            $this->addNotificationRecipient($job, $user);
        }
        $this->em->flush();

        return $job;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function addRecipientSnapshot(ScheduledJob $job, ?User $user, array $config): void
    {
        $emailConfig = is_array($config['email'] ?? null) ? $config['email'] : [];
        $email = $emailConfig['recipient_emails'] ?? null;
        $address = is_string($email) ? trim($email) : '';
        $linked = $address !== '' && $user instanceof User && strcasecmp($address, (string) $user->getEmail()) === 0 ? $user : null;
        $policy = $emailConfig['delivery_policy'] ?? null;

        $snapshot = new ScheduledJobRecipient(new \DateTimeImmutable('now'));
        $snapshot->setScheduledJob($job);
        $snapshot->setUser($linked);
        $snapshot->setChannel(ScheduledJobRecipient::CHANNEL_EMAIL);
        $snapshot->setRecipientType(ScheduledJobRecipient::RECIPIENT_TYPE_TO);
        $snapshot->setRecipientEmail($address === '' ? null : $address);
        $snapshot->setDeliveryPolicy(is_string($policy) && $policy !== '' ? $policy : LookupService::SCHEDULED_JOB_DELIVERY_POLICY_RESPECT_USER_PREFERENCES);
        $snapshot->setResolvedFrom($linked !== null ? ScheduledJobRecipient::RESOLVED_FROM_USER : ScheduledJobRecipient::RESOLVED_FROM_EXTERNAL_EMAIL);

        $job->addRecipient($snapshot);
        $this->em->persist($snapshot);
    }

    private function addNotificationRecipient(ScheduledJob $job, User $user): void
    {
        $snapshot = new ScheduledJobRecipient(new \DateTimeImmutable('now'));
        $snapshot->setScheduledJob($job);
        $snapshot->setUser($user);
        $snapshot->setChannel(ScheduledJobRecipient::CHANNEL_NOTIFICATION);
        $snapshot->setRecipientType(ScheduledJobRecipient::RECIPIENT_TYPE_TO);
        $snapshot->setResolvedFrom(ScheduledJobRecipient::RESOLVED_FROM_USER);

        $job->addRecipient($snapshot);
        $this->em->persist($snapshot);
    }

    private function lookup(string $typeCode, string $lookupCode): Lookup
    {
        $lookup = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => $typeCode,
            'lookupCode' => $lookupCode,
        ]);

        if (!$lookup instanceof Lookup) {
            throw new \RuntimeException(sprintf(
                'Missing lookup %s/%s. Run: composer test:reset-db',
                $typeCode,
                $lookupCode
            ));
        }

        return $lookup;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Push;

use App\Entity\ScheduledJob;
use App\Entity\ScheduledJobRecipient;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Records that a recipient opened a push, and names the job a later write may store (F421).
 *
 * `prompt_ref` is `job:<id>` of the scheduled job when the caller is a notification recipient of that job.
 */
final class PushOpenService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * The first open of this job by this recipient. Unknown job, another person's job, or a second open: false, nothing written.
     */
    public function markOpened(int $userId, string $jobPublicId): bool
    {
        $recipient = $this->notificationRecipient($userId, $jobPublicId);
        if ($recipient === null) {
            return false;
        }

        $at = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        if (!$recipient->markOpened($at)) {
            return false;
        }

        $this->entityManager->flush();

        return true;
    }

    /**
     * `job:<id>` when the caller is a notification recipient of the job, else null.
     */
    public function promptRefFor(int $userId, string $jobPublicId): ?string
    {
        $job = $this->jobByPublicId($jobPublicId);
        if ($job === null || $job->getId() === null) {
            return null;
        }
        if ($this->notificationRecipientOf($userId, $job) === null) {
            return null;
        }

        return 'job:' . $job->getId();
    }

    private function notificationRecipient(int $userId, string $jobPublicId): ?ScheduledJobRecipient
    {
        $job = $this->jobByPublicId($jobPublicId);
        if ($job === null) {
            return null;
        }

        return $this->notificationRecipientOf($userId, $job);
    }

    private function jobByPublicId(string $jobPublicId): ?ScheduledJob
    {
        $job = $this->entityManager->getRepository(ScheduledJob::class)->findOneBy(['publicId' => $jobPublicId]);

        return $job instanceof ScheduledJob ? $job : null;
    }

    private function notificationRecipientOf(int $userId, ScheduledJob $job): ?ScheduledJobRecipient
    {
        $user = $this->entityManager->find(User::class, $userId);
        if (!$user instanceof User) {
            return null;
        }

        $recipient = $this->entityManager->getRepository(ScheduledJobRecipient::class)->findOneBy([
            'scheduledJob' => $job,
            'user' => $user,
            'channel' => ScheduledJobRecipient::CHANNEL_NOTIFICATION,
        ]);

        return $recipient instanceof ScheduledJobRecipient ? $recipient : null;
    }
}

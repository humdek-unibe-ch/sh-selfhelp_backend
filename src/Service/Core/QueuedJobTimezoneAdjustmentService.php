<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use App\Repository\ScheduledJobRepository;
use App\Service\Cache\Core\CacheService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Recalculates a user's queued, future scheduled jobs when they change their
 * timezone so each job's intended local ("wall-clock") delivery time is
 * preserved in the new timezone.
 *
 * Every `queued` job with a future execution time that was planned for a local
 * wall-clock time (`config.schedule.wall_clock`, F104) is re-anchored: the absolute
 * execution instant is expressed in the job's previous timezone to recover the
 * intended local time, then re-interpreted in the new timezone. A relative job
 * ("after N hours") keeps its instant. Moving the timezone forward can make jobs
 * come due; those are picked up and sent in execution-time order by the runner on
 * its next tick. Already-due and terminal jobs are left untouched. "Due" is read on
 * the person's own clock ({@see UserClock}, contract C11): a test participant whose
 * test clock already passed a job leaves it where it is.
 */
class QueuedJobTimezoneAdjustmentService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly LoggerInterface $logger,
        private readonly UserClock $clock,
    ) {
    }

    /**
     * Adjust a user's queued future wall-clock jobs to a new timezone. A moved job keeps the schedule
     * kind it was planned with.
     *
     * @param int $userId
     *   The user whose queued future jobs should be recalculated.
     * @param string $newTimezoneId
     *   The user's new timezone identifier (e.g. `Europe/Zurich`).
     *
     * @return int
     *   The number of jobs whose execution time was recalculated.
     */
    public function adjustForUser(int $userId, string $newTimezoneId): int
    {
        $newTimezone = $this->safeTimezone($newTimezoneId);
        if ($newTimezone === null) {
            return 0;
        }

        $utc = new \DateTimeZone('UTC');
        // "Future" on the person's own clock (contract C11): a test participant's offset counts, as for the runner.
        $jobs = $this->scheduledJobRepository->findQueuedFutureJobsForUser($userId, $this->clock->now($userId));

        $adjusted = 0;
        foreach ($jobs as $job) {
            $config = $job->getConfig() ?? [];
            $schedule = isset($config['schedule']) && is_array($config['schedule']) ? $config['schedule'] : [];

            // F104: only a job planned for a local wall-clock time ("at 07:00") follows the person to the new
            // timezone. A relative one ("after 2 hours") is an instant and keeps it, and so does any job that
            // never stored what kind of schedule it has: moving it would be a guess.
            if (($schedule['wall_clock'] ?? false) !== true) {
                continue;
            }

            $oldTimezone = $this->safeTimezone(is_string($schedule['timezone'] ?? null) ? $schedule['timezone'] : '')
                ?? $utc;

            // Reinterpret the same local wall-clock time in the new timezone so
            // the intended local delivery time is preserved.
            $localWall = \DateTime::createFromInterface($job->getDateToBeExecuted())
                ->setTimezone($oldTimezone)
                ->format('Y-m-d H:i:s');

            $newUtc = (new \DateTime($localWall, $newTimezone))->setTimezone($utc);
            if ($newUtc->getTimestamp() === $job->getDateToBeExecuted()->getTimestamp()
                && ($schedule['timezone'] ?? null) === $newTimezoneId) {
                continue;
            }

            $job->setDateToBeExecuted($newUtc);
            $schedule['timezone'] = $newTimezoneId;
            $schedule['timezone_source'] = 'user';
            $schedule['local_datetime'] = \DateTime::createFromInterface($newUtc)
                ->setTimezone($newTimezone)
                ->format('Y-m-d\TH:i:s');
            $config['schedule'] = $schedule;
            $job->setConfig($config);

            $adjusted++;
        }

        if ($adjusted === 0) {
            return 0;
        }

        $this->entityManager->flush();

        $this->transactionService->logTransaction(
            LookupService::TRANSACTION_TYPES_UPDATE,
            LookupService::TRANSACTION_BY_BY_USER,
            'scheduled_jobs',
            null,
            false,
            sprintf('Recalculated %d queued wall-clock job(s) to timezone %s for user %d', $adjusted, $newTimezoneId, $userId)
        );

        $this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->invalidateAllListsInCategory();

        $this->logger->info('Adjusted queued wall-clock jobs for timezone change', [
            'userId' => $userId,
            'newTimezone' => $newTimezoneId,
            'adjusted' => $adjusted,
        ]);

        return $adjusted;
    }

    private function safeTimezone(string $timezoneId): ?\DateTimeZone
    {
        if ($timezoneId === '') {
            return null;
        }

        try {
            return new \DateTimeZone($timezoneId);
        } catch (\Throwable) {
            return null;
        }
    }
}

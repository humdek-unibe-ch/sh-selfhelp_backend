<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Core;

use App\Entity\ScheduledJob;
use App\Repository\ScheduledJobRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\PublicId;
use App\Service\Core\QueuedJobTimezoneAdjustmentService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserClock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * F104: only a job planned for a local wall-clock time follows the person to a new timezone; a relative one ("after 2
 * hours") is an instant and keeps it, and so does a job that never stored what kind of schedule it has.
 */
final class QueuedJobTimezoneAdjustmentServiceTest extends TestCase
{
    /** @param array<string, mixed> $schedule */
    private function jobWith(array $schedule): ScheduledJob
    {
        // 10:00 UTC == 11:00 in Europe/Zurich (UTC+1 in January).
        return (new ScheduledJob(new \DateTimeImmutable('now'), PublicId::generate()))
            ->setDateToBeExecuted(new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC')))
            ->setConfig(['schedule' => $schedule + [
                'timezone' => 'Europe/Zurich',
                'timezone_source' => 'user',
                'local_datetime' => '2026-01-01T11:00:00',
            ]]);
    }

    private function serviceFor(ScheduledJob $job): QueuedJobTimezoneAdjustmentService
    {
        $repository = $this->createStub(ScheduledJobRepository::class);
        $repository->method('findQueuedFutureJobsForUser')->willReturn([$job]);

        $cache = $this->createStub(CacheService::class);
        $cache->method('withCategory')->willReturnSelf();

        return new QueuedJobTimezoneAdjustmentService(
            $this->createStub(EntityManagerInterface::class),
            $repository,
            $this->createStub(TransactionService::class),
            $cache,
            $this->createStub(LoggerInterface::class),
            // The repository is stubbed, so the clock is only read, never decides anything here.
            new UserClock($this->createStub(EntityManagerInterface::class), new \Symfony\Component\Clock\NativeClock()),
        );
    }

    private static function utcOf(ScheduledJob $job): string
    {
        return \DateTime::createFromInterface($job->getDateToBeExecuted())
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }

    public function testAWallClockJobKeepsItsLocalTimeInTheNewTimezone(): void
    {
        $job = $this->jobWith(['wall_clock' => true]);

        $adjusted = $this->serviceFor($job)->adjustForUser(42, 'Asia/Tokyo');

        self::assertSame(1, $adjusted);
        // The intended local time (11:00) is kept: 11:00 Asia/Tokyo (UTC+9) == 02:00 UTC.
        self::assertSame('2026-01-01 02:00:00', self::utcOf($job));
        $schedule = $job->getConfig()['schedule'] ?? null;
        self::assertIsArray($schedule);
        self::assertSame('Asia/Tokyo', $schedule['timezone'] ?? null);
        self::assertSame('user', $schedule['timezone_source'] ?? null);
        self::assertSame('2026-01-01T11:00:00', $schedule['local_datetime'] ?? null);
    }

    public function testARelativeJobKeepsItsInstant(): void
    {
        $job = $this->jobWith(['wall_clock' => false]);

        $adjusted = $this->serviceFor($job)->adjustForUser(42, 'Asia/Tokyo');

        self::assertSame(0, $adjusted);
        self::assertSame('2026-01-01 10:00:00', self::utcOf($job), '"After N hours" is an instant: a move changes nothing.');
        $schedule = $job->getConfig()['schedule'] ?? null;
        self::assertIsArray($schedule);
        self::assertSame('Europe/Zurich', $schedule['timezone'] ?? null);
    }

    public function testAJobThatNeverStoredItsScheduleKindIsLeftAlone(): void
    {
        $job = $this->jobWith([]);

        self::assertSame(0, $this->serviceFor($job)->adjustForUser(42, 'Asia/Tokyo'));
        self::assertSame('2026-01-01 10:00:00', self::utcOf($job), 'Moving a job of an unknown kind would be a guess.');
    }
}

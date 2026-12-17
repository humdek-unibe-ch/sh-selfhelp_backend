<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\Entity\User;
use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobWakeSignal;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A job due on a test participant's advanced clock wakes the scheduler (F450).
 */
final class JobSchedulerWakeTest extends QaKernelTestCase
{
    use ClockSensitiveTrait;

    public function testADueJobOfATestUserWakesTheScheduler(): void
    {
        static::mockTime('2027-03-01 10:00');
        $user = $this->user('qa.clock.wake.test@tpfwb.test', true, 86400);
        $job = (new ScheduledJobFactory($this->em))->createDueQueuedEmailJob(
            $user,
            'qa_clock_wake_test',
            new \DateTimeImmutable('2027-03-01 22:00:00', new \DateTimeZone('UTC')),
        );
        $signal = $this->service(ScheduledJobWakeSignal::class);
        $signal->clear();

        $this->service(JobSchedulerService::class)->wakeSchedulerWhenDue($job);

        self::assertSame(1, $signal->length());
    }

    public function testAFutureJobOfANormalUserDoesNotWake(): void
    {
        static::mockTime('2027-03-01 10:00');
        $user = $this->user('qa.clock.wake.real@tpfwb.test', false, 0);
        $job = (new ScheduledJobFactory($this->em))->createDueQueuedEmailJob(
            $user,
            'qa_clock_wake_real',
            new \DateTimeImmutable('2027-03-01 22:00:00', new \DateTimeZone('UTC')),
        );
        $signal = $this->service(ScheduledJobWakeSignal::class);
        $signal->clear();

        $this->service(JobSchedulerService::class)->wakeSchedulerWhenDue($job);

        self::assertSame(0, $signal->length());
    }

    private function user(string $email, bool $test, int $offsetSeconds): User
    {
        $factory = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $user = $factory->createUser($email);
        $user->setIsTest($test);
        $user->setTestClockOffsetSeconds($offsetSeconds);
        $this->em->flush();

        return $user;
    }
}

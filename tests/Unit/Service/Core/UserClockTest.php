<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Core;

use App\Service\Core\UserClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * UserClock reads real time from the injected clock (D320) and adds a test
 * participant's offset on top of it.
 */
final class UserClockTest extends TestCase
{
    public function testRealNowFollowsTheClock(): void
    {
        $clock = new UserClock(
            $this->createStub(EntityManagerInterface::class),
            new MockClock('2027-03-01 10:00:00'),
        );

        self::assertSame('2027-03-01T10:00:00+00:00', $clock->realNow()->format(DATE_ATOM));
    }

    public function testNowAddsTheTestOffset(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn('86400');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $clock = new UserClock($entityManager, new MockClock('2027-03-01 10:00:00'));

        self::assertSame('2027-03-02T10:00:00+00:00', $clock->now(5)->format(DATE_ATOM));
    }

    public function testNowOfANormalUserIsRealNow(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $clock = new UserClock($entityManager, new MockClock('2027-03-01 10:00:00'));

        self::assertSame('2027-03-01T10:00:00+00:00', $clock->now(5)->format(DATE_ATOM));
    }
}

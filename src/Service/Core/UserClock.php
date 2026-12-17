<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The one clock the scheduling paths ask (contract C11): the planner, the runner, the inactivity scan and the time
 * triggers read the time here and never call `new \DateTime('now')` themselves.
 *
 * A real participant lives in the real time. A test participant (`users.is_test`) has `test_clock_offset_seconds`
 * on top of it, so a study team can see tomorrow's jobs run today ({@see self::advance()}): every clock decision for
 * that person (planning dates, due jobs, execution conditions, inactivity, time triggers, stop dates) uses
 * {@see self::now()} with their id. Everybody else, and a decision that has no person, gets the real time.
 *
 * The real time comes from the injected clock, so tests freeze it with `MockClock` (D320).
 */
final class UserClock
{
    /** The longest test clock offset: one year ahead. */
    public const MAX_OFFSET_SECONDS = 31_536_000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /** The real time, in UTC. */
    public function realNow(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The time as the person lives it: the real time plus the test clock offset of a test user.
     *
     * @param int|null $userId null: no person, so the real time
     */
    public function now(?int $userId): \DateTimeImmutable
    {
        $offset = $this->offsetSeconds($userId);

        return $offset === 0 ? $this->realNow() : $this->realNow()->modify(sprintf('%+d seconds', $offset));
    }

    /** Whether the user is a test participant (contract C11). */
    public function isTestUser(?int $userId): bool
    {
        if ($userId === null || $userId < 1) {
            return false;
        }

        $flag = $this->entityManager->getConnection()->fetchOne('SELECT is_test FROM users WHERE id = :id', ['id' => $userId]);

        return is_numeric($flag) && (int) $flag === 1;
    }

    /** The offset of a test user in seconds; 0 for everybody else (a real participant never has one). */
    public function offsetSeconds(?int $userId): int
    {
        if ($userId === null || $userId < 1) {
            return 0;
        }
        $offset = $this->connection()->fetchOne(
            'SELECT test_clock_offset_seconds FROM users WHERE id = :id AND is_test = 1',
            ['id' => $userId],
        );

        return $offset === false || !is_numeric($offset) ? 0 : (int) $offset;
    }

    /**
     * Move the clock of a test user forward by `$seconds`, never beyond {@see self::MAX_OFFSET_SECONDS}.
     *
     * @return int the new offset
     * @throws \InvalidArgumentException when the person is not a test user or `$seconds` is not positive
     */
    public function advance(int $userId, int $seconds): int
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('The clock only moves forward.');
        }
        $current = $this->requireTestUser($userId);
        $next = min(self::MAX_OFFSET_SECONDS, $current + $seconds);
        $this->connection()->executeStatement(
            'UPDATE users SET test_clock_offset_seconds = :offset WHERE id = :id AND is_test = 1',
            ['offset' => $next, 'id' => $userId],
        );

        return $next;
    }

    /**
     * Put the clock of a test user back to the real time.
     *
     * @throws \InvalidArgumentException when the person is not a test user
     */
    public function reset(int $userId): void
    {
        $this->requireTestUser($userId);
        $this->connection()->executeStatement(
            'UPDATE users SET test_clock_offset_seconds = 0 WHERE id = :id AND is_test = 1',
            ['id' => $userId],
        );
    }

    /**
     * Turn the body of `POST /admin/users/{id}/test-clock` (`1d`, `1w`, `<n>h`) into seconds.
     *
     * @return int|null null when the text is not an accepted step
     */
    public static function secondsOf(string $advance): ?int
    {
        $advance = strtolower(trim($advance));
        if (preg_match('/^([1-9]\d{0,3})(h|d|w)$/', $advance, $match) !== 1) {
            return null;
        }
        $unit = ['h' => 3600, 'd' => 86400, 'w' => 604800][$match[2]];

        return min(self::MAX_OFFSET_SECONDS, (int) $match[1] * $unit);
    }

    private function requireTestUser(int $userId): int
    {
        $offset = $this->connection()->fetchOne('SELECT test_clock_offset_seconds FROM users WHERE id = :id AND is_test = 1', ['id' => $userId]);
        if ($offset === false) {
            throw new \InvalidArgumentException('Not a test user.');
        }

        return is_numeric($offset) ? (int) $offset : 0;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

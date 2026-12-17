<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Activity;

use App\Service\Core\Retention\RetentionPolicyInterface;
use Doctrine\DBAL\Connection;

/**
 * Deletes `activity_events` older than `activity_retention_days` (D321).
 * `0` keeps every row.
 */
final class ActivityRetentionPolicy implements RetentionPolicyInterface
{
    private const BATCH = 5000;

    public function __construct(
        private readonly Connection $connection,
        private readonly ActivitySettingsService $settings,
    ) {
    }

    public function name(): string
    {
        return 'activity';
    }

    public function purge(\DateTimeImmutable $now): int
    {
        $days = $this->settings->current()->retentionDays;
        if ($days <= 0) {
            return 0;
        }

        $cutoff = $now->modify(sprintf('-%d days', $days));
        $deleted = 0;
        do {
            $n = $this->connection->executeStatement(
                'DELETE FROM activity_events WHERE started_at < :cutoff ORDER BY id LIMIT ' . self::BATCH,
                ['cutoff' => $cutoff->format('Y-m-d H:i:s')],
            );
            if (!is_int($n)) {
                throw new \UnexpectedValueException('Deleting activity events must report how many went.');
            }
            $deleted += $n;
        } while ($n > 0);

        return $deleted;
    }
}

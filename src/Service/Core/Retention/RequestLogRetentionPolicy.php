<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core\Retention;

use App\Service\CMS\CmsPreferenceService;
use Doctrine\DBAL\Connection;

/**
 * Deletes `api_request_logs` older than `request_log_retention_days` (D317).
 * `0` keeps every row.
 */
final class RequestLogRetentionPolicy implements RetentionPolicyInterface
{
    private const BATCH = 5000;

    public function __construct(
        private readonly Connection $connection,
        private readonly CmsPreferenceService $preferences,
    ) {
    }

    public function name(): string
    {
        return 'request_log';
    }

    public function purge(\DateTimeImmutable $now): int
    {
        $days = $this->preferences->getRequestLogRetentionDays();
        if ($days <= 0) {
            return 0;
        }

        $cutoff = $now->modify(sprintf('-%d days', $days));
        $deleted = 0;
        do {
            $n = $this->connection->executeStatement(
                'DELETE FROM api_request_logs WHERE request_time < :cutoff ORDER BY id LIMIT ' . self::BATCH,
                ['cutoff' => $cutoff->format('Y-m-d H:i:s')],
            );
            if (!is_int($n)) {
                throw new \UnexpectedValueException('Deleting request-log rows must report how many went.');
            }
            $deleted += $n;
        } while ($n > 0);

        return $deleted;
    }
}

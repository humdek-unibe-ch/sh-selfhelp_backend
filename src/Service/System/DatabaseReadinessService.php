<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\System;

use Doctrine\DBAL\Connection;

/**
 * The question behind the public readiness probe (`GET /cms-api/v1/health`):
 * can the application run a real statement on its primary database? Nothing
 * else is read and nothing is reported beyond yes or no, so the probe leaks
 * no version, host or schema detail.
 */
class DatabaseReadinessService
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Whether a statement runs on the database connection. The cheapest possible
     * round-trip (`SELECT 1`) proves the connection can execute a statement.
     */
    public function isAvailable(): bool
    {
        try {
            $this->connection->executeQuery('SELECT 1')->fetchOne();
        } catch (\Throwable) {
            return false;
        }

        return true;
    }
}

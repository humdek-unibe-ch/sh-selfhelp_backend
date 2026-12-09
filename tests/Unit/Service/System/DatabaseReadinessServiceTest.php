<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\System;

use App\Service\System\DatabaseReadinessService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;

/**
 * The question behind the public readiness probe: can a real statement run on the primary database? The probe
 * (`HealthController`) answers 200 for yes and 503 for no; the controller no longer touches the connection.
 */
final class DatabaseReadinessServiceTest extends TestCase
{
    public function testItIsAvailableWhenTheStatementRuns(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchOne')->willReturn(1);
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturn($result);

        self::assertTrue((new DatabaseReadinessService($connection))->isAvailable());
    }

    public function testItIsNotAvailableWhenTheConnectionFails(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willThrowException(new \RuntimeException('connection refused'));

        self::assertFalse((new DatabaseReadinessService($connection))->isAvailable());
    }
}

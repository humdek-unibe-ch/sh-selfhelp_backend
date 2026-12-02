<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Migrations;

use App\Tests\Support\MigrationRoundTripTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Per-migration round-trip for the actions and jobs rework (`Version20261128114752`): the action columns and tables
 * (trigger logs, randomization counts, assignments, sequences, attention items), the job columns, the lookups, the
 * new permissions and the new routes.
 *
 * Release-tier (`#[Group('migration')]`): slow + needs CREATE DATABASE.
 */
#[Group('migration')]
final class Version20261128114752RoundTripTest extends MigrationRoundTripTestCase
{
    public function testActionsAndJobsReworkMigrationRoundTrips(): void
    {
        $this->assertMigrationRoundTrips('DoctrineMigrations\\Version20261128114752');
    }
}

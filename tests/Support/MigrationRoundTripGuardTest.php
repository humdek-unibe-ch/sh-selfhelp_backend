<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F388: a migration round trip refuses to run, and drops nothing, when its console children do not point at the
 * throwaway database.
 *
 * The harness is pointed at a sentinel database instead of its throwaway one (not at the shared test database: a broken
 * guard must not be able to destroy the database the suite runs on). The harness's probe creates the sentinel, sees the
 * wrong name and fails; the sentinel is still there afterwards, also after tearDown, so nothing was dropped.
 */
#[Group('migration')]
final class MigrationRoundTripGuardTest extends TestCase
{
    public function testAChildOnAnotherDatabaseStopsTheRoundTripBeforeAnythingIsDropped(): void
    {
        $harness = new class('probe') extends MigrationRoundTripTestCase {
            protected function throwawayUrlFor(string $baseUrl): string
            {
                $url = preg_replace('#(@[^/]+/)([^?]+)#', '${1}${2}_migrtguard', $baseUrl, 1);

                return is_string($url) ? $url : $baseUrl;
            }

            public function runSetUp(): void
            {
                $this->setUp();
            }

            public function runTearDown(): void
            {
                $this->tearDown();
            }

            public function sentinelExists(string $name): bool
            {
                return $this->queryInt(sprintf(
                    "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '%s'",
                    addslashes($name),
                )) === 1;
            }

            public function dropSentinel(string $name): void
            {
                $this->execSql(sprintf('DROP DATABASE IF EXISTS `%s`', str_replace('`', '', $name)));
            }
        };

        $rawUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: '';
        if (!is_string($rawUrl) || preg_match('#@[^/]+/([^?]+)#', $rawUrl, $match) !== 1) {
            self::markTestSkipped('DATABASE_URL is not set; the guard needs a reachable test DB server.');
        }
        $sentinel = rawurldecode($match[1]) . '_migrtguard_test' . MigrationRoundTripTestCase::currentTestToken();

        try {
            $harness->runSetUp();
            self::fail('The round trip started although its children point at ' . $sentinel . '.');
        } catch (AssertionFailedError $refused) {
            self::assertStringContainsString('does not point at its throwaway database', $refused->getMessage());
            self::assertStringContainsString($sentinel, $refused->getMessage(), 'The refusal names the database the child really used.');
        }

        try {
            self::assertTrue($harness->sentinelExists($sentinel), 'The refused setUp dropped nothing.');
            $harness->runTearDown();
            self::assertTrue($harness->sentinelExists($sentinel), 'The tearDown of a refused round trip drops nothing.');
        } finally {
            $harness->dropSentinel($sentinel);
        }
    }
}

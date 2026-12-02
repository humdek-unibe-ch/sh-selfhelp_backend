<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * DB-free check that migration throwaway names include TEST_TOKEN (F203 / F312).
 * Two workers with `dec` and `dec9` must not share a database name.
 */
final class MigrationThrowawayDatabaseNameTest extends TestCase
{
    public function testDifferentTokensDeriveDifferentThrowawayNames(): void
    {
        $dec = MigrationRoundTripTestCase::throwawayDatabaseNameOf('selfhelp_ci', 'dec');
        $dec9 = MigrationRoundTripTestCase::throwawayDatabaseNameOf('selfhelp_ci', 'dec9');

        self::assertSame('selfhelp_ci_migrt_testdec', $dec);
        self::assertSame('selfhelp_ci_migrt_testdec9', $dec9);
        self::assertNotSame($dec, $dec9);
    }

    public function testEmptyTokenKeepsThePlainTestSuffix(): void
    {
        self::assertSame(
            'selfhelp_ci_migrt_test',
            MigrationRoundTripTestCase::throwawayDatabaseNameOf('selfhelp_ci', ''),
        );
    }
}

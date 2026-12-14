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
 * Schema fixes before 1.0 (task `2026-12-11-database-fixes` part 1): charset, catalogue keys, marked languages,
 * live table names, hashed refresh tokens, no stored routines.
 */
#[Group('migration')]
final class Version20261211235651RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261211235651';
    private const PREVIOUS = 'DoctrineMigrations\\Version20261211183434';

    public function testTheSchemaFixesComeAndGo(): void
    {
        $this->migrate(self::PREVIOUS);
        $this->assertBeforeState();

        $this->migrate(self::VERSION);
        $this->assertAfterState();

        $this->migrate('prev');
        self::assertSame(
            1,
            $this->queryInt(
                "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() "
                . "AND table_name = 'languages' AND index_name = 'uq_languages_locale'"
            ),
            'down() restores uq_languages_locale.'
        );
        self::assertSame(
            0,
            $this->queryInt(
                "SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() "
                . "AND constraint_name = 'fk_data_rows_id_users'"
            ),
            'down() drops fk_data_rows_id_users.'
        );

        $this->migrate(self::VERSION);
        $this->assertAfterState();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the schema-fixes round trip');
    }

    private function assertBeforeState(): void
    {
        self::assertGreaterThan(
            0,
            $this->queryInt('SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE()'),
            'Before the migration the stored routines still exist.'
        );
        self::assertSame(
            0,
            $this->queryInt(
                "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() "
                . "AND table_name = 'data_tables' AND index_name = 'uq_data_tables_name_live'"
            ),
        );
        self::assertSame(
            0,
            $this->queryInt(
                "SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() "
                . "AND constraint_name = 'fk_data_rows_id_users'"
            ),
        );
    }

    private function assertAfterState(): void
    {
        self::assertSame(
            0,
            $this->queryInt('SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE()'),
            'up() drops every stored routine.'
        );
        self::assertSame(
            1,
            $this->queryInt(
                "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() "
                . "AND table_name = 'data_tables' AND index_name = 'uq_data_tables_name_live'"
            ),
            'up() adds uq_data_tables_name_live.'
        );
        self::assertSame(
            1,
            $this->queryInt(
                "SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() "
                . "AND constraint_name = 'fk_data_rows_id_users'"
            ),
            'up() adds fk_data_rows_id_users.'
        );
    }
}

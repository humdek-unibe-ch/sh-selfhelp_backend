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
 * TPF Workbench schema leftovers: `users.id_user_types` has no default, `validation_codes.id_groups`
 * and `sections_fields_translation.meta` are gone, `styles.id_render_target` and
 * `pages.id_page_access_types` are NOT NULL (the render target foreign key RESTRICTs).
 * down() restores columns and constraints, not data.
 */
#[Group('migration')]
final class Version20261204175146RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261204175146';

    public function testSchemaLeftoversMigrationRoundTrip(): void
    {
        $this->migrate(self::VERSION);
        $this->assertLeftoversGone();

        $this->migrate('prev');
        self::assertSame(1, $this->columnCount('validation_codes', 'id_groups'), 'down() restores validation_codes.id_groups');
        self::assertSame(1, $this->columnCount('sections_fields_translation', 'meta'), 'down() restores sections_fields_translation.meta');
        self::assertSame(1, $this->columnCount('users', 'id_user_types', 'AND COLUMN_DEFAULT IS NOT NULL'), 'down() restores the old default of users.id_user_types');
        self::assertSame(1, $this->columnCount('styles', 'id_render_target', "AND IS_NULLABLE = 'YES'"));
        self::assertSame(1, $this->columnCount('pages', 'id_page_access_types', "AND IS_NULLABLE = 'YES'"));
        self::assertSame(1, $this->renderTargetForeignKeyCount('SET NULL'));

        $this->migrate(self::VERSION);
        $this->assertLeftoversGone();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the schema leftovers migration round trip');
    }

    private function assertLeftoversGone(): void
    {
        self::assertSame(0, $this->columnCount('validation_codes', 'id_groups'), 'validation_codes has no id_groups: validation_code_groups is the only link');
        self::assertSame(0, $this->columnCount('sections_fields_translation', 'meta'), 'sections_fields_translation has no meta');
        self::assertSame(
            1,
            $this->columnCount('users', 'id_user_types', "AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL"),
            'users.id_user_types is NOT NULL and has no default: every user-create path sets the type',
        );
        self::assertSame(1, $this->columnCount('styles', 'id_render_target', "AND IS_NULLABLE = 'NO'"), 'styles.id_render_target is NOT NULL');
        self::assertSame(1, $this->columnCount('pages', 'id_page_access_types', "AND IS_NULLABLE = 'NO'"), 'pages.id_page_access_types is NOT NULL');
        self::assertSame(1, $this->renderTargetForeignKeyCount('RESTRICT'), 'styles.id_render_target RESTRICTs a lookup delete');
    }

    private function columnCount(string $table, string $column, string $extraCondition = ''): int
    {
        return $this->queryInt(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND COLUMN_NAME = '{$column}' {$extraCondition}",
        );
    }

    private function renderTargetForeignKeyCount(string $deleteRule): int
    {
        return $this->queryInt(
            "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'styles' AND CONSTRAINT_NAME = 'fk_styles_id_render_target' AND DELETE_RULE = '{$deleteRule}'",
        );
    }
}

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
 * Per-migration round-trip for entering records on behalf of a participant and the participant timeline
 * (`Version20261128172300`): the `allow_on_behalf` form setting with its three style links, the permission
 * `form.on_behalf` (held by the superuser role only), the two routes and the index `idx_transactions_table_entry` the
 * timeline reads the journal of a job by. Up writes all of it, down removes all of it, and the schema stays in sync with
 * the mapping.
 *
 * Release-tier (`#[Group('migration')]`): slow + needs CREATE DATABASE.
 */
#[Group('migration')]
final class Version20261128172300RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261128172300';

    public function testOnBehalfAndTimelineMigrationRoundTrips(): void
    {
        $this->migrate(self::VERSION);
        $this->assertSeeded();

        $this->migrate('prev');
        $this->assertRemoved();

        $this->migrate(self::VERSION);
        $this->assertSeeded();

        $this->migrate('latest');
        $this->assertSchemaInSync('after the round-trip of the on-behalf and timeline migration');
    }

    private function assertSeeded(): void
    {
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'allow_on_behalf'"));
        self::assertSame(
            3,
            $this->queryInt(
                'SELECT COUNT(*) FROM rel_fields_styles rfs JOIN fields f ON f.id = rfs.id_fields JOIN styles s ON s.id = rfs.id_styles '
                . "WHERE f.name = 'allow_on_behalf' AND s.name IN ('entry-form-list', 'form-record', 'form-log') AND rfs.default_value = '0'",
            ),
            'the three form styles offer the setting, off by default',
        );
        self::assertSame(
            1,
            $this->queryInt(
                'SELECT COUNT(*) FROM fields f JOIN field_types ft ON ft.id = f.id_field_types '
                . "WHERE f.name = 'allow_on_behalf' AND ft.name = 'checkbox'",
            ),
        );

        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM permissions WHERE name = 'form.on_behalf'"));
        self::assertSame(
            $this->queryInt('SELECT COUNT(*) FROM roles WHERE is_superuser = 1'),
            $this->queryInt(
                'SELECT COUNT(*) FROM rel_permissions_roles rpr JOIN permissions p ON p.id = rpr.id_permissions '
                . "WHERE p.name = 'form.on_behalf'",
            ),
            'only the superuser roles hold the permission',
        );

        self::assertSame(
            1,
            $this->queryInt(
                'SELECT COUNT(*) FROM api_routes ar JOIN rel_api_routes_permissions rarp ON rarp.id_api_routes = ar.id '
                . "JOIN permissions p ON p.id = rarp.id_permissions WHERE ar.route_name = 'users_managed' AND ar.path = '/users/managed' "
                . "AND ar.methods = 'GET' AND p.name = 'form.on_behalf'",
            ),
        );
        self::assertSame(
            1,
            $this->queryInt(
                'SELECT COUNT(*) FROM api_routes ar JOIN rel_api_routes_permissions rarp ON rarp.id_api_routes = ar.id '
                . "JOIN permissions p ON p.id = rarp.id_permissions WHERE ar.route_name = 'admin_users_timeline' "
                . "AND ar.path = '/admin/users/{userId}/timeline' AND ar.methods = 'GET' AND p.name = 'admin.user.read'",
            ),
        );

        self::assertSame(1, $this->indexColumnCount(1, 'table_name'), 'the journal of a job is found by table …');
        self::assertSame(1, $this->indexColumnCount(2, 'id_table_name'), '… and row');
    }

    /** How many columns of the timeline's journal index stand at this place of the index with this name (1, or 0 when it is missing). */
    private function indexColumnCount(int $place, string $column): int
    {
        return $this->queryInt(
            'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = \'transactions\' '
            . sprintf("AND index_name = 'idx_transactions_table_entry' AND seq_in_index = %d AND column_name = '%s'", $place, $column),
        );
    }

    private function assertRemoved(): void
    {
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'transactions' AND index_name = 'idx_transactions_table_entry'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'allow_on_behalf'"));
        self::assertSame(
            0,
            $this->queryInt(
                'SELECT COUNT(*) FROM rel_fields_styles rfs JOIN styles s ON s.id = rfs.id_styles '
                . "WHERE s.name IN ('entry-form-list', 'form-record', 'form-log') AND rfs.title = 'Allow entry on behalf'",
            ),
        );
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM permissions WHERE name = 'form.on_behalf'"));
        self::assertSame(
            0,
            $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE route_name IN ('users_managed', 'admin_users_timeline')"),
        );
    }
}

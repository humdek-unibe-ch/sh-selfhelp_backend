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
 * Per-migration round-trip for the Translations workbench (`Version20261201170929`): the five routes with their
 * permissions (the save route passes with any one of four) and the revision source `translation`. Up writes all of
 * it, down removes all of it and moves the revisions that used the door to `admin`, and the schema stays in sync with
 * the mapping.
 *
 * Release-tier (`#[Group('migration')]`): slow + needs CREATE DATABASE.
 */
#[Group('migration')]
final class Version20261201170929RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261201170929';

    /** Name => path, method and the permissions of which any one passes the route. */
    private const ROUTES = [
        'admin_translations_entries_get' => ['/admin/translations/entries', 'GET', ['admin.language.read']],
        'admin_translations_entries_save' => ['/admin/translations/entries', 'PUT', ['admin.page.update', 'admin.action.update', 'admin.navigation.update', 'admin.data.read']],
        'admin_translations_summary' => ['/admin/translations/summary', 'GET', ['admin.language.read']],
        'admin_translations_unpublished' => ['/admin/translations/unpublished', 'GET', ['admin.language.read']],
        'admin_navigation_menu_item_history' => ['/admin/navigation/items/{item_id}/history', 'GET', ['admin.navigation.read']],
    ];

    public function testTranslationsMigrationRoundTrips(): void
    {
        $this->migrate(self::VERSION);
        $this->assertSeeded();

        // A revision written through the door, so that going back has something to re-point.
        $this->execSql(
            'INSERT INTO revisions (kind, item_id, version, scope_key, created_at, actor_kind, id_sources, id_operations, writer, is_checkpoint) '
            . "SELECT 'navigation_item', 999999, 1, 'navigation_item:999999', NOW(), 'system', src.id, op.id, 'test', 0 "
            . 'FROM lookups src, lookups op '
            . "WHERE src.type_code = 'dataRevisionSources' AND src.lookup_code = 'translation' "
            . "AND op.type_code = 'dataRevisionOperations' AND op.lookup_code = 'update'",
        );

        $this->migrate('prev');
        $this->assertRemoved();
        self::assertSame(
            1,
            $this->queryInt(
                'SELECT COUNT(*) FROM revisions r JOIN lookups l ON l.id = r.id_sources '
                . "WHERE r.kind = 'navigation_item' AND r.item_id = 999999 AND l.lookup_code = 'admin'",
            ),
            'a revision written through the door is kept and now names the administration',
        );

        $this->migrate(self::VERSION);
        $this->assertSeeded();

        $this->migrate('latest');
        $this->assertSchemaInSync('after the round-trip of the translations migration');
    }

    private function assertSeeded(): void
    {
        self::assertSame(
            1,
            $this->queryInt("SELECT COUNT(*) FROM lookups WHERE type_code = 'dataRevisionSources' AND lookup_code = 'translation'"),
            'the door exists',
        );

        foreach (self::ROUTES as $name => [$path, $method, $permissions]) {
            self::assertSame(
                1,
                $this->queryInt(
                    "SELECT COUNT(*) FROM api_routes WHERE route_name = '$name' AND version = 'v1' AND path = '$path' AND methods = '$method'",
                ),
                "the route $name exists",
            );
            $granted = $this->queryInt(
                'SELECT COUNT(*) FROM api_routes ar JOIN rel_api_routes_permissions rarp ON rarp.id_api_routes = ar.id '
                . "JOIN permissions p ON p.id = rarp.id_permissions WHERE ar.route_name = '$name' AND ar.version = 'v1' "
                . "AND p.name IN ('" . implode("','", $permissions) . "')",
            );
            self::assertSame(count($permissions), $granted, "the route $name holds exactly its permissions");
            self::assertSame(
                count($permissions),
                $this->queryInt(
                    'SELECT COUNT(*) FROM api_routes ar JOIN rel_api_routes_permissions rarp ON rarp.id_api_routes = ar.id '
                    . "WHERE ar.route_name = '$name' AND ar.version = 'v1'",
                ),
                "the route $name holds no other permission",
            );
        }
    }

    private function assertRemoved(): void
    {
        self::assertSame(
            0,
            $this->queryInt("SELECT COUNT(*) FROM lookups WHERE type_code = 'dataRevisionSources' AND lookup_code = 'translation'"),
        );
        self::assertSame(
            0,
            $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE route_name IN ('" . implode("','", array_keys(self::ROUTES)) . "')"),
        );
    }
}

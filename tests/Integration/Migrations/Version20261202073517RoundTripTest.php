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
 * Per-migration round-trip for the Translations export and import routes (`Version20261202073517`).
 *
 * Release-tier (`#[Group('migration')]`): slow + needs CREATE DATABASE.
 */
#[Group('migration')]
final class Version20261202073517RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261202073517';

    /** Name => path, method and the permissions of which any one passes the route. */
    private const ROUTES = [
        'admin_translations_export' => ['/admin/translations/export', 'GET', ['admin.language.read']],
        'admin_translations_import_preview' => ['/admin/translations/import/preview', 'POST', ['admin.language.read']],
        'admin_translations_import_apply' => ['/admin/translations/import/apply', 'POST', ['admin.page.update', 'admin.action.update', 'admin.navigation.update', 'admin.data.read']],
    ];

    public function testTranslationsExchangeMigrationRoundTrips(): void
    {
        $this->migrate(self::VERSION);
        $this->assertSeeded();

        $this->migrate('prev');
        $this->assertRemoved();

        $this->migrate(self::VERSION);
        $this->assertSeeded();

        $this->migrate('latest');
        $this->assertSchemaInSync('after the round-trip of the translations exchange migration');
    }

    private function assertSeeded(): void
    {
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
            $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE route_name IN ('" . implode("','", array_keys(self::ROUTES)) . "')"),
        );
    }
}

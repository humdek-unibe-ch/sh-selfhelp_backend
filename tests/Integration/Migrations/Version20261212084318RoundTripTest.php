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
 * Language restore route (D267, task `2026-12-11-database-fixes` P2): after `up()` the route
 * `admin_languages_restore` exists and needs `admin.language.update`; after `down()` it is gone; `up()` again brings it back.
 */
#[Group('migration')]
final class Version20261212084318RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261212084318';
    private const PREVIOUS = 'DoctrineMigrations\\Version20261211235651';

    public function testTheLanguageRestoreRouteComesAndGoes(): void
    {
        $this->migrate(self::PREVIOUS);
        self::assertSame(0, $this->routeCount(), 'The route does not exist before the migration.');

        $this->migrate(self::VERSION);
        $this->assertRouteWithUpdateRight();

        $this->migrate('prev');
        self::assertSame(0, $this->routeCount(), 'down() removes the route.');
        self::assertSame(0, $this->queryInt(
            'SELECT COUNT(*) FROM rel_api_routes_permissions rarp LEFT JOIN api_routes ar ON ar.id = rarp.id_api_routes WHERE ar.id IS NULL'
        ), 'down() leaves no permission link without its route.');

        $this->migrate(self::VERSION);
        $this->assertRouteWithUpdateRight();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the language restore route round trip');
    }

    private function assertRouteWithUpdateRight(): void
    {
        self::assertSame(1, $this->routeCount(), 'up() adds the route once.');
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM api_routes WHERE route_name = 'admin_languages_restore' AND version = 'v1' "
            . "AND path = '/admin/languages/{id}/restore' AND methods = 'POST' "
            . "AND controller LIKE '%AdminLanguageController::restoreLanguage' AND id_plugins IS NULL"
        ), 'The route has its path, method and controller.');
        $links = 'SELECT COUNT(*) FROM rel_api_routes_permissions rarp JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . "JOIN permissions p ON p.id = rarp.id_permissions WHERE ar.route_name = 'admin_languages_restore'";
        self::assertSame(1, $this->queryInt($links), 'The route needs exactly one right.');
        self::assertSame(1, $this->queryInt($links . " AND p.name = 'admin.language.update'"), 'That right is admin.language.update.');
    }

    private function routeCount(): int
    {
        return $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE route_name = 'admin_languages_restore'");
    }
}

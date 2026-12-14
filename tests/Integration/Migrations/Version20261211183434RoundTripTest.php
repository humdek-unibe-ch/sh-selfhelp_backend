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
 * The history route of the system-text overrides (D264, task `2026-12-11-text-store-history`): after `up()` the route
 * `admin_texts_system_history` exists and needs `admin.text.read`; after `down()` it is gone; `up()` again brings it back.
 */
#[Group('migration')]
final class Version20261211183434RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261211183434';
    private const PREVIOUS = 'DoctrineMigrations\\Version20261211173815';

    public function testTheSystemTextsHistoryRouteComesAndGoes(): void
    {
        $this->migrate(self::PREVIOUS);
        self::assertSame(0, $this->routeCount(), 'The route does not exist before the migration.');

        $this->migrate(self::VERSION);
        $this->assertRouteWithReadRight();

        $this->migrate('prev');
        self::assertSame(0, $this->routeCount(), 'down() removes the route.');
        self::assertSame(0, $this->queryInt(
            'SELECT COUNT(*) FROM rel_api_routes_permissions rarp LEFT JOIN api_routes ar ON ar.id = rarp.id_api_routes WHERE ar.id IS NULL'
        ), 'down() leaves no permission link without its route.');

        $this->migrate(self::VERSION);
        $this->assertRouteWithReadRight();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the system texts history route round trip');
    }

    private function assertRouteWithReadRight(): void
    {
        self::assertSame(1, $this->routeCount(), 'up() adds the route once.');
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM api_routes WHERE route_name = 'admin_texts_system_history' AND version = 'v1' "
            . "AND path = '/admin/texts/system/history' AND methods = 'GET' "
            . "AND controller LIKE '%AdminSystemTextController::getSystemTextsHistory' AND id_plugins IS NULL"
        ), 'The route has its path, method and controller.');
        $links = 'SELECT COUNT(*) FROM rel_api_routes_permissions rarp JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . "JOIN permissions p ON p.id = rarp.id_permissions WHERE ar.route_name = 'admin_texts_system_history'";
        self::assertSame(1, $this->queryInt($links), 'The route needs exactly one right.');
        self::assertSame(1, $this->queryInt($links . " AND p.name = 'admin.text.read'"), 'That right is admin.text.read.');
    }

    private function routeCount(): int
    {
        return $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE route_name = 'admin_texts_system_history'");
    }
}

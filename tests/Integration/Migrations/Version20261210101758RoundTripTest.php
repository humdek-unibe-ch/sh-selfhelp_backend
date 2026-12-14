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
 * Round trip of the routes of the system texts: the public `texts_get` and the two admin routes with their rights.
 */
#[Group('migration')]
final class Version20261210101758RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261210101758';

    public function testSystemTextRoutesRoundTrip(): void
    {
        $this->migrate(self::VERSION);
        $this->assertRoutes(1);

        $this->migrate('prev');
        $this->assertRoutes(0);

        $this->migrate(self::VERSION);
        $this->assertRoutes(1);
        $this->migrate('latest');
        $this->assertSchemaInSync('after the system text routes round trip');
    }

    private function assertRoutes(int $expected): void
    {
        self::assertSame($expected, $this->queryInt(
            "SELECT COUNT(*) FROM api_routes ar WHERE ar.route_name = 'texts_get' AND ar.version = 'v1' AND ar.is_public = 1
             AND ar.path = '/texts/{audience}' AND NOT EXISTS (SELECT 1 FROM rel_api_routes_permissions perm WHERE perm.id_api_routes = ar.id)",
        ));
        self::assertSame($expected, $this->queryInt(
            "SELECT COUNT(*) FROM api_routes ar JOIN rel_api_routes_permissions perm ON perm.id_api_routes = ar.id
             JOIN permissions p ON p.id = perm.id_permissions AND p.name = 'admin.text.read'
             WHERE ar.route_name = 'admin_texts_system_get' AND ar.methods = 'GET' AND ar.is_public = 0",
        ));
        self::assertSame($expected, $this->queryInt(
            "SELECT COUNT(*) FROM api_routes ar JOIN rel_api_routes_permissions perm ON perm.id_api_routes = ar.id
             JOIN permissions p ON p.id = perm.id_permissions AND p.name = 'admin.text.update'
             WHERE ar.route_name = 'admin_texts_system_save' AND ar.methods = 'PUT' AND ar.is_public = 0",
        ));
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Service\CMS\Translation\TranslationAccess;
use App\Service\CMS\Translation\TranslationAdapters;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * P2-A9 of task `2026-12-04-text-store` ("Any owner's right opens it", decided 2026-12-09): the permission lists of the
 * Translations routes in `api_routes` are the ones {@see TranslationAccess} computes from the owner adapters, so the
 * lists cannot drift. Read routes take any read right and the language admin's; write routes any update right.
 */
#[Group('text-store')]
#[Group('security')]
final class TranslationRouteRightsTest extends QaKernelTestCase
{
    private const READ_ROUTES = ['admin_translations_entries_get', 'admin_translations_summary', 'admin_translations_unpublished', 'admin_translations_export', 'admin_translations_import_preview'];
    private const WRITE_ROUTES = ['admin_translations_entries_save', 'admin_translations_import_apply'];

    public function testTheReadRoutesTakeExactlyTheReadRightsTheAccessServiceComputes(): void
    {
        $expected = $this->service(TranslationAccess::class)->readPermissions();
        self::assertContains('admin.language.read', $expected, 'A language admin keeps today\'s access.');
        foreach (self::READ_ROUTES as $route) {
            self::assertSame($expected, $this->permissionsOf($route), $route);
        }
    }

    public function testTheWriteRoutesTakeExactlyTheUpdateRightsTheAccessServiceComputes(): void
    {
        $expected = $this->service(TranslationAccess::class)->updatePermissions();
        foreach (self::WRITE_ROUTES as $route) {
            self::assertSame($expected, $this->permissionsOf($route), $route);
        }
    }

    public function testEveryOwnerDeclaresItsRightsAndTheTextRightsOpenTheGlobalValues(): void
    {
        $declared = [];
        foreach ($this->service(TranslationAdapters::class)->all() as $kind => $adapter) {
            self::assertNotSame([], $adapter->readPermissions(), $kind);
            self::assertNotSame([], $adapter->updatePermissions(), $kind);
            $declared[$kind] = [$adapter->readPermissions(), $adapter->updatePermissions()];
        }
        self::assertSame([['admin.text.read'], ['admin.text.update']], $declared['global'] ?? null);
        self::assertSame([['admin.text.read'], ['admin.text.update']], $declared['system'] ?? null);
        self::assertSame([['admin.text.read'], ['admin.text.update']], $declared['resource'] ?? null, 'Plugin item texts open with the text rights (decided 2026-12-10).');
        self::assertSame([['admin.asset.read'], ['admin.asset.update']], $declared['asset'] ?? null);
        self::assertSame([['admin.navigation.read'], ['admin.navigation.update']], $declared['navigation_settings'] ?? null);
        self::assertSame([['admin.data.read'], ['admin.data.read']], $declared['record'] ?? null, 'Records keep admin.data.read for both, as before.');
    }

    /** @return list<string> the permissions of a route row, sorted */
    private function permissionsOf(string $route): array
    {
        $permissions = array_map(static fn (mixed $name): string => self::coerceString($name), $this->service(Connection::class)->fetchFirstColumn(
            'SELECT p.name FROM api_routes ar JOIN rel_api_routes_permissions rarp ON rarp.id_api_routes = ar.id '
            . 'JOIN permissions p ON p.id = rarp.id_permissions WHERE ar.route_name = ? ORDER BY p.name',
            [$route],
        ));
        self::assertNotSame([], $permissions, 'The route ' . $route . ' exists.');

        return $permissions;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Migrations;

use App\Service\System\MobileAppTextDefaults;
use App\Tests\Support\MigrationRoundTripTestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('migration')]
final class Version20261203142125RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261203142125';

    public function testMobileConfigPageAndClientVersionRouteRoundTrip(): void
    {
        $this->migrate(self::VERSION);
        $this->assertSeeded();

        $this->migrate('prev');
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE route_name = 'client_version_get'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM pages WHERE keyword = 'sh-mobile-config'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'mobile_config'"));
        self::assertSame(0, $this->queryInt(
            "SELECT COUNT(*) FROM fields WHERE name IN ('" . implode("','", MobileAppTextDefaults::fieldNames()) . "')",
        ));

        $this->migrate(self::VERSION);
        $this->assertSeeded();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the mobile config migration round trip');
    }

    private function assertSeeded(): void
    {
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM api_routes ar WHERE route_name = 'client_version_get' AND version = 'v1'
             AND path = '/client-version' AND methods = 'GET' AND is_public = 1
             AND NOT EXISTS (SELECT 1 FROM rel_api_routes_permissions perm WHERE perm.id_api_routes = ar.id)",
        ));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'mobile_config'"));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types AND pt.name = 'mobile_config'
             WHERE p.keyword = 'sh-mobile-config' AND p.id_parent_page IS NULL",
        ));
        self::assertSame(9, $this->queryInt(
            "SELECT COUNT(*) FROM fields f
             JOIN rel_fields_page_types link ON link.id_fields = f.id
             JOIN page_types pt ON pt.id = link.id_page_types AND pt.name = 'mobile_config'
             WHERE f.name IN ('" . implode("','", MobileAppTextDefaults::fieldNames()) . "')
               AND f.display = 1 AND link.title IS NOT NULL AND link.help IS NOT NULL",
        ));
        self::assertSame(2, $this->queryInt(
            "SELECT COUNT(*) FROM fields f
             JOIN field_types ft ON ft.id = f.id_field_types AND ft.name = 'textarea'
             WHERE f.name IN ('mobile_update_required_text', 'mobile_update_available_text')",
        ));
        self::assertSame(9, $this->queryInt(
            "SELECT COUNT(*) FROM pages_fields_translation text
             JOIN pages p ON p.id = text.id_pages AND p.keyword = 'sh-mobile-config'
             JOIN fields f ON f.id = text.id_fields
             JOIN fields language_field ON language_field.name = 'default_language_id'
             LEFT JOIN pages prefs ON prefs.keyword = 'sh-cms-preferences'
             LEFT JOIN pages_fields_translation pref
               ON pref.id_pages = prefs.id AND pref.id_fields = language_field.id AND pref.id_languages = 1
             WHERE text.id_languages = COALESCE(NULLIF(CAST(pref.content AS UNSIGNED), 1), (SELECT MIN(id) FROM languages WHERE id > 1))
               AND f.name IN ('" . implode("','", MobileAppTextDefaults::fieldNames()) . "')",
        ));
        self::assertSame(0, $this->queryInt(
            "SELECT COUNT(*) FROM pages_fields_translation t JOIN fields f ON f.id = t.id_fields
             WHERE t.id_languages = 1 AND f.name IN ('" . implode("','", MobileAppTextDefaults::fieldNames()) . "')",
        ));
        self::assertSame(0, $this->queryInt(
            "SELECT COUNT(*) FROM fields WHERE name IN ('app_update_required_text', 'app_update_available_text')",
        ));
    }
}

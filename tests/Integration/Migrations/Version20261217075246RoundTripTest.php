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
 * Participant activity migration (D321): table, group and user columns, settings page,
 * `track_clicks`, permissions, routes and the profile share fields.
 */
#[Group('migration')]
final class Version20261217075246RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261217075246';

    private const SETTINGS_FIELDS = "'activity_enabled','activity_track_page_time','activity_track_clicks',"
        . "'activity_audience','activity_personal_choice','activity_pages_mode','activity_pages','activity_retention_days'";

    private const ROUTES = "'activity_events_ingest','auth_user_activity_preference_update',"
        . "'admin_activity_settings_get','admin_activity_settings_update','admin_activity_settings_history',"
        . "'admin_activity_events','admin_activity_export'";

    public function testActivityMigrationRoundTrip(): void
    {
        $this->migrate(self::VERSION);
        $this->assertSeeded();

        $this->migrate('prev');
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_events'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'groups' AND COLUMN_NAME = 'track_activity'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'activity_choice'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM pages WHERE keyword = 'tpfwb-activity-tracking'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'activity_tracking'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'track_clicks' AND id_plugins IS NULL"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name IN ('activity_share_label', 'activity_share_description') AND id_plugins IS NULL"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM permissions WHERE name IN ('admin.activity.read', 'admin.activity.update')"));
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM api_routes WHERE route_name IN (' . self::ROUTES . ')'));

        $this->migrate(self::VERSION);
        $this->assertSeeded();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the activity tracking migration round trip');
    }

    private function assertSeeded(): void
    {
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_events'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'groups' AND COLUMN_NAME = 'track_activity'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'activity_choice'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'activity_tracking' AND kind = 'settings'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM pages WHERE keyword = 'tpfwb-activity-tracking'"));
        self::assertSame(8, $this->queryInt(
            "SELECT COUNT(*) FROM fields f
             JOIN rel_fields_page_types link ON link.id_fields = f.id
             JOIN page_types pt ON pt.id = link.id_page_types AND pt.name = 'activity_tracking'
             WHERE f.name IN (" . self::SETTINGS_FIELDS . ")",
        ));
        self::assertSame(1, $this->pagePropertyEquals('activity_enabled', '0'));
        self::assertSame(1, $this->pagePropertyEquals('activity_track_page_time', '1'));
        self::assertSame(1, $this->pagePropertyEquals('activity_track_clicks', '0'));
        self::assertSame(1, $this->pagePropertyEquals('activity_audience', 'all_users'));
        self::assertSame(1, $this->pagePropertyEquals('activity_personal_choice', 'opt_in'));
        self::assertSame(1, $this->pagePropertyEquals('activity_pages_mode', 'all_except'));
        self::assertSame(1, $this->pagePropertyEquals('activity_pages', '[]'));
        self::assertSame(1, $this->pagePropertyEquals('activity_retention_days', '365'));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'track_clicks' AND translatable = 0 AND id_plugins IS NULL"));
        self::assertSame(
            $this->queryInt('SELECT COUNT(*) FROM styles'),
            $this->queryInt(
                "SELECT COUNT(*) FROM rel_fields_styles rfs INNER JOIN fields f ON f.id = rfs.id_fields WHERE f.name = 'track_clicks'",
            ),
        );
        self::assertSame(2, $this->queryInt("SELECT COUNT(*) FROM permissions WHERE name IN ('admin.activity.read', 'admin.activity.update')"));
        self::assertSame(7, $this->queryInt('SELECT COUNT(*) FROM api_routes WHERE route_name IN (' . self::ROUTES . ')'));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE route_name = 'admin_activity_settings_history'"));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM texts t
             INNER JOIN sections sec ON sec.id = t.owner_id
             INNER JOIN lookups k ON k.id = t.id_text_owner_kinds AND k.type_code = 'textOwnerKinds' AND k.lookup_code = 'section'
             INNER JOIN languages l ON l.id = t.id_languages AND l.locale = 'de-CH'
             WHERE sec.name = 'profile-sys-profile' AND t.text_key = 'activity_share_label'
               AND t.content = 'Meine Aktivität mit dem Studienteam teilen'",
        ));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM texts t
             INNER JOIN sections sec ON sec.id = t.owner_id
             INNER JOIN lookups k ON k.id = t.id_text_owner_kinds AND k.type_code = 'textOwnerKinds' AND k.lookup_code = 'section'
             INNER JOIN languages l ON l.id = t.id_languages AND l.locale = 'de-CH'
             WHERE sec.name = 'profile-sys-profile' AND t.text_key = 'activity_share_description'
               AND t.content = 'Welche Seiten Sie öffnen und wie lange Sie dort bleiben. Sie können das jederzeit ändern.'",
        ));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE route_name = 'activity_events_ingest' AND is_public = 1 AND path = '/activity/events'"));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM fields f
             JOIN rel_fields_styles rfs ON rfs.id_fields = f.id
             JOIN styles s ON s.id = rfs.id_styles AND s.name = 'profile'
             WHERE f.name = 'activity_share_label' AND f.translatable = 1",
        ));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM fields f
             JOIN rel_fields_styles rfs ON rfs.id_fields = f.id
             JOIN styles s ON s.id = rfs.id_styles AND s.name = 'profile'
             WHERE f.name = 'activity_share_description' AND f.translatable = 1",
        ));
    }

    private function pagePropertyEquals(string $fieldName, string $content): int
    {
        return $this->queryInt(
            "SELECT COUNT(*) FROM page_properties pp
             INNER JOIN pages p ON p.id = pp.id_pages AND p.keyword = 'tpfwb-activity-tracking'
             INNER JOIN fields f ON f.id = pp.id_fields AND f.name = '{$fieldName}'
             WHERE pp.content = '{$content}'",
        );
    }
}

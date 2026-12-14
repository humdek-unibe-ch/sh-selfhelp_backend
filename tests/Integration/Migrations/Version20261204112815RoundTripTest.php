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
 * Page type kinds (F35). Deleted `pages_fields_translation` rows of F478 are not
 * restored on down() (before 1.0, rule 8.4). The five unused page types, their
 * field links and the `maintenance*` fields are not seeded, so up() and down()
 * leave them alone.
 */
#[Group('migration')]
final class Version20261204112815RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261204112815';

    public function testPageKindMigrationRoundTrip(): void
    {
        $this->migrate(self::VERSION);
        $this->assertKindsSeeded();

        $this->migrate('prev');
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'experiment'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'core'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'content'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'system'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pages' AND COLUMN_NAME = 'is_system'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'page_types' AND COLUMN_NAME = 'kind'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rel_fields_pages'"));
        // The seed does not write the five unused page types or the maintenance* fields.
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name IN ('intern','maintenance','emails','tpfwb_global_css','tpfwb_security_questions')"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name IN ('maintenance','maintenance_date','maintenance_time')"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'global_values'"));

        $this->migrate(self::VERSION);
        $this->assertKindsSeeded();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the page kind migration round trip');
    }

    private function assertKindsSeeded(): void
    {
        $expected = [
            'cms_preferences' => 'settings',
            'content' => 'content',
            'global_css' => 'settings',
            'global_values' => 'settings',
            'mail_config' => 'settings',
            'mobile_config' => 'settings',
            'system' => 'system',
        ];
        self::assertSame(count($expected), $this->queryInt('SELECT COUNT(*) FROM page_types'));
        foreach ($expected as $name => $kind) {
            self::assertSame(
                1,
                $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = '{$name}' AND kind = '{$kind}'"),
                "page_types.{$name} must have kind {$kind}",
            );
        }

        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pages' AND COLUMN_NAME = 'is_system'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rel_fields_pages'"));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM fields f
             JOIN field_types ft ON ft.id = f.id_field_types AND ft.name = 'json'
             JOIN rel_fields_page_types link ON link.id_fields = f.id
             JOIN page_types pt ON pt.id = link.id_page_types AND pt.name = 'global_values'
             WHERE f.name = 'global_values' AND f.display = 1",
        ));
        self::assertSame(0, $this->queryInt(
            "SELECT COUNT(*) FROM page_types WHERE name IN ('intern','maintenance','emails','tpfwb_global_css','tpfwb_security_questions','experiment','core')",
        ));
        self::assertSame(0, $this->queryInt(
            "SELECT COUNT(*) FROM fields WHERE name IN ('maintenance','maintenance_date','maintenance_time')",
        ));
    }
}

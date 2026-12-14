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
 * Round trip of the migration that deletes the nine fields of the settings page `tpfwb-mobile-config` (the app texts are
 * system texts now). The page and its page type `mobile_config` stay without fields; down brings the fields and their
 * links back without texts.
 */
#[Group('migration')]
final class Version20261210101012RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261210101012';

    private const FIELDS = "'mobile_update_required_title','mobile_update_required_text','mobile_update_required_checking',"
        . "'mobile_update_required_store_button','mobile_update_required_try_again_button','mobile_update_available_title',"
        . "'mobile_update_available_text','mobile_update_available_store_button','mobile_update_available_dismiss_button'";

    public function testMobileConfigPageStaysWithoutFieldsAndTheFieldsComeBack(): void
    {
        $this->migrate(self::VERSION);
        $this->assertPageWithoutFields();

        $this->migrate('prev');
        $this->assertPageExists();
        self::assertSame(9, $this->queryInt(
            "SELECT COUNT(*) FROM fields f
             JOIN rel_fields_page_types link ON link.id_fields = f.id
             JOIN page_types pt ON pt.id = link.id_page_types AND pt.name = 'mobile_config'
             WHERE f.name IN (" . self::FIELDS . ')',
        ));

        $this->migrate(self::VERSION);
        $this->assertPageWithoutFields();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the mobile config page migration round trip');
    }

    private function assertPageExists(): void
    {
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM page_types WHERE name = 'mobile_config' AND kind = 'settings'"));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM pages p JOIN page_types pt ON pt.id = p.id_page_types AND pt.name = 'mobile_config'
             WHERE p.keyword = 'tpfwb-mobile-config'",
        ));
    }

    private function assertPageWithoutFields(): void
    {
        $this->assertPageExists();
        self::assertSame(0, $this->queryInt(
            "SELECT COUNT(*) FROM rel_fields_page_types link
             JOIN page_types pt ON pt.id = link.id_page_types AND pt.name = 'mobile_config'",
        ));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name LIKE 'mobile\\_update\\_%'"));
    }
}

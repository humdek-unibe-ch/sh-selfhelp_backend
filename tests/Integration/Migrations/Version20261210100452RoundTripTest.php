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
 * Round trip of the migration that deletes the ten mail subject and body fields of `tpfwb-mail-config` (their texts are
 * system texts now): up removes them, down brings fields and links back, the four sender properties stay throughout.
 */
#[Group('migration')]
final class Version20261210100452RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261210100452';

    private const TEXT_FIELDS = "'mail_2fa_subject','mail_2fa_body','mail_confirm_subject','mail_confirm_body','mail_welcome_subject',"
        . "'mail_welcome_body','mail_recovery_subject','mail_recovery_body','mail_password_changed_subject','mail_password_changed_body'";

    private const SENDER_FIELDS = "'mail_from_email','mail_from_name','mail_reply_to','mail_is_html'";

    public function testMailTextFieldsGoAndComeBack(): void
    {
        $this->migrate(self::VERSION);
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM fields WHERE name IN (' . self::TEXT_FIELDS . ')'));
        self::assertSame(4, $this->linkedTo('mail_config', self::SENDER_FIELDS));

        $this->migrate('prev');
        self::assertSame(10, $this->linkedTo('mail_config', self::TEXT_FIELDS));
        self::assertSame(4, $this->linkedTo('mail_config', self::SENDER_FIELDS));

        $this->migrate(self::VERSION);
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM fields WHERE name IN (' . self::TEXT_FIELDS . ')'));
        $this->migrate('latest');
        $this->assertSchemaInSync('after the mail text fields migration round trip');
    }

    private function linkedTo(string $pageType, string $fieldList): int
    {
        return $this->queryInt(
            "SELECT COUNT(*) FROM fields f
             JOIN rel_fields_page_types link ON link.id_fields = f.id
             JOIN page_types pt ON pt.id = link.id_page_types AND pt.name = '{$pageType}'
             WHERE f.name IN ({$fieldList})",
        );
    }
}

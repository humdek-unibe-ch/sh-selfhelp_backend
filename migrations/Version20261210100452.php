<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Text store, part 3 (task `2026-12-04-text-store`): the mail subjects and bodies are system texts.
 *
 * The subject and body of every mail type are the system texts `mail.<type>.subject` and `mail.<type>.body`
 * (`config/texts/mail.yaml`; an admin's edit is a text of the owner `system`). The ten fields of the page
 * `tpfwb-mail-config` that held them go, with their links to the page type `mail_config` and their texts. The four sender
 * properties stay.
 *
 * `down()` brings the fields and links back, without texts: the mail reads its texts from the catalogue either way.
 */
final class Version20261210100452 extends AbstractMigration
{
    private const PAGE_KEYWORD = 'tpfwb-mail-config';
    private const PAGE_TYPE = 'mail_config';

    /**
     * The fields with their field type and editor title, as they were before this migration.
     *
     * @var array<string, array{type: string, title: string}>
     */
    private const FIELDS = [
        'mail_2fa_subject' => ['type' => 'text', 'title' => '2FA: Subject'],
        'mail_2fa_body' => ['type' => 'textarea', 'title' => '2FA: Body'],
        'mail_confirm_subject' => ['type' => 'text', 'title' => 'Confirmation: Subject'],
        'mail_confirm_body' => ['type' => 'textarea', 'title' => 'Confirmation: Body'],
        'mail_welcome_subject' => ['type' => 'text', 'title' => 'Welcome: Subject'],
        'mail_welcome_body' => ['type' => 'textarea', 'title' => 'Welcome: Body'],
        'mail_recovery_subject' => ['type' => 'text', 'title' => 'Recovery: Subject'],
        'mail_recovery_body' => ['type' => 'textarea', 'title' => 'Recovery: Body'],
        'mail_password_changed_subject' => ['type' => 'text', 'title' => 'Password Changed: Subject'],
        'mail_password_changed_body' => ['type' => 'textarea', 'title' => 'Password Changed: Body'],
    ];

    public function getDescription(): string
    {
        return 'Text store part 3: the mail subject and body fields of tpfwb-mail-config go; the mails read system texts';
    }

    public function up(Schema $schema): void
    {
        $names = array_keys(self::FIELDS);
        $in = implode(', ', array_fill(0, count($names), '?'));

        $this->addSql(
            "DELETE t FROM texts t INNER JOIN pages p ON p.id = t.owner_id AND p.keyword = ? "
            . "WHERE t.owner_kind = 'page' AND t.text_key IN ({$in})",
            [self::PAGE_KEYWORD, ...$names],
        );
        $this->addSql(
            "DELETE pp FROM page_properties pp INNER JOIN fields f ON f.id = pp.id_fields WHERE f.name IN ({$in}) AND f.id_plugins IS NULL",
            $names,
        );
        $this->addSql(
            "DELETE r FROM rel_fields_page_types r INNER JOIN fields f ON f.id = r.id_fields WHERE f.name IN ({$in}) AND f.id_plugins IS NULL",
            $names,
        );
        $this->addSql(
            "DELETE r FROM rel_fields_styles r INNER JOIN fields f ON f.id = r.id_fields WHERE f.name IN ({$in}) AND f.id_plugins IS NULL",
            $names,
        );
        $this->addSql("DELETE FROM fields WHERE name IN ({$in}) AND id_plugins IS NULL", $names);
    }

    public function down(Schema $schema): void
    {
        foreach (self::FIELDS as $name => $field) {
            $this->addSql(
                'INSERT INTO fields (name, id_field_types, translatable) SELECT ?, ft.id, 1 FROM field_types ft '
                . 'WHERE ft.name = ? AND NOT EXISTS (SELECT 1 FROM fields x WHERE x.name = ?) LIMIT 1',
                [$name, $field['type'], $name],
            );
            $this->addSql(
                'INSERT IGNORE INTO rel_fields_page_types (id_page_types, id_fields, title, help) '
                . "SELECT pt.id, f.id, ?, '' FROM page_types pt INNER JOIN fields f ON f.name = ? WHERE pt.name = ?",
                [$field['title'], $name, self::PAGE_TYPE],
            );
        }
    }
}

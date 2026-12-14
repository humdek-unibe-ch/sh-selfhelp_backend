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
 * Text store, part 3 (task `2026-12-04-text-store`): the mobile app texts are system texts.
 *
 * The nine texts of the update screens are the system texts `mobile.update_required.*` / `mobile.update_available.*`
 * (`config/texts/mobile.yaml`; an admin's edit is a text of the owner `system`). The settings page `tpfwb-mobile-config`
 * and its page type `mobile_config` stay, without fields: like `tpfwb-mail-config`, the configuration editor shows the
 * `mobile.update_*` system texts in place on it. The page's texts go, and the nine fields with their links and
 * property rows.
 *
 * `down()` brings the fields and links back, without texts (the page type and the page are kept when they exist).
 */
final class Version20261210101012 extends AbstractMigration
{
    private const PAGE_KEYWORD = 'tpfwb-mobile-config';
    private const PAGE_TYPE = 'mobile_config';

    /**
     * The fields with their field type and editor title, as they were before this migration.
     *
     * @var array<string, array{type: string, title: string}>
     */
    private const FIELDS = [
        'mobile_update_required_title' => ['type' => 'text', 'title' => 'Update required: Title'],
        'mobile_update_required_text' => ['type' => 'textarea', 'title' => 'Update required: Message'],
        'mobile_update_required_checking' => ['type' => 'text', 'title' => 'Update required: Checking'],
        'mobile_update_required_store_button' => ['type' => 'text', 'title' => 'Update required: Store button'],
        'mobile_update_required_try_again_button' => ['type' => 'text', 'title' => 'Update required: Try again button'],
        'mobile_update_available_title' => ['type' => 'text', 'title' => 'Update available: Title'],
        'mobile_update_available_text' => ['type' => 'textarea', 'title' => 'Update available: Message'],
        'mobile_update_available_store_button' => ['type' => 'text', 'title' => 'Update available: Store button'],
        'mobile_update_available_dismiss_button' => ['type' => 'text', 'title' => 'Update available: Dismiss button'],
    ];

    public function getDescription(): string
    {
        return 'Text store part 3: the page tpfwb-mobile-config and its page type stay without fields; the app texts are system texts';
    }

    public function up(Schema $schema): void
    {
        $names = array_keys(self::FIELDS);
        $in = implode(', ', array_fill(0, count($names), '?'));

        $this->addSql(
            "DELETE t FROM texts t INNER JOIN pages p ON p.id = t.owner_id AND p.keyword = ? WHERE t.owner_kind = 'page'",
            [self::PAGE_KEYWORD],
        );
        $this->addSql(
            "DELETE r FROM rel_fields_page_types r INNER JOIN fields f ON f.id = r.id_fields WHERE f.name IN ({$in}) AND f.id_plugins IS NULL",
            $names,
        );
        $this->addSql(
            "DELETE pp FROM page_properties pp INNER JOIN fields f ON f.id = pp.id_fields WHERE f.name IN ({$in}) AND f.id_plugins IS NULL",
            $names,
        );
        $this->addSql("DELETE FROM fields WHERE name IN ({$in}) AND id_plugins IS NULL", $names);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "INSERT INTO page_types (name, kind) SELECT ?, 'settings' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM page_types WHERE name = ?)",
            [self::PAGE_TYPE, self::PAGE_TYPE],
        );
        $this->addSql(
            'INSERT INTO pages (keyword, url, id_parent_page, is_headless, id_page_types, id_page_access_types, is_open_access) '
            . "SELECT ?, NULL, NULL, 0, pt.id, (SELECT id FROM lookups WHERE type_code = 'pageAccessTypes' AND lookup_code = 'mobile_and_web' LIMIT 1), 0 "
            . 'FROM page_types pt WHERE pt.name = ? AND NOT EXISTS (SELECT 1 FROM pages WHERE keyword = ?)',
            [self::PAGE_KEYWORD, self::PAGE_TYPE, self::PAGE_KEYWORD],
        );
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

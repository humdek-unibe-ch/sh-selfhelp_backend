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
 * Mobile app texts page (`tpfwb-mobile-config`) plus the public client-version route.
 *
 * Seeds page type `mobile_config`, page `tpfwb-mobile-config`, nine translatable fields
 * with titles/help, and the public `client_version_get` route.
 *
 * It once also seeded the English texts of the nine fields. Those are system texts now
 * (`config/texts/mobile.yaml`), so a fresh install no longer seeds them here, and a later
 * migration deletes the page, its fields and its page type.
 */
final class Version20261203142125 extends AbstractMigration
{
    private const PAGE_KEYWORD = 'tpfwb-mobile-config';
    private const PAGE_TYPE = 'mobile_config';

    /**
     * The fields with their editor title and help, as they were when this migration was written.
     *
     * @var array<string, array{title: string, help: string}>
     */
    private const FIELD_METADATA = [
        'mobile_update_required_title' => [
            'title' => 'Update required: Title',
            'help' => 'Title of the blocking update screen when the installed app is below the minimum.',
        ],
        'mobile_update_required_text' => [
            'title' => 'Update required: Message',
            'help' => 'Body text of the blocking update screen.',
        ],
        'mobile_update_required_checking' => [
            'title' => 'Update required: Checking',
            'help' => 'Status line shown while the app checks for an update.',
        ],
        'mobile_update_required_store_button' => [
            'title' => 'Update required: Store button',
            'help' => 'Label of the button that opens the app store.',
        ],
        'mobile_update_required_try_again_button' => [
            'title' => 'Update required: Try again button',
            'help' => 'Label of the button that retries the version check.',
        ],
        'mobile_update_available_title' => [
            'title' => 'Update available: Title',
            'help' => 'Title of the non-blocking update hint when a newer release is recommended.',
        ],
        'mobile_update_available_text' => [
            'title' => 'Update available: Message',
            'help' => 'Body text of the non-blocking update hint.',
        ],
        'mobile_update_available_store_button' => [
            'title' => 'Update available: Store button',
            'help' => 'Label of the button that opens the app store from the hint.',
        ],
        'mobile_update_available_dismiss_button' => [
            'title' => 'Update available: Dismiss button',
            'help' => 'Label of the button that dismisses the hint for this session.',
        ],
    ];

    public function getDescription(): string
    {
        return 'Seed tpfwb-mobile-config (mobile app texts) and the public client-version route.';
    }

    public function up(Schema $schema): void
    {
        $this->seedPageType();
        $this->seedPage();
        $this->seedFields();
        $this->seedPageTypeFieldLinks();
        $this->seedRoute();
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM api_routes WHERE route_name = 'client_version_get' AND version = 'v1'");

        $pageKeyword = self::PAGE_KEYWORD;
        $pageType = self::PAGE_TYPE;
        $fieldList = "'" . implode("','", array_keys(self::FIELD_METADATA)) . "'";

        $this->addSql("
            DELETE FROM pages_fields_translation
            WHERE id_pages = (SELECT id FROM pages WHERE keyword = '{$pageKeyword}' LIMIT 1)
              AND id_fields IN (SELECT id FROM fields WHERE name IN ({$fieldList}))
        ");

        $this->addSql("
            DELETE FROM rel_fields_page_types
            WHERE id_page_types = (SELECT id FROM page_types WHERE name = '{$pageType}' LIMIT 1)
              AND id_fields IN (SELECT id FROM fields WHERE name IN ({$fieldList}))
        ");

        $this->addSql("DELETE FROM pages WHERE keyword = '{$pageKeyword}'");
        $this->addSql("DELETE FROM fields WHERE name IN ({$fieldList})");
        $this->addSql("DELETE FROM page_types WHERE name = '{$pageType}'");
    }

    private function seedPageType(): void
    {
        $name = self::PAGE_TYPE;
        $this->addSql("INSERT IGNORE INTO page_types (name) VALUES ('{$name}')");
    }

    private function seedPage(): void
    {
        $keyword = self::PAGE_KEYWORD;
        $pageType = self::PAGE_TYPE;

        $this->addSql("
            INSERT IGNORE INTO pages (
                `keyword`,
                `url`,
                `id_parent_page`,
                `is_headless`,
                `id_page_types`,
                `id_page_access_types`,
                `is_open_access`,
                `is_system`
            ) VALUES (
                '{$keyword}',
                NULL,
                NULL,
                0,
                (SELECT id FROM page_types WHERE name = '{$pageType}' LIMIT 1),
                (SELECT id FROM lookups WHERE type_code = 'pageAccessTypes' AND lookup_code = 'mobile_and_web' LIMIT 1),
                0,
                0
            )
        ");
    }

    private function seedFields(): void
    {
        $this->addSql("
            INSERT IGNORE INTO fields (name, id_field_types, display) VALUES
            ('mobile_update_required_title', (SELECT id FROM field_types WHERE name = 'text' LIMIT 1), 1),
            ('mobile_update_required_checking', (SELECT id FROM field_types WHERE name = 'text' LIMIT 1), 1),
            ('mobile_update_required_store_button', (SELECT id FROM field_types WHERE name = 'text' LIMIT 1), 1),
            ('mobile_update_required_try_again_button', (SELECT id FROM field_types WHERE name = 'text' LIMIT 1), 1),
            ('mobile_update_available_title', (SELECT id FROM field_types WHERE name = 'text' LIMIT 1), 1),
            ('mobile_update_available_store_button', (SELECT id FROM field_types WHERE name = 'text' LIMIT 1), 1),
            ('mobile_update_available_dismiss_button', (SELECT id FROM field_types WHERE name = 'text' LIMIT 1), 1),
            ('mobile_update_required_text', (SELECT id FROM field_types WHERE name = 'textarea' LIMIT 1), 1),
            ('mobile_update_available_text', (SELECT id FROM field_types WHERE name = 'textarea' LIMIT 1), 1)
        ");
    }

    private function seedPageTypeFieldLinks(): void
    {
        $pageType = self::PAGE_TYPE;

        foreach (self::FIELD_METADATA as $fieldName => $meta) {
            $title = $this->escape($meta['title']);
            $help = $this->escape($meta['help']);

            $this->addSql("
                INSERT IGNORE INTO rel_fields_page_types (id_page_types, id_fields, title, help)
                VALUES (
                    (SELECT id FROM page_types WHERE name = '{$pageType}' LIMIT 1),
                    (SELECT id FROM fields WHERE name = '{$fieldName}' LIMIT 1),
                    '{$title}',
                    '{$help}'
                )
            ");
        }
    }

    private function seedRoute(): void
    {
        $this->addSql(
            'INSERT INTO api_routes (route_name, version, path, controller, methods, is_public) VALUES (?, ?, ?, ?, ?, 1)',
            ['client_version_get', 'v1', '/client-version', 'App\\Controller\\Api\\V1\\Frontend\\ClientVersionController::get', 'GET'],
        );
    }

    private function escape(string $value): string
    {
        return str_replace(
            ['\\', "'"],
            ['\\\\', "''"],
            $value,
        );
    }
}

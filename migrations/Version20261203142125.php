<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Service\System\MobileAppTextDefaults;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mobile app texts page (`sh-mobile-config`) plus the public client-version route.
 *
 * Seeds page type `mobile_config`, page `sh-mobile-config`, nine translatable fields
 * with titles/help and English defaults in the effective default language, and the
 * public `client_version_get` route.
 */
final class Version20261203142125 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Seed sh-mobile-config (mobile app texts) and the public client-version route.';
    }

    public function up(Schema $schema): void
    {
        $this->seedPageType();
        $this->seedPage();
        $this->seedFields();
        $this->seedPageTypeFieldLinks();
        $this->seedDefaultTexts();
        $this->seedRoute();
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM api_routes WHERE route_name = 'client_version_get' AND version = 'v1'");

        $pageKeyword = MobileAppTextDefaults::PAGE_KEYWORD;
        $pageType = MobileAppTextDefaults::PAGE_TYPE;
        $fieldList = "'" . implode("','", MobileAppTextDefaults::fieldNames()) . "'";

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
        $name = MobileAppTextDefaults::PAGE_TYPE;
        $this->addSql("INSERT IGNORE INTO page_types (name) VALUES ('{$name}')");
    }

    private function seedPage(): void
    {
        $keyword = MobileAppTextDefaults::PAGE_KEYWORD;
        $pageType = MobileAppTextDefaults::PAGE_TYPE;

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
        $pageType = MobileAppTextDefaults::PAGE_TYPE;

        foreach (MobileAppTextDefaults::FIELD_METADATA as $fieldName => $meta) {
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

    private function seedDefaultTexts(): void
    {
        $keyword = MobileAppTextDefaults::PAGE_KEYWORD;

        foreach (MobileAppTextDefaults::FIELD_KEYS as $fieldName => $payloadKey) {
            $content = $this->escape(MobileAppTextDefaults::TEXTS[$payloadKey]);
            // Store under the CMS default language (never language id 1), same lookup as the deleted preferences seed.
            $this->addSql("
                INSERT IGNORE INTO pages_fields_translation (id_pages, id_fields, id_languages, content)
                SELECT p.id, f.id, COALESCE(configured.id, (SELECT MIN(id) FROM languages WHERE id > 1)), '{$content}'
                FROM pages p
                JOIN fields f ON f.name = '{$fieldName}'
                LEFT JOIN fields setting ON setting.name = 'default_language_id'
                LEFT JOIN pages prefs ON prefs.keyword = 'sh-cms-preferences'
                LEFT JOIN pages_fields_translation pref
                  ON pref.id_pages = prefs.id AND pref.id_fields = setting.id AND pref.id_languages = 1
                LEFT JOIN languages configured ON configured.id = CAST(NULLIF(pref.content, '') AS UNSIGNED) AND configured.id > 1
                WHERE p.keyword = '{$keyword}'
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

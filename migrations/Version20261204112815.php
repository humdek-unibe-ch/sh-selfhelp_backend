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
 * Page types get a closed `kind` (content / system / settings); `pages.is_system` and
 * dead `rel_fields_pages` go; unused types and orphan page fields are removed; field
 * `global_values` is seeded; `get_user_acl` derives `is_system` / `is_settings` from kind (F35).
 *
 * Unrelated surveys index/comment drift from make:migration was removed.
 */
final class Version20261204112815 extends AbstractMigration
{
    /** @var list<string> */
    private const UNUSED_TYPE_NAMES = [
        'intern',
        'maintenance',
        'emails',
        'sh_global_css',
        'sh_security_questions',
    ];

    /** @var list<string> */
    private const SETTINGS_TYPE_NAMES = [
        'global_values',
        'global_css',
        'cms_preferences',
        'mail_config',
        'mobile_config',
    ];

    /** @var list<string> */
    private const ORPHAN_FIELD_NAMES = [
        'maintenance',
        'maintenance_date',
        'maintenance_time',
    ];

    public function getDescription(): string
    {
        return 'Page type kinds (content/system/settings); drop pages.is_system and rel_fields_pages; seed global_values (F35).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE rel_fields_pages DROP FOREIGN KEY `fk_rel_fields_pages_id_fields`');
        $this->addSql('ALTER TABLE rel_fields_pages DROP FOREIGN KEY `fk_rel_fields_pages_id_pages`');
        $this->addSql('DROP TABLE rel_fields_pages');

        // Default so existing rows get a value; kind is set by name below.
        $this->addSql("ALTER TABLE page_types ADD kind VARCHAR(20) DEFAULT 'content' NOT NULL");
        $this->addSql('ALTER TABLE pages DROP is_system');

        $unusedList = "'" . implode("','", self::UNUSED_TYPE_NAMES) . "'";
        $this->abortIf(
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM pages p
                 JOIN page_types pt ON pt.id = p.id_page_types
                 WHERE pt.name IN ({$unusedList})",
            ) > 0,
            'Cannot remove unused page types: at least one page still uses intern, maintenance, emails, sh_global_css or sh_security_questions.',
        );

        $this->addSql("UPDATE page_types SET name = 'content', kind = 'content' WHERE name = 'experiment'");
        $this->addSql("UPDATE page_types SET name = 'system', kind = 'system' WHERE name = 'core'");
        $this->addSql("UPDATE page_types SET kind = 'content' WHERE name = 'content'");
        $this->addSql("UPDATE page_types SET kind = 'system' WHERE name = 'system'");
        $settingsList = "'" . implode("','", self::SETTINGS_TYPE_NAMES) . "'";
        $this->addSql("UPDATE page_types SET kind = 'settings' WHERE name IN ({$settingsList})");

        $this->addSql("
            DELETE FROM rel_fields_page_types
            WHERE id_page_types IN (SELECT id FROM page_types WHERE name IN ({$unusedList}))
        ");
        $this->addSql("DELETE FROM page_types WHERE name IN ({$unusedList})");

        $this->addSql("
            INSERT IGNORE INTO fields (name, id_field_types, display)
            SELECT 'global_values', ft.id, 1
            FROM field_types ft
            WHERE ft.name = 'json'
            LIMIT 1
        ");
        $help = $this->escape(
            'JSON object of name: value pairs. Each key is available as {{globals.name}} on pages.',
        );
        $this->addSql("
            INSERT IGNORE INTO rel_fields_page_types (id_page_types, id_fields, title, help)
            SELECT pt.id, f.id, 'Global values', '{$help}'
            FROM page_types pt
            JOIN fields f ON f.name = 'global_values'
            WHERE pt.name = 'global_values'
        ");

        // F478: translations whose field the page's type does not own.
        $this->addSql("
            DELETE pft FROM pages_fields_translation pft
            JOIN pages p ON p.id = pft.id_pages
            LEFT JOIN rel_fields_page_types r
              ON r.id_fields = pft.id_fields AND r.id_page_types = p.id_page_types
            WHERE r.id_fields IS NULL
        ");

        // Fields that now belong to nothing (expected: maintenance*).
        $this->addSql("
            DELETE f FROM fields f
            WHERE f.name IN ('" . implode("','", self::ORPHAN_FIELD_NAMES) . "')
              AND NOT EXISTS (SELECT 1 FROM rel_fields_page_types r WHERE r.id_fields = f.id)
              AND NOT EXISTS (SELECT 1 FROM rel_fields_styles r WHERE r.id_fields = f.id)
              AND NOT EXISTS (SELECT 1 FROM pages_fields_translation t WHERE t.id_fields = f.id)
              AND NOT EXISTS (SELECT 1 FROM sections_fields_translation t WHERE t.id_fields = f.id)
        ");

        $this->replaceGetUserAclProcedure(withKind: true);

        $this->addSql('ALTER TABLE page_types ALTER kind DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pages ADD is_system TINYINT DEFAULT 0');
        $this->addSql("
            UPDATE pages p
            JOIN page_types pt ON pt.id = p.id_page_types
            SET p.is_system = CASE WHEN pt.kind = 'system' THEN 1 ELSE 0 END
        ");

        $this->addSql("UPDATE page_types SET name = 'experiment' WHERE name = 'content'");
        $this->addSql("UPDATE page_types SET name = 'core' WHERE name = 'system'");

        $this->restoreUnusedTypesAndFields();

        $this->addSql("
            DELETE FROM rel_fields_page_types
            WHERE id_page_types = (SELECT id FROM page_types WHERE name = 'global_values' LIMIT 1)
              AND id_fields = (SELECT id FROM fields WHERE name = 'global_values' LIMIT 1)
        ");
        $this->addSql("DELETE FROM fields WHERE name = 'global_values'");

        $this->replaceGetUserAclProcedure(withKind: false);

        $this->addSql('ALTER TABLE page_types DROP kind');

        $this->addSql('CREATE TABLE rel_fields_pages (
            id_pages INT NOT NULL,
            id_fields INT NOT NULL,
            default_value LONGTEXT DEFAULT NULL,
            help LONGTEXT DEFAULT NULL,
            INDEX idx_rel_fields_pages_id_fields (id_fields),
            INDEX IDX_BED6CA6BCEF1A445 (id_pages),
            PRIMARY KEY (id_pages, id_fields)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE rel_fields_pages ADD CONSTRAINT `fk_rel_fields_pages_id_fields` FOREIGN KEY (id_fields) REFERENCES fields (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE rel_fields_pages ADD CONSTRAINT `fk_rel_fields_pages_id_pages` FOREIGN KEY (id_pages) REFERENCES pages (id) ON DELETE CASCADE');
    }

    /**
     * Recreate `get_user_acl`. With `$withKind` the procedure joins `page_types` and
     * derives `is_system` / `is_settings` from kind; otherwise it reads `pages.is_system`
     * as in Version20261128064938 (live-only filters).
     */
    private function replaceGetUserAclProcedure(bool $withKind): void
    {
        $this->addSql('DROP PROCEDURE IF EXISTS get_user_acl');

        if ($withKind) {
            $this->addSql(<<<'SQL'
                CREATE PROCEDURE get_user_acl(
                    IN param_user_id INT,
                    IN param_page_id INT
                )
                BEGIN
                    SELECT
                        param_user_id AS id_users,
                        id_pages,
                        MAX(acl_select) AS acl_select,
                        keyword,
                        url,
                        id_parent_page,
                        is_headless,
                        id_page_types,
                        id_page_access_types,
                        is_system,
                        is_settings
                    FROM (
                        SELECT
                            ug.id_users,
                            acl.id_pages,
                            acl.acl_select,
                            p.keyword,
                            p.url,
                            p.id_parent_page,
                            p.is_headless,
                            p.id_page_types,
                            p.id_page_access_types,
                            CASE WHEN pt.kind = 'system' THEN 1 ELSE 0 END AS is_system,
                            CASE WHEN pt.kind = 'settings' THEN 1 ELSE 0 END AS is_settings
                        FROM rel_groups_users ug
                        JOIN users u             ON ug.id_users   = u.id
                        JOIN `groups` g          ON g.id          = ug.id_groups
                        JOIN page_acl_groups acl ON acl.id_groups = ug.id_groups
                        JOIN pages p             ON p.id          = acl.id_pages
                        JOIN page_types pt       ON pt.id         = p.id_page_types
                        WHERE ug.id_users = param_user_id
                          AND (param_page_id = -1 OR acl.id_pages = param_page_id)
                          AND g.deleted_at IS NULL
                          AND p.deleted_at IS NULL

                        UNION ALL

                        SELECT
                            param_user_id AS id_users,
                            p.id          AS id_pages,
                            1             AS acl_select,
                            p.keyword,
                            p.url,
                            p.id_parent_page,
                            p.is_headless,
                            p.id_page_types,
                            p.id_page_access_types,
                            CASE WHEN pt.kind = 'system' THEN 1 ELSE 0 END AS is_system,
                            CASE WHEN pt.kind = 'settings' THEN 1 ELSE 0 END AS is_settings
                        FROM pages p
                        JOIN page_types pt ON pt.id = p.id_page_types
                        WHERE p.is_open_access = 1
                          AND (param_page_id = -1 OR p.id = param_page_id)
                          AND p.deleted_at IS NULL
                    ) AS combined_acl
                    GROUP BY
                        id_pages,
                        keyword,
                        url,
                        id_parent_page,
                        is_headless,
                        id_page_types,
                        is_system,
                        is_settings,
                        id_page_access_types;
                END
                SQL);

            return;
        }

        $this->addSql(<<<'SQL'
            CREATE PROCEDURE get_user_acl(
                IN param_user_id INT,
                IN param_page_id INT
            )
            BEGIN
                SELECT
                    param_user_id AS id_users,
                    id_pages,
                    MAX(acl_select) AS acl_select,
                    keyword,
                    url,
                    id_parent_page,
                    is_headless,
                    id_page_types,
                    id_page_access_types,
                    is_system
                FROM (
                    SELECT
                        ug.id_users,
                        acl.id_pages,
                        acl.acl_select,
                        p.keyword,
                        p.url,
                        p.id_parent_page,
                        p.is_headless,
                        p.id_page_types,
                        p.id_page_access_types,
                        p.is_system
                    FROM rel_groups_users ug
                    JOIN users u             ON ug.id_users   = u.id
                    JOIN `groups` g          ON g.id          = ug.id_groups
                    JOIN page_acl_groups acl ON acl.id_groups = ug.id_groups
                    JOIN pages p             ON p.id          = acl.id_pages
                    WHERE ug.id_users = param_user_id
                      AND (param_page_id = -1 OR acl.id_pages = param_page_id)
                      AND g.deleted_at IS NULL
                      AND p.deleted_at IS NULL

                    UNION ALL

                    SELECT
                        param_user_id AS id_users,
                        p.id          AS id_pages,
                        1             AS acl_select,
                        p.keyword,
                        p.url,
                        p.id_parent_page,
                        p.is_headless,
                        p.id_page_types,
                        p.id_page_access_types,
                        p.is_system
                    FROM pages p
                    WHERE p.is_open_access = 1
                      AND (param_page_id = -1 OR p.id = param_page_id)
                      AND p.deleted_at IS NULL
                ) AS combined_acl
                GROUP BY
                    id_pages,
                    keyword,
                    url,
                    id_parent_page,
                    is_headless,
                    id_page_types,
                    is_system,
                    id_page_access_types;
            END
            SQL);
    }

    private function restoreUnusedTypesAndFields(): void
    {
        foreach (self::ORPHAN_FIELD_NAMES as $name) {
            $type = $name === 'maintenance' ? 'textarea' : 'text';
            $this->addSql("
                INSERT IGNORE INTO fields (name, id_field_types, display)
                SELECT '{$name}', ft.id, 1
                FROM field_types ft
                WHERE ft.name = '{$type}'
                LIMIT 1
            ");
        }

        // kind still exists until the end of down(); give a placeholder so NOT NULL holds.
        $this->addSql("INSERT IGNORE INTO page_types (name, kind) VALUES
            ('intern', 'content'),
            ('maintenance', 'content'),
            ('emails', 'content'),
            ('sh_global_css', 'content'),
            ('sh_security_questions', 'content')
        ");

        $links = [
            'intern' => ['title', 'description'],
            'maintenance' => ['title', 'maintenance', 'maintenance_date', 'maintenance_time'],
            'emails' => ['title'],
            'sh_global_css' => ['title', 'custom_css'],
            'sh_security_questions' => ['title'],
        ];
        foreach ($links as $typeName => $fields) {
            foreach ($fields as $fieldName) {
                $this->addSql("
                    INSERT IGNORE INTO rel_fields_page_types (id_page_types, id_fields, title, help)
                    SELECT pt.id, f.id, NULL, NULL
                    FROM page_types pt
                    JOIN fields f ON f.name = '{$fieldName}'
                    WHERE pt.name = '{$typeName}'
                ");
            }
        }
    }

    private function escape(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "''"], $value);
    }
}

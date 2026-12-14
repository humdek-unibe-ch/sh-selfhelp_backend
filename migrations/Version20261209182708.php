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
 * Text store, part 2 (task `2026-12-04-text-store`): the other owners of texts move to `texts`.
 *
 * - Menu items: `navigation_menu_item_translations` becomes owner `navigation_item` (keys `label`, `description`,
 *   `aria_label`); the stored `navigation_menu_items.label` fills the label in the effective default language where the
 *   item has no label in any language, then the column goes.
 * - Navigation settings: `navigation_settings.logo_alt` becomes owner `navigation_settings`, id 0, key `logo_alt`, in
 *   the effective default language.
 * - Assets: `assets.alt` becomes owner `asset`, key `alt`, in the effective default language.
 * - Actions: `action_translations` becomes owner `action`, the same keys.
 * - Global values: the JSON object per language in the field `global_values` of the page `tpfwb-global-values` becomes
 *   owner `global`, id 0, one key per variable name (a name that is no variable name is left out); the field goes.
 * - Routes: the global texts, the history of the menus and of the navigation settings, and the export and import of
 *   action bundles (`admin_actions_export` needs `admin.action.read`, `admin_actions_import` `admin.action.create`).
 *
 * The effective default language is the CMS setting `default_language_id` when it names a language, else the lowest
 * language id. Every earlier migration still writes the old tables and columns, so the rows are copied, not edited in
 * place (decision D5 of the task's review). `down()` brings the tables and columns back and copies the texts back.
 */
final class Version20261209182708 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const ROUTE_CONTROLLER_PREFIX = 'App\\Controller\\Api\\V1\\';

    /**
     * The two text permissions (rule 4.13: `update` implies `read`); the superuser role holds them.
     *
     * @var array<string, string>
     */
    private const PERMISSIONS = [
        'admin.text.read' => 'Read global values and system texts, list and export their translations',
        'admin.text.update' => 'Edit global values and system texts, save and import their translations',
    ];

    /**
     * Name, path, controller (below `App\Controller\Api\V1\`), HTTP method, path requirements, the permissions of
     * which any one passes the route.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: list<string>}>
     */
    private const ROUTES = [
        ['admin_texts_global_get', '/admin/texts/global', 'Admin\AdminGlobalTextController::getGlobalTexts', 'GET', null, ['admin.text.read']],
        ['admin_texts_global_save', '/admin/texts/global', 'Admin\AdminGlobalTextController::saveGlobalTexts', 'PUT', null, ['admin.text.update']],
        ['admin_texts_global_history', '/admin/texts/global/history', 'Admin\AdminGlobalTextController::getGlobalTextsHistory', 'GET', null, ['admin.text.read']],
        ['admin_navigation_menu_history', '/admin/navigation/menus/{menu_key}/history', 'Admin\AdminNavigationController::getMenuHistory', 'GET', null, ['admin.navigation.read']],
        ['admin_navigation_settings_history', '/admin/navigation/settings/history', 'Admin\AdminNavigationController::getSettingsHistory', 'GET', null, ['admin.navigation.read']],
        ['admin_actions_export', '/admin/actions/export', 'Admin\AdminActionController::exportActions', 'GET', null, ['admin.action.read']],
        ['admin_actions_import', '/admin/actions/import', 'Admin\AdminActionController::importActions', 'POST', null, ['admin.action.create']],
    ];

    /**
     * Where the texts of the structured properties of part 2 are (`fields.config.text_keys`, read by `StructureTexts`).
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private const TEXT_KEYS = [
        'fields_map' => [['items' => '[*]', 'id' => '.', 'texts' => ['label']]],
        'list_controls' => [['items' => '[*]', 'id' => 'id', 'texts' => ['label'], 'children' => [['items' => 'options[*]', 'id' => 'value', 'texts' => ['label'], 'segment' => 'option']]]],
        'quick_actions' => [['items' => '[*]', 'id' => 'id', 'texts' => ['label', 'confirm']]],
        'slider_marks_values' => [['items' => '[*]', 'id' => 'value', 'texts' => ['label']]],
        'range_slider_marks_values' => [['items' => '[*]', 'id' => 'value', 'texts' => ['label']]],
        'data_config' => [['items' => '[*]', 'id' => 'scope', 'texts' => [], 'children' => [['items' => 'fields[*]', 'id' => 'field_holder', 'texts' => ['not_found_text'], 'segment' => 'fields', 'named' => true]]]],
    ];

    /**
     * The rights of the Translations routes (decided 2026-12-09, "Any owner's right opens it"): any one of these
     * permissions passes the route. Read routes: every owner's read right and the language admin's; write routes: every
     * owner's update right. `TranslationRouteRightsTest` keeps them equal to `TranslationAccess`.
     */
    private const TRANSLATION_READ_RIGHTS = ['admin.action.read', 'admin.asset.read', 'admin.data.read', 'admin.language.read', 'admin.navigation.read', 'admin.page.read', 'admin.text.read'];
    private const TRANSLATION_UPDATE_RIGHTS = ['admin.action.update', 'admin.asset.update', 'admin.data.read', 'admin.navigation.update', 'admin.page.update', 'admin.text.update'];
    private const TRANSLATION_READ_ROUTES = ['admin_translations_entries_get', 'admin_translations_summary', 'admin_translations_unpublished', 'admin_translations_export', 'admin_translations_import_preview'];
    private const TRANSLATION_UPDATE_ROUTES = ['admin_translations_entries_save', 'admin_translations_import_apply'];
    /** The rights the write routes had before (restored by `down()`); the read routes had `admin.language.read`. */
    private const TRANSLATION_UPDATE_RIGHTS_BEFORE = ['admin.page.update', 'admin.action.update', 'admin.navigation.update', 'admin.data.read'];

    /** The editor examples of the two list fields, without the labels that are texts now. */
    private const PLACEHOLDERS = [
        'list_controls' => '[{"id":"status","type":"select","field":"section_1235"}]',
        'quick_actions' => '[{"id":"approve","set":{"section_1235":"approved"}}]',
    ];

    private const FIELDS_MAP_LABELS_HELP = 'Per-language labels keyed by field_key (e.g. {"section_230":"Name"}). The column order comes from Column mapping.';

    public function getDescription(): string
    {
        return 'Text store part 2: menu item, navigation settings, asset, action and global value texts move to texts';
    }

    public function up(Schema $schema): void
    {
        $this->setDefaultLanguage();

        // --- Menu items ----------------------------------------------------------------------------------------------
        foreach (['label', 'description', 'aria_label'] as $column) {
            $this->addSql(
                "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) "
                . "SELECT 'navigation_item', t.id_navigation_menu_items, '{$column}', t.id_languages, t.{$column}, UTC_TIMESTAMP() "
                . "FROM navigation_menu_item_translations t WHERE t.{$column} IS NOT NULL AND TRIM(t.{$column}) <> ''"
            );
        }
        $this->addSql(
            "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) "
            . "SELECT 'navigation_item', i.id, 'label', @text_store_default_language, i.label, UTC_TIMESTAMP() "
            . "FROM navigation_menu_items i WHERE i.label IS NOT NULL AND TRIM(i.label) <> '' "
            . "AND NOT EXISTS (SELECT 1 FROM texts x WHERE x.owner_kind = 'navigation_item' AND x.owner_id = i.id AND x.text_key = 'label')"
        );
        $this->addSql('DROP TABLE navigation_menu_item_translations');
        $this->addSql('ALTER TABLE navigation_menu_items DROP label');

        // --- Navigation settings -------------------------------------------------------------------------------------
        $this->addSql(
            "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) "
            . "SELECT 'navigation_settings', 0, 'logo_alt', @text_store_default_language, s.logo_alt, UTC_TIMESTAMP() "
            . "FROM navigation_settings s WHERE s.logo_alt IS NOT NULL AND TRIM(s.logo_alt) <> '' ORDER BY s.id LIMIT 1"
        );
        $this->addSql('ALTER TABLE navigation_settings DROP logo_alt');

        // --- Assets --------------------------------------------------------------------------------------------------
        $this->addSql(
            "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) "
            . "SELECT 'asset', a.id, 'alt', @text_store_default_language, a.alt, UTC_TIMESTAMP() "
            . "FROM assets a WHERE a.alt IS NOT NULL AND TRIM(a.alt) <> ''"
        );
        $this->addSql('ALTER TABLE assets DROP alt');

        // --- Actions -------------------------------------------------------------------------------------------------
        $this->addSql(
            "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) "
            . "SELECT 'action', t.id_actions, t.translation_key, t.id_languages, t.content, UTC_TIMESTAMP() "
            . "FROM action_translations t WHERE CHAR_LENGTH(t.translation_key) <= 191 AND t.translation_key REGEXP '^[A-Za-z0-9._~%-]+$'"
        );
        $this->addSql('DROP TABLE action_translations');

        // --- Global values -------------------------------------------------------------------------------------------
        $this->addSql(<<<'SQL'
            INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at)
            SELECT 'global', 0, jt.name, t.id_languages,
                   JSON_UNQUOTE(JSON_EXTRACT(t.content, CONCAT('$."', jt.name, '"'))), UTC_TIMESTAMP()
            FROM texts t
            INNER JOIN pages p ON p.id = t.owner_id AND p.keyword = 'tpfwb-global-values'
            INNER JOIN JSON_TABLE(JSON_KEYS(IF(JSON_VALID(t.content), t.content, '{}')), '$[*]' COLUMNS (name VARCHAR(191) PATH '$')) jt
            WHERE t.owner_kind = 'page' AND t.text_key = 'global_values'
              AND REGEXP_LIKE(jt.name, '^[A-Za-z_][A-Za-z0-9_]{0,99}$', 'c')
              AND JSON_TYPE(JSON_EXTRACT(t.content, CONCAT('$."', jt.name, '"'))) IN ('STRING', 'INTEGER', 'DOUBLE', 'BOOLEAN')
              AND TRIM(JSON_UNQUOTE(JSON_EXTRACT(t.content, CONCAT('$."', jt.name, '"')))) <> ''
            SQL);
        $this->addSql("DELETE FROM texts WHERE owner_kind = 'page' AND text_key = 'global_values'");
        $this->addSql("DELETE rfpt FROM rel_fields_page_types rfpt INNER JOIN fields f ON f.id = rfpt.id_fields WHERE f.name = 'global_values' AND f.id_plugins IS NULL");
        $this->addSql("DELETE pp FROM page_properties pp INNER JOIN fields f ON f.id = pp.id_fields WHERE f.name = 'global_values' AND f.id_plugins IS NULL");
        $this->addSql("DELETE FROM fields WHERE name = 'global_values' AND id_plugins IS NULL");

        // --- Texts inside structured properties (part 2 kinds) ---------------------------------------------------------
        foreach (self::TEXT_KEYS as $name => $declarations) {
            $this->addSql(
                "UPDATE fields SET config = JSON_SET(COALESCE(config, JSON_OBJECT()), '$.text_keys', CAST(? AS JSON)) WHERE name = ? AND id_plugins IS NULL",
                [json_encode($declarations, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $name],
            );
        }
        foreach (self::PLACEHOLDERS as $name => $placeholder) {
            $this->addSql("UPDATE fields SET config = JSON_SET(config, '$.placeholder', ?) WHERE name = ? AND id_plugins IS NULL", [$placeholder, $name]);
        }
        // The slider marks are properties now (their labels are texts of the items); no install holds such texts yet
        $this->addSql("DELETE FROM texts WHERE owner_kind = 'section' AND text_key IN ('slider_marks_values', 'range_slider_marks_values')");
        $this->addSql("UPDATE fields SET translatable = 0 WHERE name IN ('slider_marks_values', 'range_slider_marks_values') AND id_plugins IS NULL");
        // The header labels of an entry table are texts of the items of `fields_map` (`fields_map.<field key>`)
        $this->addSql("DELETE FROM texts WHERE owner_kind = 'section' AND text_key = 'fields_map_labels'");
        $this->addSql("DELETE rfs FROM rel_fields_styles rfs INNER JOIN fields f ON f.id = rfs.id_fields WHERE f.name = 'fields_map_labels' AND f.id_plugins IS NULL");
        $this->addSql("DELETE FROM fields WHERE name = 'fields_map_labels' AND id_plugins IS NULL");

        // --- The text permissions and the routes -----------------------------------------------------------------------
        foreach (self::PERMISSIONS as $permission => $description) {
            $this->addSql('INSERT IGNORE INTO permissions (name, description) VALUES (?, ?)', [$permission, $description]);
            $this->addSql(
                'INSERT IGNORE INTO rel_permissions_roles (id_permissions, id_roles) '
                . 'SELECT p.id, r.id FROM permissions p CROSS JOIN roles r WHERE r.is_superuser = 1 AND p.name = ?',
                [$permission],
            );
        }
        $this->routeRights(self::TRANSLATION_READ_ROUTES, self::TRANSLATION_READ_RIGHTS);
        $this->routeRights(self::TRANSLATION_UPDATE_ROUTES, self::TRANSLATION_UPDATE_RIGHTS);
        foreach (self::ROUTES as [$name, $path, $controller, $method, $requirements, $permissions]) {
            $this->addSql('DELETE FROM api_routes WHERE route_name = ? AND version = ?', [$name, self::VERSION]);
            $this->addSql(
                'INSERT INTO api_routes (route_name, version, path, controller, methods, requirements, params, id_plugins) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)',
                [$name, self::VERSION, $path, self::ROUTE_CONTROLLER_PREFIX . $controller, $method, $requirements],
            );
            foreach ($permissions as $permission) {
                $this->addSql(
                    'INSERT IGNORE INTO rel_api_routes_permissions (id_api_routes, id_permissions) '
                    . 'SELECT ar.id, p.id FROM api_routes ar JOIN permissions p ON p.name = ? '
                    . 'WHERE ar.route_name = ? AND ar.version = ?',
                    [$permission, $name, self::VERSION],
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->setDefaultLanguage();

        // --- The routes and the text permissions ---------------------------------------------------------------------
        $this->routeRights(self::TRANSLATION_READ_ROUTES, ['admin.language.read']);
        $this->routeRights(self::TRANSLATION_UPDATE_ROUTES, self::TRANSLATION_UPDATE_RIGHTS_BEFORE);
        $routeNames = array_column(self::ROUTES, 0);
        $routePlaceholders = implode(',', array_fill(0, count($routeNames), '?'));
        $this->addSql(
            'DELETE rarp FROM rel_api_routes_permissions rarp INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . "WHERE ar.route_name IN ($routePlaceholders) AND ar.version = ?",
            [...$routeNames, self::VERSION],
        );
        $this->addSql("DELETE FROM api_routes WHERE route_name IN ($routePlaceholders) AND version = ?", [...$routeNames, self::VERSION]);
        foreach (array_keys(self::PERMISSIONS) as $permission) {
            $this->addSql(
                'DELETE rpr FROM rel_permissions_roles rpr INNER JOIN permissions p ON p.id = rpr.id_permissions WHERE p.name = ?',
                [$permission],
            );
            $this->addSql('DELETE FROM permissions WHERE name = ?', [$permission]);
        }
        // --- Texts inside structured properties (part 2 kinds) ---------------------------------------------------------
        $this->addSql(
            "INSERT INTO fields (name, id_field_types, translatable) SELECT 'fields_map_labels', ft.id, 1 FROM field_types ft WHERE ft.name = 'json' LIMIT 1"
        );
        $this->addSql(
            "INSERT INTO rel_fields_styles (id_styles, id_fields, default_value, help, disabled, hidden, title) "
            . "SELECT s.id, f.id, NULL, ?, 0, 0, 'Column header labels' FROM styles s INNER JOIN fields f ON f.name = 'fields_map_labels' WHERE s.name = 'entry-table'",
            [self::FIELDS_MAP_LABELS_HELP],
        );
        $this->addSql("UPDATE fields SET translatable = 1 WHERE name IN ('slider_marks_values', 'range_slider_marks_values') AND id_plugins IS NULL");
        foreach (array_keys(self::TEXT_KEYS) as $name) {
            $this->addSql("UPDATE fields SET config = JSON_REMOVE(config, '$.text_keys') WHERE name = ? AND JSON_CONTAINS_PATH(config, 'one', '$.text_keys')", [$name]);
        }
        $this->addSql(
            "DELETE FROM texts WHERE owner_kind = 'section' AND (text_key LIKE 'fields\_map.%' OR text_key LIKE 'list\_controls.%' OR text_key LIKE 'quick\_actions.%' "
            . "OR text_key LIKE 'slider\_marks\_values.%' OR text_key LIKE 'range\_slider\_marks\_values.%' OR text_key LIKE 'data\_config.%')"
        );

        // The revisions of the three journal kinds this task added go with them
        $this->addSql("DELETE FROM revisions WHERE kind IN ('navigation_settings', 'navigation_menu', 'global_values')");

        // --- Global values: one JSON object per language back into the field of the page ----------------------------
        $this->addSql(
            "INSERT INTO fields (name, id_field_types, translatable) "
            . "SELECT 'global_values', ft.id, 1 FROM field_types ft WHERE ft.name = 'json' LIMIT 1"
        );
        $this->addSql(
            "INSERT INTO rel_fields_page_types (id_page_types, id_fields, title, help) "
            . "SELECT pt.id, f.id, 'Global values', 'JSON object of name: value pairs. Each key is available as {{globals.name}} on pages.' "
            . "FROM fields f INNER JOIN page_types pt ON pt.name = 'global_values' WHERE f.name = 'global_values'"
        );
        $this->addSql(<<<'SQL'
            INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at)
            SELECT 'page', p.id, 'global_values', t.id_languages, JSON_OBJECTAGG(t.text_key, t.content), UTC_TIMESTAMP()
            FROM texts t INNER JOIN pages p ON p.keyword = 'tpfwb-global-values'
            WHERE t.owner_kind = 'global'
            GROUP BY p.id, t.id_languages
            SQL);
        $this->addSql("DELETE FROM texts WHERE owner_kind = 'global'");

        // --- Actions -------------------------------------------------------------------------------------------------
        $this->addSql(<<<'SQL'
            CREATE TABLE `action_translations` (
              `id` INT NOT NULL AUTO_INCREMENT,
              `id_actions` INT NOT NULL,
              `translation_key` VARCHAR(255) NOT NULL,
              `id_languages` INT NOT NULL,
              `content` LONGTEXT NOT NULL,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `uq_action_translations_action_key_language` (`id_actions`, `translation_key`, `id_languages`),
              KEY `idx_action_translations_translation_key` (`translation_key`),
              KEY `idx_action_translations_id_actions` (`id_actions`),
              KEY `idx_action_translations_id_languages` (`id_languages`),
              CONSTRAINT `fk_action_translations_id_actions` FOREIGN KEY (`id_actions`) REFERENCES `actions` (`id`) ON DELETE CASCADE,
              CONSTRAINT `fk_action_translations_id_languages` FOREIGN KEY (`id_languages`) REFERENCES `languages` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3
            SQL);
        $this->addSql(
            'INSERT INTO action_translations (id_actions, translation_key, id_languages, content) '
            . "SELECT t.owner_id, t.text_key, t.id_languages, t.content FROM texts t INNER JOIN actions a ON a.id = t.owner_id WHERE t.owner_kind = 'action'"
        );
        $this->addSql("DELETE FROM texts WHERE owner_kind = 'action'");

        // --- Assets --------------------------------------------------------------------------------------------------
        $this->addSql('ALTER TABLE assets ADD alt VARCHAR(500) DEFAULT NULL');
        $this->addSql(
            "UPDATE assets a INNER JOIN texts t ON t.owner_kind = 'asset' AND t.owner_id = a.id AND t.text_key = 'alt' "
            . 'AND t.id_languages = @text_store_default_language SET a.alt = LEFT(t.content, 500)'
        );
        $this->addSql("DELETE FROM texts WHERE owner_kind = 'asset'");

        // --- Navigation settings -------------------------------------------------------------------------------------
        $this->addSql('ALTER TABLE navigation_settings ADD logo_alt VARCHAR(255) DEFAULT NULL');
        $this->addSql(
            "UPDATE navigation_settings s INNER JOIN texts t ON t.owner_kind = 'navigation_settings' AND t.owner_id = 0 "
            . "AND t.text_key = 'logo_alt' AND t.id_languages = @text_store_default_language SET s.logo_alt = LEFT(t.content, 255)"
        );
        $this->addSql("DELETE FROM texts WHERE owner_kind = 'navigation_settings'");

        // --- Menu items ----------------------------------------------------------------------------------------------
        $this->addSql('ALTER TABLE navigation_menu_items ADD label VARCHAR(255) DEFAULT NULL');
        $this->addSql(
            "UPDATE navigation_menu_items i INNER JOIN texts t ON t.owner_kind = 'navigation_item' AND t.owner_id = i.id "
            . "AND t.text_key = 'label' AND t.id_languages = @text_store_default_language SET i.label = LEFT(t.content, 255)"
        );
        $this->addSql('CREATE TABLE navigation_menu_item_translations (id INT AUTO_INCREMENT NOT NULL, label VARCHAR(255) DEFAULT NULL, description VARCHAR(500) DEFAULT NULL, aria_label VARCHAR(255) DEFAULT NULL, id_navigation_menu_items INT NOT NULL, id_languages INT NOT NULL, INDEX idx_navigation_menu_item_translations_id_navigation_menu_items (id_navigation_menu_items), INDEX idx_navigation_menu_item_translations_id_languages (id_languages), UNIQUE INDEX uq_navigation_menu_item_translations_item_lang (id_navigation_menu_items, id_languages), PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->addSql('ALTER TABLE navigation_menu_item_translations ADD CONSTRAINT fk_navigation_menu_item_translations_id_navigation_menu_items FOREIGN KEY (id_navigation_menu_items) REFERENCES navigation_menu_items (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE navigation_menu_item_translations ADD CONSTRAINT fk_navigation_menu_item_translations_id_languages FOREIGN KEY (id_languages) REFERENCES languages (id) ON DELETE CASCADE');
        $this->addSql(<<<'SQL'
            INSERT INTO navigation_menu_item_translations (id_navigation_menu_items, id_languages, label, description, aria_label)
            SELECT t.owner_id, t.id_languages,
                   LEFT(MAX(CASE WHEN t.text_key = 'label' THEN t.content END), 255),
                   LEFT(MAX(CASE WHEN t.text_key = 'description' THEN t.content END), 500),
                   LEFT(MAX(CASE WHEN t.text_key = 'aria_label' THEN t.content END), 255)
            FROM texts t INNER JOIN navigation_menu_items i ON i.id = t.owner_id
            WHERE t.owner_kind = 'navigation_item'
            GROUP BY t.owner_id, t.id_languages
            SQL);
        $this->addSql("DELETE FROM texts WHERE owner_kind = 'navigation_item'");
    }

    /**
     * Replace the permissions of existing routes.
     *
     * @param list<string> $routes
     * @param list<string> $permissions
     */
    private function routeRights(array $routes, array $permissions): void
    {
        foreach ($routes as $route) {
            $this->addSql(
                'DELETE rarp FROM rel_api_routes_permissions rarp INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes WHERE ar.route_name = ? AND ar.version = ?',
                [$route, self::VERSION],
            );
            foreach ($permissions as $permission) {
                $this->addSql(
                    'INSERT IGNORE INTO rel_api_routes_permissions (id_api_routes, id_permissions) '
                    . 'SELECT ar.id, p.id FROM api_routes ar JOIN permissions p ON p.name = ? WHERE ar.route_name = ? AND ar.version = ?',
                    [$permission, $route, self::VERSION],
                );
            }
        }
    }

    /** `@text_store_default_language`: the CMS setting `default_language_id` when it names a language, else the lowest id. */
    private function setDefaultLanguage(): void
    {
        $this->addSql(<<<'SQL'
            SET @text_store_default_language = COALESCE(
                (SELECT l.id FROM page_properties pp
                 INNER JOIN pages p ON p.id = pp.id_pages AND p.keyword = 'tpfwb-cms-preferences'
                 INNER JOIN fields f ON f.id = pp.id_fields AND f.name = 'default_language_id'
                 INNER JOIN languages l ON pp.content REGEXP '^[0-9]+$' AND l.id = CAST(pp.content AS UNSIGNED)
                 LIMIT 1),
                (SELECT MIN(id) FROM languages)
            )
            SQL);
    }
}

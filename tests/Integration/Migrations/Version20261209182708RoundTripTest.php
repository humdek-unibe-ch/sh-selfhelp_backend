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
 * The text store, part 2 (task `2026-12-04-text-store`): the texts of menu items, the logo, assets, actions and the
 * global values move to `texts` (owners `navigation_item`, `navigation_settings`, `asset`, `action`, `global`), the old
 * tables and columns go, the structured properties of part 2 declare their texts, the field `fields_map_labels` goes,
 * and the text permissions, the new routes and the rights of the Translations routes are written.
 *
 * The test seeds a small old world (the schema before the migration, the effective default language set to English so
 * that it is not the lowest id), runs the migration, checks what it converted, runs `down()`, checks what came back,
 * and applies the migration again. `down()` restores the tables, the columns, the field and the old rights; a text key
 * of an action that is no valid text key has no home in `texts` and does not come back (rule 8.4).
 */
#[Group('migration')]
final class Version20261209182708RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261209182708';
    private const PREVIOUS = 'DoctrineMigrations\\Version20261209075307';

    private const NEW_ROUTES = "('admin_texts_global_get', 'admin_texts_global_save', 'admin_texts_global_history', 'admin_navigation_menu_history', 'admin_navigation_settings_history', 'admin_actions_export', 'admin_actions_import')";
    private const NEW_PERMISSIONS = "('admin.text.read', 'admin.text.update')";
    private const READ_RIGHTS = "('admin.action.read', 'admin.asset.read', 'admin.data.read', 'admin.language.read', 'admin.navigation.read', 'admin.page.read', 'admin.text.read')";
    private const UPDATE_RIGHTS = "('admin.action.update', 'admin.asset.update', 'admin.data.read', 'admin.navigation.update', 'admin.page.update', 'admin.text.update')";
    private const UPDATE_RIGHTS_BEFORE = "('admin.page.update', 'admin.action.update', 'admin.navigation.update', 'admin.data.read')";
    private const SLIDER_MARKS = "('slider_marks_values', 'range_slider_marks_values')";
    private const DECLARING_FIELDS = "('fields_map', 'list_controls', 'quick_actions', 'slider_marks_values', 'range_slider_marks_values', 'data_config')";
    private const OWNERS = "('navigation_item', 'navigation_settings', 'asset', 'action', 'global')";

    /** The language the CMS setting names as the default: English, the second language, not the lowest id. */
    private const DEFAULT_LANGUAGE = 2;

    public function testTheOtherOwnersMoveToTheTextStoreAndBack(): void
    {
        $this->migrate(self::PREVIOUS);
        $this->assertOldSchema();
        $this->seedOldWorld();

        $this->migrate(self::VERSION);
        $this->assertConverted();
        $this->seedStructureTexts();

        $this->migrate('prev');
        $this->assertOldSchema();
        $this->assertRestored();

        // What came back converts again, to the same
        $this->migrate(self::VERSION);
        $this->assertConverted();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the text store part 2 migration round trip');
    }

    private function assertOldSchema(): void
    {
        foreach (['navigation_menu_item_translations', 'action_translations'] as $table) {
            self::assertSame(1, $this->tableCount($table), $table . ' exists in the old schema.');
        }
        self::assertSame(1, $this->columnCount('navigation_menu_items', 'label'));
        self::assertSame(1, $this->columnCount('navigation_settings', 'logo_alt'));
        self::assertSame(1, $this->columnCount('assets', 'alt'));
        self::assertSame(2, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name IN ('global_values', 'fields_map_labels') AND id_plugins IS NULL"));
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM permissions WHERE name IN ' . self::NEW_PERMISSIONS));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE version = 'v1' AND route_name IN " . self::NEW_ROUTES));
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM fields WHERE id_plugins IS NULL AND name IN ' . self::DECLARING_FIELDS . " AND JSON_CONTAINS_PATH(config, 'one', '$.text_keys')"));
        self::assertSame(1, $this->queryInt('SELECT translatable FROM fields WHERE id_plugins IS NULL AND name = \'slider_marks_values\''));
        // The read routes of the Translations screen have the language admin's right alone, the write routes four rights
        self::assertSame(1, $this->routeRights('admin_translations_entries_get'));
        self::assertSame(4, $this->routeRights('admin_translations_entries_save'));
    }

    private function seedOldWorld(): void
    {
        // The CMS setting: the default language is English (id 2), so a text of the default language goes to 2, not to 1
        $this->ensurePage('tpfwb-cms-preferences', 'cms_preferences');
        $this->execSql(
            "INSERT INTO page_properties (id_pages, id_fields, content) SELECT p.id, f.id, '" . self::DEFAULT_LANGUAGE . "' "
            . "FROM pages p INNER JOIN fields f ON f.name = 'default_language_id' WHERE p.keyword = 'tpfwb-cms-preferences' "
            . "ON DUPLICATE KEY UPDATE content = '" . self::DEFAULT_LANGUAGE . "'"
        );
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM page_properties pp INNER JOIN pages p ON p.id = pp.id_pages INNER JOIN fields f ON f.id = pp.id_fields "
            . "WHERE p.keyword = 'tpfwb-cms-preferences' AND f.name = 'default_language_id' AND pp.content = '" . self::DEFAULT_LANGUAGE . "'"
        ), 'The default language of the install is the second language.');

        $this->seedMenuItems();

        // The logo alt, one row of navigation settings
        $this->execSql("UPDATE navigation_settings SET logo_alt = 'Logo der Praxis'");
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM navigation_settings WHERE logo_alt = 'Logo der Praxis'"), 'The install has one row of navigation settings.');

        // Assets: one with an alt, one with none, one with a blank one
        foreach ([['a1', 'Ein Bild'], ['a2', null], ['a3', '   ']] as [$id, $alt]) {
            $this->execSql(
                "INSERT INTO assets (id_asset_types, uuid, name, alt) SELECT (SELECT MIN(id) FROM lookups WHERE type_code = 'assetTypes'), "
                . $this->quote('00000000-0000-4000-8000-0000000000' . $id) . ', ' . $this->quote('qa_mig_' . $id . '.png') . ', '
                . ($alt === null ? 'NULL' : $this->quote($alt))
            );
        }

        // An action with texts under keys, and one text under a key that is no valid text key
        $this->execSql(
            "INSERT INTO actions (name, id_action_trigger_types) SELECT 'qa_mig_action', (SELECT MIN(id) FROM lookups WHERE type_code = 'actionTriggerTypes')"
        );
        foreach ([['blocks.b1.jobs.j1.notification.subject', 1, 'Betreff'], ['blocks.b1.jobs.j1.notification.subject', 2, 'Subject'], ['has a space', 1, 'Nope']] as [$key, $language, $content]) {
            $this->execSql(
                'INSERT INTO action_translations (id_actions, translation_key, id_languages, content) SELECT a.id, '
                . $this->quote($key) . ", {$language}, " . $this->quote($content) . " FROM actions a WHERE a.name = 'qa_mig_action'"
            );
        }

        // The global values: one JSON object per language in the field of the page
        $this->ensurePage('tpfwb-global-values', 'global_values');
        $german = json_encode(['site_name' => 'Meine Seite', 'tagline' => 'Ein Satz', 'count' => 5, 'empty' => '  ', '1bad' => 'x', 'nested' => ['a' => 1]], JSON_THROW_ON_ERROR);
        $english = json_encode(['site_name' => 'My site'], JSON_THROW_ON_ERROR);
        foreach ([[1, $german], [2, $english]] as [$language, $json]) {
            $this->execSql(
                "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) SELECT 'page', p.id, 'global_values', {$language}, "
                . $this->quote($json) . ", UTC_TIMESTAMP() FROM pages p WHERE p.keyword = 'tpfwb-global-values'"
            );
        }

        // Texts of a section that the migration deletes (the removed field, the slider marks) and one it keeps
        $this->execSql(
            "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) VALUES "
            . "('section', 990001, 'fields_map_labels', 1, '{\"a\":\"b\"}', UTC_TIMESTAMP()), "
            . "('section', 990001, 'slider_marks_values', 1, '[{\"value\":1}]', UTC_TIMESTAMP()), "
            . "('section', 990001, 'label', 1, 'Bleibt', UTC_TIMESTAMP())"
        );
    }

    /** Three items: A with texts in both languages and a stored label, B with a stored label only, C with a blank text only. */
    private function seedMenuItems(): void
    {
        foreach ([[9101, 'Stored A'], [9102, 'Legacy label'], [9103, null]] as [$position, $label]) {
            $this->execSql(
                "INSERT INTO navigation_menu_items (position, id_navigation_menus, id_item_type, label) SELECT {$position}, m.id, "
                . "(SELECT MIN(id) FROM lookups WHERE type_code = 'navigationMenuItemTypes'), " . ($label === null ? 'NULL' : $this->quote($label))
                . ' FROM navigation_menus m ORDER BY m.id LIMIT 1'
            );
        }
        self::assertSame(3, $this->queryInt('SELECT COUNT(*) FROM navigation_menu_items WHERE position IN (9101, 9102, 9103)'), 'The install has a menu to put the items in.');
        foreach ([[9101, 1, 'Start', 'Zur Startseite', 'Startseite'], [9101, 2, 'Home', null, null], [9103, 1, '  ', null, null]] as [$position, $language, $label, $description, $aria]) {
            $this->execSql(
                'INSERT INTO navigation_menu_item_translations (id_navigation_menu_items, id_languages, label, description, aria_label) SELECT i.id, '
                . "{$language}, " . $this->quote($label) . ', ' . ($description === null ? 'NULL' : $this->quote($description)) . ', '
                . ($aria === null ? 'NULL' : $this->quote($aria)) . " FROM navigation_menu_items i WHERE i.position = {$position}"
            );
        }
    }

    /** Texts that only exist in the new world: `down()` deletes them, the section text of another key stays until then. */
    private function seedStructureTexts(): void
    {
        $this->execSql(
            "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) VALUES "
            . "('section', 990001, 'fields_map.title', 1, 'Titel', UTC_TIMESTAMP()), "
            . "('section', 990001, 'quick_actions.approve.confirm', 1, 'Sicher?', UTC_TIMESTAMP()), "
            . "('section', 990001, 'data_config.main.fields.title.not_found_text', 1, 'Nichts', UTC_TIMESTAMP())"
        );
        self::assertSame(4, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'section' AND owner_id = 990001"));
    }

    private function assertConverted(): void
    {
        foreach (['navigation_menu_item_translations', 'action_translations'] as $table) {
            self::assertSame(0, $this->tableCount($table), $table . ' is dropped.');
        }
        self::assertSame(0, $this->columnCount('navigation_menu_items', 'label'));
        self::assertSame(0, $this->columnCount('navigation_settings', 'logo_alt'));
        self::assertSame(0, $this->columnCount('assets', 'alt'));

        // Menu items: every translated key becomes a text; the stored label is used only when no label text exists
        $a = '(SELECT id FROM navigation_menu_items WHERE position = 9101)';
        $b = '(SELECT id FROM navigation_menu_items WHERE position = 9102)';
        $c = '(SELECT id FROM navigation_menu_items WHERE position = 9103)';
        self::assertSame(1, $this->textCount('navigation_item', $a, 'label', 1, 'Start'));
        self::assertSame(1, $this->textCount('navigation_item', $a, 'label', 2, 'Home'));
        self::assertSame(1, $this->textCount('navigation_item', $a, 'description', 1, 'Zur Startseite'));
        self::assertSame(1, $this->textCount('navigation_item', $a, 'aria_label', 1, 'Startseite'));
        self::assertSame(4, $this->textCount('navigation_item', $a), 'The stored label "Stored A" is not copied: the item has label texts.');
        self::assertSame(1, $this->textCount('navigation_item', $b, 'label', self::DEFAULT_LANGUAGE, 'Legacy label'), 'The stored label is a text in the default language of the install.');
        self::assertSame(1, $this->textCount('navigation_item', $b));
        self::assertSame(0, $this->textCount('navigation_item', $c), 'A blank text is not copied.');

        // The logo alt, the asset alt: the default language of the install
        self::assertSame(1, $this->textCount('navigation_settings', '0', 'logo_alt', self::DEFAULT_LANGUAGE, 'Logo der Praxis'));
        $asset = "(SELECT id FROM assets WHERE uuid = '00000000-0000-4000-8000-0000000000a1')";
        self::assertSame(1, $this->textCount('asset', $asset, 'alt', self::DEFAULT_LANGUAGE, 'Ein Bild'));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'asset'"), 'An empty or blank alt is not copied.');

        // Action texts keep their keys; a key that is no text key is left out
        $action = "(SELECT id FROM actions WHERE name = 'qa_mig_action')";
        self::assertSame(1, $this->textCount('action', $action, 'blocks.b1.jobs.j1.notification.subject', 1, 'Betreff'));
        self::assertSame(1, $this->textCount('action', $action, 'blocks.b1.jobs.j1.notification.subject', 2, 'Subject'));
        self::assertSame(2, $this->textCount('action', $action), 'The text under the key "has a space" has no home in the store.');

        // Global values: one text per variable name and language; no name, no value, nested or blank values are left out
        self::assertSame(1, $this->textCount('global', '0', 'site_name', 1, 'Meine Seite'));
        self::assertSame(1, $this->textCount('global', '0', 'site_name', 2, 'My site'));
        self::assertSame(1, $this->textCount('global', '0', 'tagline', 1, 'Ein Satz'));
        self::assertSame(1, $this->textCount('global', '0', 'count', 1, '5'));
        self::assertSame(4, $this->textCount('global', '0'));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'page' AND text_key = 'global_values'"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'global_values' AND id_plugins IS NULL"));

        // Structured properties: the six fields declare their texts, the removed field and the slider mark texts are gone
        self::assertSame(6, $this->queryInt('SELECT COUNT(*) FROM fields WHERE id_plugins IS NULL AND name IN ' . self::DECLARING_FIELDS . " AND JSON_CONTAINS_PATH(config, 'one', '$.text_keys')"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'fields_map_labels' AND id_plugins IS NULL"));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM rel_fields_styles rfs INNER JOIN fields f ON f.id = rfs.id_fields WHERE f.name = 'fields_map_labels'"));
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM fields WHERE translatable = 1 AND id_plugins IS NULL AND name IN ' . self::SLIDER_MARKS));
        self::assertSame(1, $this->textCount('section', '990001'), 'Only the text of another key stays: the removed field and the slider marks hold no texts.');

        // The text permissions are held by the superuser role; the new routes are there with their rights
        self::assertSame(2, $this->queryInt('SELECT COUNT(*) FROM permissions WHERE name IN ' . self::NEW_PERMISSIONS));
        self::assertSame(2, $this->queryInt(
            'SELECT COUNT(DISTINCT p.id) FROM rel_permissions_roles rpr INNER JOIN permissions p ON p.id = rpr.id_permissions '
            . 'INNER JOIN roles r ON r.id = rpr.id_roles WHERE r.is_superuser = 1 AND p.name IN ' . self::NEW_PERMISSIONS
        ));
        self::assertSame(7, $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE version = 'v1' AND route_name IN " . self::NEW_ROUTES));
        self::assertSame(1, $this->routeHasRight('admin_actions_export', 'admin.action.read'));
        self::assertSame(1, $this->routeHasRight('admin_actions_import', 'admin.action.create'));
        self::assertSame(1, $this->routeHasRight('admin_texts_global_save', 'admin.text.update'));
        self::assertSame(1, $this->routeHasRight('admin_navigation_settings_history', 'admin.navigation.read'));
        self::assertSame(
            $this->queryInt('SELECT COUNT(*) FROM permissions WHERE name IN ' . self::READ_RIGHTS),
            $this->routeRights('admin_translations_entries_get'),
            'The read routes of the Translations screen open for every owner\'s read right.'
        );
        self::assertSame(
            $this->queryInt('SELECT COUNT(*) FROM permissions WHERE name IN ' . self::UPDATE_RIGHTS),
            $this->routeRights('admin_translations_entries_save'),
            'The write routes open for every owner\'s update right.'
        );
    }

    private function assertRestored(): void
    {
        // Menu items: the translation rows, one per language that has a text, and the stored label of the default language
        $a = '(SELECT id FROM navigation_menu_items WHERE position = 9101)';
        $b = '(SELECT id FROM navigation_menu_items WHERE position = 9102)';
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM navigation_menu_item_translations WHERE id_navigation_menu_items = {$a} AND id_languages = 1 "
            . "AND label = 'Start' AND description = 'Zur Startseite' AND aria_label = 'Startseite'"
        ));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM navigation_menu_item_translations WHERE id_navigation_menu_items = {$a} AND id_languages = 2 "
            . "AND label = 'Home' AND description IS NULL AND aria_label IS NULL"
        ));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM navigation_menu_item_translations WHERE id_navigation_menu_items = {$b} AND id_languages = 2 AND label = 'Legacy label'"));
        self::assertSame(3, $this->queryInt('SELECT COUNT(*) FROM navigation_menu_item_translations'), 'The blank text of the third item did not come back.');
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM navigation_menu_items WHERE id = {$a} AND label = 'Home'"), 'The stored label is the text of the default language.');
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM navigation_menu_items WHERE id = {$b} AND label = 'Legacy label'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM navigation_menu_items WHERE position = 9103 AND label IS NULL"));

        // The logo alt, the asset alt, the action texts
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM navigation_settings WHERE logo_alt = 'Logo der Praxis'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM assets WHERE uuid = '00000000-0000-4000-8000-0000000000a1' AND alt = 'Ein Bild'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM assets WHERE name LIKE 'qa\\_mig\\_%' AND alt IS NOT NULL"));
        self::assertSame(2, $this->queryInt(
            "SELECT COUNT(*) FROM action_translations t INNER JOIN actions a ON a.id = t.id_actions WHERE a.name = 'qa_mig_action' "
            . "AND t.translation_key = 'blocks.b1.jobs.j1.notification.subject' AND ((t.id_languages = 1 AND t.content = 'Betreff') OR (t.id_languages = 2 AND t.content = 'Subject'))"
        ));
        self::assertSame(2, $this->queryInt('SELECT COUNT(*) FROM action_translations'));

        // The global values are one JSON object per language in the field of the page again
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'global_values' AND translatable = 1 AND id_plugins IS NULL"));
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM rel_fields_page_types rfpt INNER JOIN fields f ON f.id = rfpt.id_fields INNER JOIN page_types pt ON pt.id = rfpt.id_page_types "
            . "WHERE f.name = 'global_values' AND pt.name = 'global_values'"
        ));
        $global = static fn (int $language, string $name, string $value): string => "SELECT COUNT(*) FROM texts t INNER JOIN pages p ON p.id = t.owner_id AND p.keyword = 'tpfwb-global-values' "
            . "WHERE t.owner_kind = 'page' AND t.text_key = 'global_values' AND t.id_languages = {$language} "
            . "AND JSON_UNQUOTE(JSON_EXTRACT(t.content, '$.{$name}')) = '{$value}'";
        self::assertSame(1, $this->queryInt($global(1, 'site_name', 'Meine Seite')));
        self::assertSame(1, $this->queryInt($global(1, 'tagline', 'Ein Satz')));
        self::assertSame(1, $this->queryInt($global(1, 'count', '5')));
        self::assertSame(1, $this->queryInt($global(2, 'site_name', 'My site')));
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM texts WHERE owner_kind IN ' . self::OWNERS), 'No text of the new owners stays.');

        // Structured properties: the field is back, the declarations and the texts of the new keys are gone, the other text stays
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM fields f INNER JOIN rel_fields_styles rfs ON rfs.id_fields = f.id INNER JOIN styles s ON s.id = rfs.id_styles "
            . "WHERE f.name = 'fields_map_labels' AND f.translatable = 1 AND s.name = 'entry-table'"
        ));
        self::assertSame(2, $this->queryInt('SELECT COUNT(*) FROM fields WHERE translatable = 1 AND id_plugins IS NULL AND name IN ' . self::SLIDER_MARKS));
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM fields WHERE id_plugins IS NULL AND name IN ' . self::DECLARING_FIELDS . " AND JSON_CONTAINS_PATH(config, 'one', '$.text_keys')"));
        self::assertSame(1, $this->textCount('section', '990001'), 'Only the section text of another key stays.');

        // The permissions and the routes are gone, the Translations routes have their old rights
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM permissions WHERE name IN ' . self::NEW_PERMISSIONS));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM api_routes WHERE version = 'v1' AND route_name IN " . self::NEW_ROUTES));
        self::assertSame(1, $this->routeHasRight('admin_translations_entries_get', 'admin.language.read'));
        self::assertSame(1, $this->routeRights('admin_translations_entries_get'));
        self::assertSame(
            $this->queryInt('SELECT COUNT(*) FROM permissions WHERE name IN ' . self::UPDATE_RIGHTS_BEFORE),
            $this->routeRights('admin_translations_entries_save')
        );
    }

    /** The page exists afterwards (an install of the migrations alone may not have it). */
    private function ensurePage(string $keyword, string $pageType): void
    {
        $this->execSql(
            'INSERT INTO pages (keyword, id_page_types, id_page_access_types) SELECT ' . $this->quote($keyword) . ', '
            . '(SELECT id FROM page_types WHERE name = ' . $this->quote($pageType) . "), "
            . "(SELECT MIN(id) FROM lookups WHERE type_code = 'pageAccessTypes') FROM DUAL "
            . 'WHERE NOT EXISTS (SELECT 1 FROM pages WHERE keyword = ' . $this->quote($keyword) . ')'
        );
        self::assertSame(1, $this->queryInt('SELECT COUNT(*) FROM pages WHERE keyword = ' . $this->quote($keyword)));
    }

    /** The texts of one owner, of one key and language with one content, or all of them of the owner. */
    private function textCount(string $kind, string $ownerId, ?string $key = null, ?int $languageId = null, ?string $content = null): int
    {
        $sql = 'SELECT COUNT(*) FROM texts WHERE owner_kind = ' . $this->quote($kind) . " AND owner_id = {$ownerId}";
        if ($key !== null) {
            $sql .= ' AND text_key = ' . $this->quote($key);
        }
        if ($languageId !== null) {
            $sql .= " AND id_languages = {$languageId}";
        }
        if ($content !== null) {
            $sql .= ' AND content = ' . $this->quote($content);
        }

        return $this->queryInt($sql);
    }

    private function routeRights(string $route): int
    {
        return $this->queryInt(
            'SELECT COUNT(*) FROM rel_api_routes_permissions rarp INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . 'WHERE ar.route_name = ' . $this->quote($route) . " AND ar.version = 'v1'"
        );
    }

    private function routeHasRight(string $route, string $permission): int
    {
        return $this->queryInt(
            'SELECT COUNT(*) FROM rel_api_routes_permissions rarp INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . 'INNER JOIN permissions p ON p.id = rarp.id_permissions WHERE ar.route_name = ' . $this->quote($route)
            . " AND ar.version = 'v1' AND p.name = " . $this->quote($permission)
        );
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function tableCount(string $table): int
    {
        return $this->queryInt("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'");
    }

    private function columnCount(string $table, string $column): int
    {
        return $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND COLUMN_NAME = '{$column}'");
    }
}

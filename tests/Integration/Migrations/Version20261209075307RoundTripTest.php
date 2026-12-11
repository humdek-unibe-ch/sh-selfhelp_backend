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
 * The text store, part 1 (task `2026-12-04-text-store`): `texts`, `section_properties` and `page_properties` replace
 * the two field translation tables, the language "all" goes and the languages are numbered from 1, the five settings
 * of a section become properties, and data cells may have no language.
 *
 * The test seeds a small old world (the schema before the migration), runs the migration, checks what it converted,
 * runs `down()`, checks what came back, and applies the migration again. `down()` restores the old tables, the
 * language "all", the columns and the cells' key; a text key that is no field name has no old home (rule 8.4).
 */
#[Group('migration')]
final class Version20261209075307RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261209075307';
    private const PREVIOUS = 'DoctrineMigrations\\Version20261204175146';

    private const SETTINGS = "('condition', 'data_config', 'css', 'css_mobile', 'debug')";

    public function testTheTextStoreMigrationConvertsTheOldWorldAndRoundTrips(): void
    {
        $this->migrate(self::PREVIOUS);
        $this->assertOldSchema();
        $this->seedOldWorld();

        $this->migrate(self::VERSION);
        $this->assertConverted();

        $this->migrate('prev');
        $this->assertOldSchema();
        $this->assertRestored();

        // What came back converts again, to the same
        $this->migrate(self::VERSION);
        $this->assertConverted();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the text store migration round trip');
    }

    private function assertOldSchema(): void
    {
        self::assertSame(3, $this->queryInt('SELECT COUNT(*) FROM languages'), 'The old languages: all, de-CH, en-GB.');
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM languages WHERE id = 1 AND locale = 'all'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM languages WHERE id = 2 AND locale = 'de-CH'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM languages WHERE id = 3 AND locale = 'en-GB'"));
        foreach (['sections_fields_translation', 'pages_fields_translation'] as $table) {
            self::assertSame(1, $this->tableCount($table), $table . ' exists in the old schema.');
        }
        foreach (['texts', 'section_properties', 'page_properties'] as $table) {
            self::assertSame(0, $this->tableCount($table), $table . ' does not exist in the old schema.');
        }
        foreach (['condition', 'data_config', 'css', 'css_mobile', 'debug'] as $column) {
            self::assertSame(1, $this->columnCount('sections', $column), 'sections.' . $column . ' is a column in the old schema.');
        }
        self::assertSame(1, $this->columnCount('fields', 'display'));
        self::assertSame(0, $this->columnCount('fields', 'translatable'));
        self::assertSame(0, $this->columnCount('data_cells', 'id'));
    }

    private function seedOldWorld(): void
    {
        $this->execSql(
            "INSERT INTO pages (keyword, id_page_types, id_page_access_types) SELECT 'qa_mig_page', "
            . "(SELECT id FROM page_types WHERE name = 'content'), "
            . "(SELECT MIN(id) FROM lookups WHERE type_code = 'pageAccessTypes')"
        );
        // A section with settings in its columns: css, a condition and debug on; the empty ones are not copied
        $this->execSql(
            "INSERT INTO sections (id_styles, name, `condition`, data_config, css, css_mobile, debug) "
            . "SELECT s.id, 'qa_mig_section', '{\"==\":[1,1]}', NULL, 'px-4', '', 1 FROM styles s WHERE s.name = 'text'"
        );
        // Texts: German (old id 2) and English (old id 3), and one translatable text stored under "all" (id 1)
        $this->seedSectionText('text', 2, 'Hallo');
        $this->seedSectionText('text', 3, 'Hello');
        $this->seedSectionText('label', 1, 'Wahl');
        // A property (a field that is not translatable) was stored under language 1
        $this->seedSectionText('text_align', 1, 'center');
        $this->execSql(
            "INSERT INTO pages_fields_translation (id_pages, id_fields, id_languages, content) "
            . "SELECT p.id, f.id, 2, 'Titel' FROM pages p INNER JOIN fields f ON f.name = 'title' WHERE p.keyword = 'qa_mig_page'"
        );
        $this->execSql(
            "INSERT INTO pages_fields_translation (id_pages, id_fields, id_languages, content) "
            . "SELECT p.id, f.id, 3, 'Title' FROM pages p INNER JOIN fields f ON f.name = 'title' WHERE p.keyword = 'qa_mig_page'"
        );

        // A data table with a cell stored under "all" and one in German
        $this->execSql("INSERT INTO data_tables (name, timestamp) VALUES ('qa_mig_table', NOW())");
        $this->execSql("INSERT INTO data_cols (field_key, id_data_tables) SELECT 'title', id FROM data_tables WHERE name = 'qa_mig_table'");
        $this->execSql("INSERT INTO data_rows (id_data_tables, timestamp) SELECT id, NOW() FROM data_tables WHERE name = 'qa_mig_table'");
        $this->seedCell(1, 'Zebra');
        $this->seedCell(2, 'Apfel');
    }

    private function seedSectionText(string $field, int $languageId, string $content): void
    {
        $this->execSql(
            "INSERT INTO sections_fields_translation (id_sections, id_fields, id_languages, content) "
            . "SELECT s.id, f.id, {$languageId}, '{$content}' FROM sections s INNER JOIN fields f ON f.name = '{$field}' WHERE s.name = 'qa_mig_section'"
        );
    }

    private function seedCell(int $languageId, string $value): void
    {
        $this->execSql(
            "INSERT INTO data_cells (id_data_rows, id_data_cols, id_languages, value) "
            . "SELECT r.id, c.id, {$languageId}, '{$value}' FROM data_rows r INNER JOIN data_tables t ON t.id = r.id_data_tables "
            . "INNER JOIN data_cols c ON c.id_data_tables = t.id WHERE t.name = 'qa_mig_table'"
        );
    }

    private function assertConverted(): void
    {
        // Languages: no "all", the others from 1 in their old order
        self::assertSame(2, $this->queryInt('SELECT COUNT(*) FROM languages'));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM languages WHERE id = 1 AND locale = 'de-CH'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM languages WHERE id = 2 AND locale = 'en-GB'"));

        // The old tables and columns are gone, the new ones exist
        foreach (['sections_fields_translation', 'pages_fields_translation'] as $table) {
            self::assertSame(0, $this->tableCount($table), $table . ' is dropped.');
        }
        foreach (['texts', 'section_properties', 'page_properties'] as $table) {
            self::assertSame(1, $this->tableCount($table), $table . ' exists.');
        }
        foreach (['condition', 'data_config', 'css', 'css_mobile', 'debug'] as $column) {
            self::assertSame(0, $this->columnCount('sections', $column), 'sections.' . $column . ' is dropped: the setting is a property.');
        }
        self::assertSame(0, $this->columnCount('fields', 'display'));
        self::assertSame(1, $this->columnCount('fields', 'translatable'));

        // Section texts: the real languages by their new number; the text under "all" fills both
        $section = "(SELECT id FROM sections WHERE name = 'qa_mig_section')";
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'section' AND owner_id = {$section} AND text_key = 'text' AND id_languages = 1 AND content = 'Hallo'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'section' AND owner_id = {$section} AND text_key = 'text' AND id_languages = 2 AND content = 'Hello'"));
        self::assertSame(2, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'section' AND owner_id = {$section} AND text_key = 'label' AND content = 'Wahl'"), 'A text stored under "all" is copied into every real language.');
        self::assertSame(4, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'section' AND owner_id = {$section}"), 'Two texts of 	ext and the two copies of label.');

        // Page texts
        $page = "(SELECT id FROM pages WHERE keyword = 'qa_mig_page')";
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'page' AND owner_id = {$page} AND text_key = 'title' AND id_languages = 1 AND content = 'Titel'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'page' AND owner_id = {$page} AND text_key = 'title' AND id_languages = 2 AND content = 'Title'"));

        // Properties: the value stored under language 1 and the settings of the columns (an empty one is not copied)
        self::assertSame(1, $this->queryInt($this->propertyCount('text_align', 'center')));
        self::assertSame(1, $this->queryInt($this->propertyCount('css', 'px-4')));
        self::assertSame(1, $this->queryInt($this->propertyCount('condition', '{"==":[1,1]}')));
        self::assertSame(1, $this->queryInt($this->propertyCount('debug', '1')));
        self::assertSame(0, $this->queryInt($this->propertyCount('css_mobile', null)), 'An empty setting is not copied.');
        self::assertSame(0, $this->queryInt($this->propertyCount('data_config', null)), 'A missing setting is not copied.');
        self::assertSame(4, $this->queryInt("SELECT COUNT(*) FROM section_properties WHERE id_sections = {$section}"));

        // The five settings are fields that are not translatable, linked to every style
        self::assertSame(5, $this->queryInt('SELECT COUNT(*) FROM fields WHERE translatable = 0 AND name IN ' . self::SETTINGS));
        self::assertSame(0, $this->queryInt(
            'SELECT COUNT(*) FROM (SELECT s.id FROM styles s LEFT JOIN rel_fields_styles r ON r.id_styles = s.id '
            . 'LEFT JOIN fields f ON f.id = r.id_fields AND f.name IN ' . self::SETTINGS . ' GROUP BY s.id HAVING COUNT(f.id) <> 5) missing'
        ), 'Every style carries the five settings.');
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'option_labels'"));

        // Data cells: a cell stored under "all" has no language, the German one follows the numbering
        self::assertSame(1, $this->columnCount('data_cells', 'id'));
        self::assertSame(1, $this->columnCount('data_cells', 'language_key'));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM data_cells WHERE value = 'Zebra' AND id_languages IS NULL"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM data_cells WHERE value = 'Apfel' AND id_languages = 1"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM data_cells WHERE value = 'Zebra' AND language_key = 0"));

        // The procedure no longer returns the settings
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'get_page_sections_hierarchical' AND ROUTINE_DEFINITION NOT LIKE '%css_mobile%'"));
    }

    private function assertRestored(): void
    {
        // The language "all" is back with id 1, the others moved up
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM languages WHERE id = 1 AND locale = 'all'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM languages WHERE id = 2 AND locale = 'de-CH'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM languages WHERE id = 3 AND locale = 'en-GB'"));

        // Texts and properties are back in the old tables, under the old language numbers
        $section = "(SELECT id FROM sections WHERE name = 'qa_mig_section')";
        $old = static fn (string $field, int $languageId, string $content): string => "SELECT COUNT(*) FROM sections_fields_translation t INNER JOIN fields f ON f.id = t.id_fields "
            . "WHERE t.id_sections = {$section} AND f.name = '{$field}' AND t.id_languages = {$languageId} AND t.content = '{$content}'";
        self::assertSame(1, $this->queryInt($old('text', 2, 'Hallo')));
        self::assertSame(1, $this->queryInt($old('text', 3, 'Hello')));
        self::assertSame(1, $this->queryInt($old('label', 2, 'Wahl')), 'The copy of the text that was stored under "all" stays in each language.');
        self::assertSame(1, $this->queryInt($old('label', 3, 'Wahl')));
        self::assertSame(1, $this->queryInt($old('text_align', 1, 'center')), 'A property is stored under language 1 again.');
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM pages_fields_translation t INNER JOIN fields f ON f.id = t.id_fields "
            . "WHERE t.id_pages = (SELECT id FROM pages WHERE keyword = 'qa_mig_page') AND f.name = 'title' AND t.id_languages = 2 AND t.content = 'Titel'"
        ));

        // The settings are columns again, with their values
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM sections WHERE name = 'qa_mig_section' AND css = 'px-4' AND `condition` = '{\"==\":[1,1]}' AND debug = 1"));
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM fields WHERE name IN ' . self::SETTINGS), 'The five fields are removed again.');
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM fields WHERE name = 'option_labels'"));

        // The cells: under language 1 again where they had none; the key is row, column and language
        self::assertSame(0, $this->columnCount('data_cells', 'id'));
        self::assertSame(0, $this->columnCount('data_cells', 'language_key'));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM data_cells WHERE value = 'Zebra' AND id_languages = 1"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM data_cells WHERE value = 'Apfel' AND id_languages = 2"));
    }

    private function propertyCount(string $field, ?string $content): string
    {
        $where = $content === null ? '' : " AND p.content = '" . str_replace("'", "''", $content) . "'";

        return "SELECT COUNT(*) FROM section_properties p INNER JOIN fields f ON f.id = p.id_fields "
            . "WHERE p.id_sections = (SELECT id FROM sections WHERE name = 'qa_mig_section') AND f.name = '{$field}'{$where}";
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

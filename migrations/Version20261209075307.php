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
 * The text store, part 1 (task `2026-12-04-text-store`): section and page fields leave the two field translation
 * tables, the fake language "all" goes, and the five section settings become properties.
 *
 *  - `texts` (owner kind, owner id, key, language, content) holds every text a person reads in a language. The
 *    section and page texts of `sections_fields_translation` and `pages_fields_translation` are copied into it
 *    (owner kinds `section` and `page`, the key is the field name). A text of a translatable field that was stored
 *    under the language "all" (the fallback of the old chain) is copied into every real language that has no text
 *    of its own, so a page renders the same.
 *  - `section_properties` and `page_properties` hold the values of fields that are not translatable (the rows that
 *    were stored under language 1). `fields.display` is renamed `fields.translatable` (same values).
 *  - The five section settings `condition`, `data_config`, `css`, `css_mobile` and `debug` were columns of
 *    `sections`. They become the non-translatable fields of the same names, linked to every style, and their
 *    values become section properties. The columns and the procedure's use of them are removed.
 *  - The language "all" is deleted and the real languages are numbered from 1 in their old order (de-CH 2 -> 1,
 *    en-GB 3 -> 2). Every column that holds a language id follows: users, action and navigation translations, the
 *    search index, the revision journal, the data cells, and the value of a `select-language` field.
 *  - `data_cells` gets a surrogate `id` and a nullable `id_languages` (NULL = a cell without a language); the
 *    database's own `language_key = COALESCE(id_languages, 0)` carries the unique key over row, column and language.
 *    The cells that were stored under the language "all" lose their language. The journal parts of such cells
 *    lose it too (`revision_changes.id_languages` NULL).
 *  - `get_page_sections_hierarchical` stops returning the five settings. The legacy `build_language_filter`
 *    function (used by the uncalled data procedures that tests still compare against) reads the cells without a
 *    language the way it read the cells of language 1.
 *  - The words of an option or a list column are texts of the item (`options.<value>`, `list_columns.<field>`):
 *    `fields.config.text_keys` of the five structured fields says where the id and the words of an item are, and
 *    the field `option_labels` (a map of labels per language) is removed with its rows.
 *
 * Nothing is converted for a published page (`pages.published_json`) or a journal value: before 1.0 every
 * environment starts from a brand-new database (rule 8.4), and the system pages are published by the console after
 * the migration, with the new snapshot.
 *
 * `down()` restores the old tables, the language "all", the columns, the procedure and the function, and copies the
 * section and page texts and properties back (a text key that is not a field name, such as an option label, has
 * no old home and is dropped). Created with `doctrine:migrations:diff` and completed by hand: the data copy, the
 * language renumbering, the generated column and the procedure are outside what the diff can express.
 */
final class Version20261209075307 extends AbstractMigration
{
    /**
     * The five section settings: field name, field type name and the help of the style link.
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private const SETTINGS = [
        ['condition', 'condition', 'Condition', 'Expression that decides whether the section is shown. Leave empty to always show it.'],
        ['data_config', 'data-config', 'Data Config', 'JSON that loads data for this section so it can be used as {{scope.field}}.'],
        ['css', 'select-css', 'CSS Classes', 'CSS classes added to the section container.'],
        ['css_mobile', 'select-css', 'CSS Classes (Mobile)', 'CSS classes for mobile viewports and the native app.'],
        ['debug', 'checkbox', 'Debug', 'Show debug information for this section.'],
    ];

    /**
     * The fields whose stored value is a list of items with words, and the member of an item that names it. The words
     * (`label`) leave the stored list and become texts under `<field>.<id>` ({@see \App\Service\Text\StructureTexts}).
     *
     * @var list<array{0: string, 1: string}>
     */
    private const STRUCTURED = [
        ['options', 'value'],
        ['radio_options', 'value'],
        ['combobox_options', 'value'],
        ['segmented_control_data', 'value'],
        ['list_columns', 'field'],
    ];

    /** The help the style links of the field `option_labels` had (restored by `down()`). */
    private const OPTION_LABELS_HELP = "Map each stable code to the translated label for this CMS language. Codes must match the option catalog.\n\nExample labels for one language:\n```json\n{\"release\":\"Release\",\"feature\":\"Feature\",\"notice\":\"Notice\"}\n```\n\nIn list/detail templates use the generated read-only fields `{{_field_label}}` (single choice) or `{{_field_labels}}` (multi choice).";

    public function getDescription(): string
    {
        return 'Text store part 1: texts, section_properties and page_properties replace the two field translation tables; no language "all"; section settings are properties; data cells without a language.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('SET FOREIGN_KEY_CHECKS = 0');

        // The real languages by their new number: the old order, from 1.
        $this->addSql('DROP TEMPORARY TABLE IF EXISTS tmp_language_map');
        $this->addSql('CREATE TEMPORARY TABLE tmp_language_map (old_id INT NOT NULL, new_id INT NOT NULL, PRIMARY KEY (old_id))');
        $this->addSql('INSERT INTO tmp_language_map (old_id, new_id) SELECT id, ROW_NUMBER() OVER (ORDER BY id) FROM languages WHERE id <> 1');

        // --- The new tables ---------------------------------------------------------------------------------------
        $this->addSql(<<<'SQL'
            CREATE TABLE texts (
              id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
              owner_kind VARCHAR(80) CHARACTER SET ascii NOT NULL COLLATE `ascii_bin`,
              owner_id BIGINT UNSIGNED NOT NULL,
              text_key VARCHAR(191) CHARACTER SET ascii NOT NULL COLLATE `ascii_bin`,
              content MEDIUMTEXT NOT NULL,
              updated_at DATETIME NOT NULL,
              id_languages INT NOT NULL,
              INDEX idx_texts_owner (owner_kind, owner_id),
              INDEX idx_texts_id_languages (id_languages),
              UNIQUE INDEX uq_texts_owner_key_language (owner_kind, owner_id, text_key, id_languages),
              PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE section_properties (
              content MEDIUMTEXT NOT NULL,
              id_sections INT NOT NULL,
              id_fields INT NOT NULL,
              INDEX idx_section_properties_id_fields (id_fields),
              PRIMARY KEY (id_sections, id_fields)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE page_properties (
              content MEDIUMTEXT NOT NULL,
              id_pages INT NOT NULL,
              id_fields INT NOT NULL,
              INDEX idx_page_properties_id_fields (id_fields),
              PRIMARY KEY (id_pages, id_fields)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);

        // --- Fields: display becomes translatable; the five settings become fields ---------------------------------
        $this->addSql('ALTER TABLE fields CHANGE display translatable TINYINT NOT NULL');
        // The label of an option is a text of the option now (key `options.<value>`), so the map of labels has no field
        // any more. Its style links go first, then the field: nothing is converted (rule 8.4), and no link is left
        // without its field whatever the foreign key checks of the connection are.
        $this->addSql("DELETE rfs FROM rel_fields_styles rfs INNER JOIN fields f ON f.id = rfs.id_fields WHERE f.name = 'option_labels' AND f.id_plugins IS NULL");
        $this->addSql("DELETE FROM fields WHERE name = 'option_labels' AND id_plugins IS NULL");
        // The fields whose stored list has items with words: where the id and the words of an item are (StructureTexts).
        foreach (self::STRUCTURED as [$name, $id]) {
            $this->addSql(
                "UPDATE fields SET config = JSON_SET(COALESCE(config, JSON_OBJECT()), '$.text_keys', CAST(? AS JSON)) WHERE name = ? AND id_plugins IS NULL",
                [json_encode([['items' => '[*]', 'id' => $id, 'texts' => ['label']]], JSON_THROW_ON_ERROR), $name],
            );
        }
        foreach (self::SETTINGS as [$name, $type, $title, $help]) {
            $this->addSql(
                'INSERT INTO fields (name, id_field_types, translatable, config, id_plugins) '
                . 'SELECT ?, ft.id, 0, NULL, NULL FROM field_types ft WHERE ft.name = ?',
                [$name, $type],
            );
            $this->addSql(
                'INSERT INTO rel_fields_styles (id_styles, id_fields, default_value, help, disabled, hidden, title) '
                . 'SELECT s.id, f.id, NULL, ?, 0, 0, ? FROM styles s INNER JOIN fields f ON f.name = ?',
                [$help, $title, $name],
            );
        }

        // --- The texts and properties of sections and pages -------------------------------------------------------
        foreach (['section' => ['sections_fields_translation', 'id_sections'], 'page' => ['pages_fields_translation', 'id_pages']] as $kind => [$table, $ownerColumn]) {
            // The text of every real language.
            $this->addSql(
                "INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) "
                . "SELECT '{$kind}', t.{$ownerColumn}, f.name, m.new_id, t.content, UTC_TIMESTAMP() FROM {$table} t "
                . 'INNER JOIN fields f ON f.id = t.id_fields AND f.translatable = 1 '
                . 'INNER JOIN tmp_language_map m ON m.old_id = t.id_languages'
            );
            // A text stored under the language "all" fills every real language that has no text of its own.
            $this->addSql(
                "INSERT IGNORE INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) "
                . "SELECT '{$kind}', t.{$ownerColumn}, f.name, m.new_id, t.content, UTC_TIMESTAMP() FROM {$table} t "
                . 'INNER JOIN fields f ON f.id = t.id_fields AND f.translatable = 1 '
                . 'CROSS JOIN tmp_language_map m WHERE t.id_languages = 1'
            );
        }
        $this->addSql(
            'INSERT INTO section_properties (id_sections, id_fields, content) '
            . 'SELECT t.id_sections, t.id_fields, t.content FROM sections_fields_translation t '
            . 'INNER JOIN fields f ON f.id = t.id_fields AND f.translatable = 0 WHERE t.id_languages = 1'
        );
        $this->addSql(
            'INSERT INTO page_properties (id_pages, id_fields, content) '
            . 'SELECT t.id_pages, t.id_fields, t.content FROM pages_fields_translation t '
            . 'INNER JOIN fields f ON f.id = t.id_fields AND f.translatable = 0 WHERE t.id_languages = 1'
        );

        // The five settings: a column value becomes the property of the field of the same name.
        foreach (['condition', 'data_config', 'css', 'css_mobile'] as $column) {
            $this->addSql(
                "INSERT INTO section_properties (id_sections, id_fields, content) "
                . "SELECT s.id, f.id, s.`{$column}` FROM sections s INNER JOIN fields f ON f.name = '{$column}' WHERE s.`{$column}` IS NOT NULL AND TRIM(s.`{$column}`) <> ''"
            );
        }
        $this->addSql(
            "INSERT INTO section_properties (id_sections, id_fields, content) "
            . "SELECT s.id, f.id, '1' FROM sections s INNER JOIN fields f ON f.name = 'debug' WHERE s.debug = 1"
        );

        $this->addSql('DROP TABLE sections_fields_translation');
        $this->addSql('DROP TABLE pages_fields_translation');

        $this->addSql('ALTER TABLE sections DROP `condition`, DROP data_config, DROP css, DROP css_mobile, DROP debug');
        $this->replaceSectionsProcedure(withSettings: false);

        // --- Data cells: a surrogate id and a language that may be missing ---------------------------------------
        $this->addSql(<<<'SQL'
            ALTER TABLE data_cells
              MODIFY id_languages INT DEFAULT NULL,
              DROP PRIMARY KEY,
              ADD id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL FIRST,
              ADD PRIMARY KEY (id),
              ADD language_key INT GENERATED ALWAYS AS (COALESCE(id_languages, 0)) VIRTUAL NOT NULL,
              ADD UNIQUE INDEX uq_data_cells_row_col_language (id_data_rows, id_data_cols, language_key)
        SQL);

        // --- The language "all" goes; the other languages move down ----------------------------------------------
        $this->addSql('UPDATE data_cells SET id_languages = NULL WHERE id_languages = 1');
        $this->addSql('UPDATE revision_changes SET id_languages = NULL WHERE id_languages = 1');
        $this->addSql('UPDATE users SET id_languages = NULL WHERE id_languages = 1');
        $this->addSql('DELETE FROM page_search_index WHERE id_languages = 1');
        $this->addSql('DELETE FROM action_translations WHERE id_languages = 1');
        $this->addSql('DELETE FROM navigation_menu_item_translations WHERE id_languages = 1');
        $this->addSql('DELETE FROM languages WHERE id = 1');

        foreach ([
            ['data_cells', 'id_languages'],
            ['revision_changes', 'id_languages'],
            ['users', 'id_languages'],
            ['page_search_index', 'id_languages'],
            ['action_translations', 'id_languages'],
            ['navigation_menu_item_translations', 'id_languages'],
            ['languages', 'id'],
        ] as [$table, $column]) {
            // Through negative numbers, so no row meets another row's new number on the way.
            $this->addSql("UPDATE {$table} SET {$column} = 0 - {$column} WHERE {$column} > 1");
            $this->addSql("UPDATE {$table} t INNER JOIN tmp_language_map m ON m.old_id = 0 - t.{$column} SET t.{$column} = m.new_id WHERE t.{$column} < 0");
        }
        $this->addSql('ALTER TABLE languages AUTO_INCREMENT = 1');

        // A value that names a language follows the numbering (the CMS default language).
        foreach (['page_properties' => 'id_pages', 'section_properties' => 'id_sections'] as $table => $ownerColumn) {
            $this->addSql(
                "UPDATE {$table} p INNER JOIN fields f ON f.id = p.id_fields "
                . "INNER JOIN field_types ft ON ft.id = f.id_field_types AND ft.name = 'select-language' "
                . 'INNER JOIN tmp_language_map m ON m.old_id = CAST(p.content AS UNSIGNED) '
                . "SET p.content = CAST(m.new_id AS CHAR) WHERE p.content REGEXP '^[0-9]+$'"
            );
        }

        $this->addSql('SET FOREIGN_KEY_CHECKS = 1');

        // The foreign keys of the new tables, checked against the converted rows.
        $this->addSql('ALTER TABLE texts ADD CONSTRAINT fk_texts_id_languages FOREIGN KEY (id_languages) REFERENCES languages (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE section_properties ADD CONSTRAINT fk_section_properties_id_sections FOREIGN KEY (id_sections) REFERENCES sections (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE section_properties ADD CONSTRAINT fk_section_properties_id_fields FOREIGN KEY (id_fields) REFERENCES fields (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE page_properties ADD CONSTRAINT fk_page_properties_id_pages FOREIGN KEY (id_pages) REFERENCES pages (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE page_properties ADD CONSTRAINT fk_page_properties_id_fields FOREIGN KEY (id_fields) REFERENCES fields (id) ON DELETE CASCADE');

        // The legacy language filter reads a cell without a language where it read language 1.
        $this->replaceLanguageFilter(cellsWithoutLanguage: true);

        $this->addSql('DROP TEMPORARY TABLE tmp_language_map');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SET FOREIGN_KEY_CHECKS = 0');

        // --- The language "all" comes back; the other languages move up ------------------------------------------
        foreach (['languages' => 'id', 'data_cells' => 'id_languages', 'revision_changes' => 'id_languages', 'users' => 'id_languages', 'page_search_index' => 'id_languages', 'action_translations' => 'id_languages', 'navigation_menu_item_translations' => 'id_languages'] as $table => $column) {
            $this->addSql("UPDATE {$table} SET {$column} = {$column} + 1 WHERE {$column} IS NOT NULL ORDER BY {$column} DESC");
        }
        $this->addSql("INSERT INTO languages (id, locale, language, csv_separator) VALUES (1, 'all', 'Independent', ',')");
        foreach (['page_properties' => 'id_pages', 'section_properties' => 'id_sections'] as $table => $ownerColumn) {
            $this->addSql(
                "UPDATE {$table} p INNER JOIN fields f ON f.id = p.id_fields "
                . "INNER JOIN field_types ft ON ft.id = f.id_field_types AND ft.name = 'select-language' "
                . "SET p.content = CAST(CAST(p.content AS UNSIGNED) + 1 AS CHAR) WHERE p.content REGEXP '^[0-9]+$'"
            );
        }

        // --- Data cells: the cells without a language are stored under the language 1 again -----------------------
        $this->addSql('UPDATE data_cells SET id_languages = 1 WHERE id_languages IS NULL');
        // The new primary key replaces the unique index in the same statement: the foreign key of `id_data_rows`
        // always has an index to stand on. MySQL refuses to modify and to drop the same column in one statement, so
        // the surrogate `id` goes in the next one.
        $this->addSql(<<<'SQL'
            ALTER TABLE data_cells
              DROP INDEX uq_data_cells_row_col_language,
              DROP language_key,
              MODIFY id BIGINT UNSIGNED NOT NULL,
              DROP PRIMARY KEY,
              MODIFY id_languages INT DEFAULT 1 NOT NULL,
              ADD PRIMARY KEY (id_data_rows, id_data_cols, id_languages)
        SQL);
        $this->addSql('ALTER TABLE data_cells DROP id');

        // --- The sections' columns, the old tables and the old procedure ------------------------------------------
        $this->addSql(<<<'SQL'
            ALTER TABLE sections
              ADD `condition` LONGTEXT DEFAULT NULL,
              ADD data_config LONGTEXT DEFAULT NULL,
              ADD css LONGTEXT DEFAULT NULL,
              ADD css_mobile LONGTEXT DEFAULT NULL,
              ADD debug TINYINT DEFAULT 0
        SQL);
        $this->replaceSectionsProcedure(withSettings: true);

        $this->addSql(<<<'SQL'
            CREATE TABLE sections_fields_translation (
              id_sections INT NOT NULL,
              id_fields INT NOT NULL,
              id_languages INT NOT NULL,
              content LONGTEXT NOT NULL,
              INDEX idx_sections_fields_translation_id_fields (id_fields),
              INDEX idx_sections_fields_translation_id_languages (id_languages),
              PRIMARY KEY (id_sections, id_fields, id_languages)
            ) DEFAULT CHARACTER SET utf8mb3 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE pages_fields_translation (
              id_pages INT NOT NULL,
              id_fields INT NOT NULL,
              id_languages INT NOT NULL,
              content LONGTEXT NOT NULL,
              INDEX idx_pages_fields_translation_id_fields (id_fields),
              INDEX idx_pages_fields_translation_id_languages (id_languages),
              PRIMARY KEY (id_pages, id_fields, id_languages)
            ) DEFAULT CHARACTER SET utf8mb3 ENGINE = InnoDB
        SQL);
        $this->addSql('ALTER TABLE sections_fields_translation ADD CONSTRAINT fk_sections_fields_translation_id_sections FOREIGN KEY (id_sections) REFERENCES sections (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sections_fields_translation ADD CONSTRAINT fk_sections_fields_translation_id_fields FOREIGN KEY (id_fields) REFERENCES fields (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sections_fields_translation ADD CONSTRAINT fk_sections_fields_translation_id_languages FOREIGN KEY (id_languages) REFERENCES languages (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE pages_fields_translation ADD CONSTRAINT fk_pages_fields_translation_id_pages FOREIGN KEY (id_pages) REFERENCES pages (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE pages_fields_translation ADD CONSTRAINT fk_pages_fields_translation_id_fields FOREIGN KEY (id_fields) REFERENCES fields (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE pages_fields_translation ADD CONSTRAINT fk_pages_fields_translation_id_languages FOREIGN KEY (id_languages) REFERENCES languages (id) ON DELETE CASCADE');

        // The texts and properties go back to the old tables (a key that is no field name has no old home).
        $settingNames = "'" . implode("', '", array_map(static fn (array $setting): string => $setting[0], self::SETTINGS)) . "'";
        foreach (['section' => ['sections_fields_translation', 'id_sections', 'sections', 'section_properties'], 'page' => ['pages_fields_translation', 'id_pages', 'pages', 'page_properties']] as $kind => [$table, $ownerColumn, $ownerTable, $propertyTable]) {
            $this->addSql(
                "INSERT INTO {$table} ({$ownerColumn}, id_fields, id_languages, content) "
                . "SELECT t.owner_id, f.id, t.id_languages + 1, t.content FROM texts t "
                . "INNER JOIN fields f ON f.name = t.text_key INNER JOIN {$ownerTable} o ON o.id = t.owner_id WHERE t.owner_kind = '{$kind}'"
            );
            $this->addSql(
                "INSERT INTO {$table} ({$ownerColumn}, id_fields, id_languages, content) "
                . "SELECT p.{$ownerColumn}, p.id_fields, 1, p.content FROM {$propertyTable} p INNER JOIN fields f ON f.id = p.id_fields WHERE f.name NOT IN ({$settingNames})"
            );
        }
        foreach (['condition', 'data_config', 'css', 'css_mobile'] as $column) {
            $this->addSql(
                "UPDATE sections s INNER JOIN section_properties p ON p.id_sections = s.id INNER JOIN fields f ON f.id = p.id_fields AND f.name = '{$column}' SET s.`{$column}` = p.content"
            );
        }
        $this->addSql(
            "UPDATE sections s INNER JOIN section_properties p ON p.id_sections = s.id INNER JOIN fields f ON f.id = p.id_fields AND f.name = 'debug' SET s.debug = IF(p.content IN ('1', 'true', 'on'), 1, 0)"
        );

        $this->addSql('ALTER TABLE languages AUTO_INCREMENT = 1');
        $this->addSql('SET FOREIGN_KEY_CHECKS = 1');

        $this->addSql('DROP TABLE texts');
        $this->addSql('DROP TABLE section_properties');
        $this->addSql('DROP TABLE page_properties');
        // The style links of the five fields go with them (foreign key cascade).
        $this->addSql("DELETE FROM fields WHERE name IN ({$settingNames}) AND id_plugins IS NULL");
        $this->addSql('ALTER TABLE fields CHANGE translatable display TINYINT NOT NULL');

        // The structured fields declare no words in their items any more; the map of option labels is a field again
        // (its old values are not restored: the labels are texts of the options, see `up()`).
        $this->addSql("UPDATE fields SET config = JSON_REMOVE(config, '\$.text_keys') WHERE JSON_CONTAINS_PATH(config, 'one', '\$.text_keys')");
        $this->addSql("INSERT INTO fields (name, id_field_types, display, config, id_plugins) SELECT 'option_labels', ft.id, 1, NULL, NULL FROM field_types ft WHERE ft.name = 'json'");
        foreach (['combobox', 'radio', 'segmented-control', 'select'] as $style) {
            $this->addSql(
                "INSERT INTO rel_fields_styles (id_styles, id_fields, default_value, help, disabled, hidden, title) "
                . "SELECT s.id, f.id, '{}', ?, 0, 0, 'Option labels' FROM styles s INNER JOIN fields f ON f.name = 'option_labels' WHERE s.name = ?",
                [self::OPTION_LABELS_HELP, $style],
            );
        }
        $this->replaceLanguageFilter(cellsWithoutLanguage: false);
    }

    /**
     * Creates `get_page_sections_hierarchical` with or without the five settings (the columns of `sections` that
     * this migration drops).
     */
    private function replaceSectionsProcedure(bool $withSettings): void
    {
        $settingsFirst = $withSettings ? "s.`condition`,\n                        s.css,\n                        s.css_mobile,\n                        s.debug,\n                        s.data_config,\n" : '';
        $settingsSecond = $settingsFirst;
        $settingsOutput = $withSettings ? "`condition`,\n                    css,\n                    css_mobile,\n                    debug,\n                    data_config,\n" : '';

        $this->addSql('DROP PROCEDURE IF EXISTS get_page_sections_hierarchical');
        $this->addSql(<<<SQL
            CREATE PROCEDURE `get_page_sections_hierarchical`(IN page_id INT)
            BEGIN
                WITH RECURSIVE section_hierarchy AS (
                    SELECT
                        s.id,
                        s.`name`,
                        s.id_styles,
                        st.`name` AS style_name,
                        CASE
                            WHEN st.can_have_children = 1 THEN 1
                            WHEN EXISTS (
                                SELECT 1 FROM rel_styles_allowed_relationships sar
                                WHERE sar.id_parent_style = st.id
                            ) THEN 1
                            ELSE 0
                        END AS can_have_children,
                        {$settingsFirst}ps.`position` AS position,
                        0 AS `level`,
                        CAST(s.id AS CHAR(200)) AS `path`
                    FROM rel_pages_sections ps
                    JOIN sections s ON ps.id_sections = s.id
                    JOIN styles st ON s.id_styles = st.id
                    LEFT JOIN rel_sections_hierarchy sh ON s.id = sh.id_child_section
                    WHERE ps.id_pages = page_id
                      AND sh.id_parent_section IS NULL

                    UNION ALL

                    SELECT
                        s.id,
                        s.`name`,
                        s.id_styles,
                        st.`name` AS style_name,
                        CASE
                            WHEN st.can_have_children = 1 THEN 1
                            WHEN EXISTS (
                                SELECT 1 FROM rel_styles_allowed_relationships sar
                                WHERE sar.id_parent_style = st.id
                            ) THEN 1
                            ELSE 0
                        END AS can_have_children,
                        {$settingsSecond}sh.position AS position,
                        h.`level` + 1,
                        CONCAT(h.`path`, ',', s.id) AS `path`
                    FROM section_hierarchy h
                    JOIN rel_sections_hierarchy sh ON h.id = sh.id_parent_section
                    JOIN sections s ON sh.id_child_section = s.id
                    JOIN styles st ON s.id_styles = st.id
                )
                SELECT
                    id,
                    `name` AS section_name,
                    id_styles,
                    style_name,
                    can_have_children,
                    {$settingsOutput}position,
                    `level`,
                    `path`
                FROM section_hierarchy
                ORDER BY `path`, `position`;
            END
        SQL);
    }

    /**
     * Creates the legacy `build_language_filter` function: the language asked for and the cells that belong to every
     * language (the cells of language 1 before this migration, the cells without a language after it).
     */
    private function replaceLanguageFilter(bool $cellsWithoutLanguage): void
    {
        $shared = $cellsWithoutLanguage ? "cell.id_languages IS NULL" : 'cell.id_languages = 1';

        $this->addSql('DROP FUNCTION IF EXISTS build_language_filter');
        $this->addSql(<<<SQL
            CREATE FUNCTION `build_language_filter`(language_id_param INT) RETURNS text CHARSET utf8mb3
                NO SQL
                DETERMINISTIC
            BEGIN
                IF language_id_param > 0 THEN
                    RETURN CONCAT(' AND (cell.id_languages = ', language_id_param, ' OR {$shared}) ');
                END IF;
                RETURN '';
            END
        SQL);
    }
}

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
 * Schema fixes before 1.0 (task `2026-12-11-database-fixes`, part 1):
 *
 *  - No stored procedures or functions (D270, F36): the two still called became repository queries
 *    (`AclRepository::getUserAcl()`, `SectionRepository::fetchSectionsHierarchicalByPageId()`); all eleven are dropped.
 *  - One charset and collation (D269, F651): every table is converted to `utf8mb4` / `utf8mb4_0900_ai_ci`, the
 *    default of `doctrine.yaml`; `texts.text_key` keeps the `ascii_bin` its entity names.
 *  - No cascading key from data, history, users or audit to a language or a catalogue lookup (F650): those keys are
 *    `RESTRICT`; `role_data_access.id_resource_types` keeps its cascade (a plugin sync removes its grants with its
 *    resource type). `data_rows.id_users` gets the key `fk_data_rows_id_users` (rule 2.11).
 *  - Languages are marked, not removed (D267): the deleted marker and `locale_live`, unique among live languages.
 *  - A live data table name is unique (F652): `data_tables.name_live` with `uq_data_tables_name_live`.
 *  - Refresh tokens are stored as SHA-256 (F653): `token_hash CHAR(64)`, unique. The stored values are clear-text
 *    tokens, so the rows are deleted (rule 8.4: no data is kept before 1.0).
 *
 * Created with `doctrine:migrations:generate`; the key changes are the output of `doctrine:schema:update --dump-sql`
 * with the keys named by schema rule 2, the generated columns written by hand.
 */
final class Version20261211235651 extends AbstractMigration
{
    private const ROUTINES = [
        'PROCEDURE' => [
            'get_data_table_all_languages',
            'get_data_table_filtered',
            'get_data_table_for_user_groups',
            'get_page_sections_hierarchical',
            'get_user_acl',
        ],
        'FUNCTION' => [
            'build_dynamic_columns',
            'build_dynamic_columns_with_selection',
            'build_exclude_deleted_filter',
            'build_language_filter',
            'build_time_period_filter',
            'convert_entry_date_timezone',
        ],
    ];

    /**
     * The keys whose cascade becomes RESTRICT: table, column, referenced table.
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private const CATALOGUE_KEYS = [
        ['assets', 'id_asset_types', 'lookups'],
        ['data_cells', 'id_languages', 'languages'],
        ['pages', 'id_page_access_types', 'lookups'],
        ['page_search_index', 'id_languages', 'languages'],
        ['revision_changes', 'id_languages', 'languages'],
        ['texts', 'id_languages', 'languages'],
        ['transactions', 'id_transaction_types', 'lookups'],
        ['transactions', 'id_transaction_by', 'lookups'],
        ['users', 'id_user_types', 'lookups'],
        ['users', 'id_status', 'lookups'],
        ['users', 'id_languages', 'languages'],
        ['users', 'id_timezones', 'lookups'],
    ];

    public function getDescription(): string
    {
        return 'One charset (D269), no cascading catalogue keys (F650), marked languages (D267), live table names (F652), hashed refresh tokens (F653), no stored procedures (D270)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('SET FOREIGN_KEY_CHECKS = 0');

        // --- No stored routines (D270) ------------------------------------------------------------------------------
        foreach (self::ROUTINES as $type => $names) {
            foreach ($names as $name) {
                $this->addSql(sprintf('DROP %s IF EXISTS %s', $type, $name));
            }
        }

        // --- One charset and collation (D269) -----------------------------------------------------------------------
        $tables = $this->connection->fetchFirstColumn(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name <> 'doctrine_migration_versions' ORDER BY table_name"
        );
        foreach ($tables as $table) {
            $this->addSql(sprintf('ALTER TABLE `%s` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci', (string) $table));
        }
        $this->addSql('ALTER TABLE texts MODIFY text_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
        $this->addSql('ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');

        // --- No cascading key to a language or a catalogue lookup (F650) --------------------------------------------
        foreach (self::CATALOGUE_KEYS as [$table, $column, $referenced]) {
            $this->replaceForeignKey($table, $column, $referenced, 'RESTRICT');
        }
        $this->addSql('ALTER TABLE data_rows ADD CONSTRAINT fk_data_rows_id_users FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE RESTRICT');

        // --- A live data table name is unique (F652) ----------------------------------------------------------------
        $this->addSql('ALTER TABLE data_tables ADD name_live VARCHAR(100) GENERATED ALWAYS AS (IF(deleted_at IS NULL, name, NULL)) STORED');
        $this->addSql('CREATE UNIQUE INDEX uq_data_tables_name_live ON data_tables (name_live)');

        // --- Languages are marked, not removed (D267) ---------------------------------------------------------------
        $this->addSql('ALTER TABLE languages ADD deleted_at DATETIME DEFAULT NULL, ADD id_deleted_by_users INT DEFAULT NULL');
        $this->addSql('ALTER TABLE languages ADD locale_live VARCHAR(5) GENERATED ALWAYS AS (IF(deleted_at IS NULL, locale, NULL)) STORED');
        $this->addSql('DROP INDEX uq_languages_locale ON languages');
        $this->addSql('CREATE UNIQUE INDEX uq_languages_locale_live ON languages (locale_live)');
        $this->addSql('CREATE INDEX idx_languages_id_deleted_by_users ON languages (id_deleted_by_users)');
        $this->addSql('ALTER TABLE languages ADD CONSTRAINT fk_languages_id_deleted_by_users FOREIGN KEY (id_deleted_by_users) REFERENCES users (id) ON DELETE SET NULL');

        // --- Refresh tokens are stored hashed (F653) ----------------------------------------------------------------
        $this->addSql('DELETE FROM refresh_tokens');
        $this->addSql('ALTER TABLE refresh_tokens MODIFY token_hash CHAR(64) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_refresh_tokens_token_hash ON refresh_tokens (token_hash)');

        $this->addSql('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function down(Schema $schema): void
    {
        // The charset is not converted back and the routines are not re-created: no code calls them, and up() drops
        // them with IF EXISTS and converts every table again, so it is idempotent for both.
        $this->addSql('SET FOREIGN_KEY_CHECKS = 0');

        $this->addSql('DROP INDEX uq_refresh_tokens_token_hash ON refresh_tokens');
        $this->addSql('ALTER TABLE refresh_tokens MODIFY token_hash VARCHAR(255) NOT NULL');

        $this->addSql('ALTER TABLE languages DROP FOREIGN KEY fk_languages_id_deleted_by_users');
        $this->addSql('DROP INDEX idx_languages_id_deleted_by_users ON languages');
        $this->addSql('DROP INDEX uq_languages_locale_live ON languages');
        $this->addSql('ALTER TABLE languages DROP locale_live');
        $this->addSql('ALTER TABLE languages DROP deleted_at, DROP id_deleted_by_users');
        $this->addSql('CREATE UNIQUE INDEX uq_languages_locale ON languages (locale)');

        $this->addSql('DROP INDEX uq_data_tables_name_live ON data_tables');
        $this->addSql('ALTER TABLE data_tables DROP name_live');

        $this->addSql('ALTER TABLE data_rows DROP FOREIGN KEY fk_data_rows_id_users');
        foreach (self::CATALOGUE_KEYS as [$table, $column, $referenced]) {
            $this->replaceForeignKey($table, $column, $referenced, 'CASCADE');
        }

        $this->addSql('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function replaceForeignKey(string $table, string $column, string $referenced, string $onDelete): void
    {
        $name = sprintf('fk_%s_%s', $table, $column);
        $this->addSql(sprintf('ALTER TABLE %s DROP FOREIGN KEY %s', $table, $name));
        $this->addSql(sprintf(
            'ALTER TABLE %s ADD CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (id) ON DELETE %s',
            $table,
            $name,
            $column,
            $referenced,
            $onDelete,
        ));
    }
}

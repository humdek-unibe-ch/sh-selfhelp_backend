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
 * Revision journal (contract C2), deleted marker (C3), page reference (C15) and the removal of the
 * history-erasing cascades (F284, F341, F357). Part 1 of the December 2026 revision rework.
 *
 *  - `revisions`, `revision_values`, `revision_changes` replace `data_revisions`, `data_revision_values` and
 *    `data_revision_changes`. One header table for every kind of versioned item (for now the records of the
 *    generic data store), with who (actor, the administrator behind an impersonation, the owner), through which
 *    door, in which kind of actor (`actor_kind`), by which scheduled job, by which software (`writer`), for which
 *    content (`content_ref`) and page version (`page_ref`). No foreign key from a header to the versioned item:
 *    history is erased by `scope_key`, on purpose. The old tables are dropped; **no data is copied** (rule 8.4:
 *    before 1.0 every environment starts from a brand-new database).
 *  - Lookup entries `publish`, `unpublish` and `mark_deleted` in `dataRevisionOperations`, for the kinds that part 2
 *    and 3 move onto the journal.
 *  - `deleted_at` and `id_deleted_by_users` on `actions`, `pages`, `assets`, `assets_folders`, `groups`, `roles`,
 *    `data_tables`, `data_cols`, `data_rows` and `cms_apps`. The two composite indexes of `data_rows` carry
 *    `deleted_at` instead of the trigger type, so "not deleted" is answered from the index. Nothing is back-filled:
 *    a record deleted before this migration keeps its trigger type `deleted` and no marker.
 *  - `data_rows.page_ref` and `data_access_audits.record_ref`.
 *  - The foreign keys that erased history as a side effect become RESTRICT: `scheduled_jobs.id_actions`,
 *    `id_data_tables`, `id_data_rows`, `id_job_types`, `id_job_status` and `actions.id_action_trigger_types`,
 *    `id_data_tables`. `scheduled_jobs.id_users` stays CASCADE. Whoever erases on purpose (a user's data, a data
 *    table, an action, a plugin purge) deletes the jobs and actions explicitly.
 *
 * `down()` restores the old tables (empty), the old keys and cascades, and removes the lookup entries; the
 * journal and every marker are lost with it, as for every table a migration creates.
 * Generated with `doctrine:migrations:diff`, then renamed to the repository's naming rules and completed by hand.
 */
final class Version20261128000042 extends AbstractMigration
{
    /** The kinds that carry the deleted marker (contract C3). */
    private const DELETED_MARKER_TABLES = [
        'actions',
        'pages',
        'assets',
        'assets_folders',
        'groups',
        'roles',
        'data_tables',
        'data_cols',
        'data_rows',
        'cms_apps',
    ];

    public function getDescription(): string
    {
        return 'Revision journal (C2), deleted marker (C3), page_ref (C15), RESTRICT instead of history-erasing cascades (F284, F341).';
    }

    public function up(Schema $schema): void
    {
        // The operations of the kinds that move onto the journal in the next parts.
        $this->addSql(
            'INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) VALUES '
            . "('dataRevisionOperations', 'publish', 'Published', 'A version of the item went live'), "
            . "('dataRevisionOperations', 'unpublish', 'Unpublished', 'The item was taken offline'), "
            . "('dataRevisionOperations', 'mark_deleted', 'Marked deleted', 'The item was marked deleted (it is hidden and can be restored)')"
        );

        // --- The journal -------------------------------------------------------------------------------------
        $this->addSql(<<<'SQL'
            CREATE TABLE revisions (
              id BIGINT AUTO_INCREMENT NOT NULL,
              kind VARCHAR(64) NOT NULL,
              item_id BIGINT NOT NULL,
              version INT NOT NULL,
              scope_key VARCHAR(191) NOT NULL,
              created_at DATETIME NOT NULL,
              actor_kind VARCHAR(16) NOT NULL,
              writer VARCHAR(191) NOT NULL,
              content_ref VARCHAR(191) DEFAULT NULL,
              page_ref VARCHAR(191) DEFAULT NULL,
              membership_ref VARCHAR(191) DEFAULT NULL,
              random_seed VARCHAR(191) DEFAULT NULL,
              restored_from_version INT DEFAULT NULL,
              is_checkpoint TINYINT DEFAULT 0 NOT NULL,
              label VARCHAR(255) DEFAULT NULL,
              published_at DATETIME DEFAULT NULL,
              hidden_at DATETIME DEFAULT NULL,
              id_users INT DEFAULT NULL,
              id_impersonating_users INT DEFAULT NULL,
              id_owner_users INT DEFAULT NULL,
              id_sources INT NOT NULL,
              id_operations INT NOT NULL,
              id_transactions INT DEFAULT NULL,
              id_scheduled_jobs INT DEFAULT NULL,
              INDEX idx_revisions_kind_item_created_at (kind, item_id, created_at),
              INDEX idx_revisions_id_owner_users_created_at (id_owner_users, created_at),
              INDEX idx_revisions_scope_key (scope_key),
              INDEX idx_revisions_id_users (id_users),
              INDEX idx_revisions_id_impersonating_users (id_impersonating_users),
              INDEX idx_revisions_id_owner_users (id_owner_users),
              INDEX idx_revisions_id_sources (id_sources),
              INDEX idx_revisions_id_operations (id_operations),
              INDEX idx_revisions_id_transactions (id_transactions),
              INDEX idx_revisions_id_scheduled_jobs (id_scheduled_jobs),
              UNIQUE INDEX uq_revisions_kind_item_version (kind, item_id, version),
              PRIMARY KEY (id),
              CONSTRAINT fk_revisions_id_users FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE SET NULL,
              CONSTRAINT fk_revisions_id_impersonating_users FOREIGN KEY (id_impersonating_users) REFERENCES users (id) ON DELETE SET NULL,
              CONSTRAINT fk_revisions_id_owner_users FOREIGN KEY (id_owner_users) REFERENCES users (id) ON DELETE SET NULL,
              CONSTRAINT fk_revisions_id_sources FOREIGN KEY (id_sources) REFERENCES lookups (id),
              CONSTRAINT fk_revisions_id_operations FOREIGN KEY (id_operations) REFERENCES lookups (id),
              CONSTRAINT fk_revisions_id_transactions FOREIGN KEY (id_transactions) REFERENCES transactions (id) ON DELETE SET NULL,
              CONSTRAINT fk_revisions_id_scheduled_jobs FOREIGN KEY (id_scheduled_jobs) REFERENCES scheduled_jobs (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE revision_values (
              id BIGINT AUTO_INCREMENT NOT NULL,
              scope_key VARCHAR(191) NOT NULL,
              content_hash CHAR(64) NOT NULL,
              byte_length INT NOT NULL,
              encoding_version SMALLINT DEFAULT 1 NOT NULL,
              content LONGTEXT NOT NULL,
              INDEX idx_revision_values_scope_key_content_hash (scope_key, content_hash),
              PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE revision_changes (
              id BIGINT AUTO_INCREMENT NOT NULL,
              path VARCHAR(255) NOT NULL,
              label VARCHAR(255) DEFAULT NULL,
              is_snapshot TINYINT DEFAULT 0 NOT NULL,
              id_revisions BIGINT NOT NULL,
              id_languages INT DEFAULT NULL,
              id_before_values BIGINT DEFAULT NULL,
              id_after_values BIGINT DEFAULT NULL,
              INDEX idx_revision_changes_id_revisions (id_revisions),
              INDEX idx_revision_changes_id_languages (id_languages),
              INDEX idx_revision_changes_id_before_values (id_before_values),
              INDEX idx_revision_changes_id_after_values (id_after_values),
              PRIMARY KEY (id),
              CONSTRAINT fk_revision_changes_id_revisions FOREIGN KEY (id_revisions) REFERENCES revisions (id) ON DELETE CASCADE,
              CONSTRAINT fk_revision_changes_id_languages FOREIGN KEY (id_languages) REFERENCES languages (id) ON DELETE CASCADE,
              CONSTRAINT fk_revision_changes_id_before_values FOREIGN KEY (id_before_values) REFERENCES revision_values (id),
              CONSTRAINT fk_revision_changes_id_after_values FOREIGN KEY (id_after_values) REFERENCES revision_values (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);

        // --- The old history tables go; nothing is copied (rule 8.4) -----------------------------------------
        $this->addSql('DROP TABLE data_revision_changes');
        $this->addSql('DROP TABLE data_revision_values');
        $this->addSql('DROP TABLE data_revisions');

        // --- The deleted marker (C3) -------------------------------------------------------------------------
        foreach (self::DELETED_MARKER_TABLES as $table) {
            $this->addSql(sprintf(
                'ALTER TABLE `%1$s` ADD deleted_at DATETIME DEFAULT NULL, ADD id_deleted_by_users INT DEFAULT NULL,'
                . ' ADD INDEX idx_%1$s_id_deleted_by_users (id_deleted_by_users),'
                . ' ADD CONSTRAINT fk_%1$s_id_deleted_by_users FOREIGN KEY (id_deleted_by_users) REFERENCES users (id) ON DELETE SET NULL',
                $table,
            ));
        }

        // The "not deleted" condition is answered from the index: `deleted_at` replaces the trigger type in both.
        $this->addSql('DROP INDEX idx_data_rows_table_timestamp ON data_rows');
        $this->addSql('DROP INDEX idx_data_rows_table_user_timestamp ON data_rows');
        $this->addSql('ALTER TABLE data_rows ADD page_ref VARCHAR(191) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_data_rows_table_timestamp ON data_rows (id_data_tables, timestamp, id, deleted_at)');
        $this->addSql('CREATE INDEX idx_data_rows_table_user_timestamp ON data_rows (id_data_tables, id_users, timestamp, id, deleted_at)');

        // The version of the record a refusal of a record read or export was about (F26).
        $this->addSql('ALTER TABLE data_access_audits ADD record_ref VARCHAR(191) DEFAULT NULL');

        // --- No cascade erases history as a side effect (F284, F341) -----------------------------------------
        $this->addSql(
            'ALTER TABLE scheduled_jobs DROP FOREIGN KEY fk_scheduled_jobs_id_actions, DROP FOREIGN KEY fk_scheduled_jobs_id_data_tables,'
            . ' DROP FOREIGN KEY fk_scheduled_jobs_id_data_rows, DROP FOREIGN KEY fk_scheduled_jobs_id_job_types,'
            . ' DROP FOREIGN KEY fk_scheduled_jobs_id_job_status'
        );
        $this->addSql(
            'ALTER TABLE scheduled_jobs'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_actions FOREIGN KEY (id_actions) REFERENCES actions (id) ON DELETE RESTRICT,'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_data_tables FOREIGN KEY (id_data_tables) REFERENCES data_tables (id) ON DELETE RESTRICT,'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_data_rows FOREIGN KEY (id_data_rows) REFERENCES data_rows (id) ON DELETE RESTRICT,'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_job_types FOREIGN KEY (id_job_types) REFERENCES lookups (id) ON DELETE RESTRICT,'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_job_status FOREIGN KEY (id_job_status) REFERENCES lookups (id) ON DELETE RESTRICT'
        );
        $this->addSql(
            'ALTER TABLE actions DROP FOREIGN KEY fk_actions_id_action_trigger_types, DROP FOREIGN KEY fk_actions_id_data_tables'
        );
        $this->addSql(
            'ALTER TABLE actions'
            . ' ADD CONSTRAINT fk_actions_id_action_trigger_types FOREIGN KEY (id_action_trigger_types) REFERENCES lookups (id) ON DELETE RESTRICT,'
            . ' ADD CONSTRAINT fk_actions_id_data_tables FOREIGN KEY (id_data_tables) REFERENCES data_tables (id) ON DELETE RESTRICT'
        );
    }

    public function down(Schema $schema): void
    {
        // --- The cascades come back --------------------------------------------------------------------------
        $this->addSql(
            'ALTER TABLE actions DROP FOREIGN KEY fk_actions_id_action_trigger_types, DROP FOREIGN KEY fk_actions_id_data_tables'
        );
        $this->addSql(
            'ALTER TABLE actions'
            . ' ADD CONSTRAINT fk_actions_id_action_trigger_types FOREIGN KEY (id_action_trigger_types) REFERENCES lookups (id) ON DELETE CASCADE,'
            . ' ADD CONSTRAINT fk_actions_id_data_tables FOREIGN KEY (id_data_tables) REFERENCES data_tables (id) ON DELETE CASCADE'
        );
        $this->addSql(
            'ALTER TABLE scheduled_jobs DROP FOREIGN KEY fk_scheduled_jobs_id_actions, DROP FOREIGN KEY fk_scheduled_jobs_id_data_tables,'
            . ' DROP FOREIGN KEY fk_scheduled_jobs_id_data_rows, DROP FOREIGN KEY fk_scheduled_jobs_id_job_types,'
            . ' DROP FOREIGN KEY fk_scheduled_jobs_id_job_status'
        );
        $this->addSql(
            'ALTER TABLE scheduled_jobs'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_actions FOREIGN KEY (id_actions) REFERENCES actions (id) ON DELETE CASCADE,'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_data_tables FOREIGN KEY (id_data_tables) REFERENCES data_tables (id) ON DELETE CASCADE,'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_data_rows FOREIGN KEY (id_data_rows) REFERENCES data_rows (id) ON DELETE CASCADE,'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_job_types FOREIGN KEY (id_job_types) REFERENCES lookups (id) ON DELETE CASCADE,'
            . ' ADD CONSTRAINT fk_scheduled_jobs_id_job_status FOREIGN KEY (id_job_status) REFERENCES lookups (id) ON DELETE CASCADE'
        );

        $this->addSql('ALTER TABLE data_access_audits DROP record_ref');

        // The old indexes carry the trigger type again, then the markers go.
        $this->addSql('DROP INDEX idx_data_rows_table_timestamp ON data_rows');
        $this->addSql('DROP INDEX idx_data_rows_table_user_timestamp ON data_rows');
        $this->addSql('ALTER TABLE data_rows DROP page_ref');
        foreach (self::DELETED_MARKER_TABLES as $table) {
            $this->addSql(sprintf('ALTER TABLE `%1$s` DROP FOREIGN KEY fk_%1$s_id_deleted_by_users', $table));
            $this->addSql(sprintf('ALTER TABLE `%1$s` DROP INDEX idx_%1$s_id_deleted_by_users', $table));
            $this->addSql(sprintf('ALTER TABLE `%1$s` DROP deleted_at, DROP id_deleted_by_users', $table));
        }
        $this->addSql('CREATE INDEX idx_data_rows_table_timestamp ON data_rows (id_data_tables, timestamp, id, id_action_trigger_types)');
        $this->addSql('CREATE INDEX idx_data_rows_table_user_timestamp ON data_rows (id_data_tables, id_users, timestamp, id, id_action_trigger_types)');

        // --- The old history tables come back, empty ---------------------------------------------------------
        $this->addSql('CREATE TABLE data_revisions (id BIGINT AUTO_INCREMENT NOT NULL, version INT NOT NULL, created_at DATETIME NOT NULL, restored_from_version INT DEFAULT NULL, is_checkpoint TINYINT DEFAULT 0 NOT NULL, schema_version SMALLINT DEFAULT 1 NOT NULL, content_ref VARCHAR(191) DEFAULT NULL, id_data_rows INT NOT NULL, id_data_tables INT NOT NULL, id_users INT DEFAULT NULL, id_impersonating_users INT DEFAULT NULL, id_operations INT NOT NULL, id_sources INT NOT NULL, id_transactions INT DEFAULT NULL, INDEX IDX_61E62B331F18364 (id_data_rows), INDEX IDX_61E62B3FCABFECF (id_data_tables), INDEX IDX_61E62B3FA06E4D9 (id_users), INDEX IDX_61E62B3F0E4F513 (id_impersonating_users), INDEX IDX_61E62B38D9ED39F (id_operations), INDEX IDX_61E62B3CC0CC82 (id_sources), INDEX IDX_61E62B3C9696F3E (id_transactions), INDEX idx_data_revisions_table_time (id_data_tables, created_at), UNIQUE INDEX uq_data_revisions_row_version (id_data_rows, version), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('CREATE TABLE data_revision_changes (id BIGINT AUTO_INCREMENT NOT NULL, field_key VARCHAR(255) NOT NULL, field_label VARCHAR(255) DEFAULT NULL, is_snapshot TINYINT DEFAULT 0 NOT NULL, id_data_revisions BIGINT NOT NULL, id_data_cols INT DEFAULT NULL, id_languages INT NOT NULL, id_before_values BIGINT DEFAULT NULL, id_after_values BIGINT DEFAULT NULL, INDEX IDX_20E3427770627804 (id_data_cols), INDEX IDX_20E3427720E4EF5E (id_languages), INDEX IDX_20E34277EF29D1FB (id_before_values), INDEX IDX_20E34277A59CCFE (id_after_values), INDEX idx_data_revision_changes_revision (id_data_revisions), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('CREATE TABLE data_revision_values (id BIGINT AUTO_INCREMENT NOT NULL, content_hash CHAR(64) NOT NULL, byte_length INT NOT NULL, encoding_version SMALLINT DEFAULT 1 NOT NULL, content LONGTEXT NOT NULL, id_data_rows INT NOT NULL, INDEX IDX_F95D06E631F18364 (id_data_rows), INDEX idx_data_revision_values_row_hash (id_data_rows, content_hash), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB');
        $this->addSql('ALTER TABLE data_revisions ADD CONSTRAINT FK_61E62B331F18364 FOREIGN KEY (id_data_rows) REFERENCES data_rows (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE data_revisions ADD CONSTRAINT FK_61E62B3FCABFECF FOREIGN KEY (id_data_tables) REFERENCES data_tables (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE data_revisions ADD CONSTRAINT FK_61E62B3FA06E4D9 FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE data_revisions ADD CONSTRAINT FK_61E62B3F0E4F513 FOREIGN KEY (id_impersonating_users) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE data_revisions ADD CONSTRAINT FK_61E62B38D9ED39F FOREIGN KEY (id_operations) REFERENCES lookups (id)');
        $this->addSql('ALTER TABLE data_revisions ADD CONSTRAINT FK_61E62B3CC0CC82 FOREIGN KEY (id_sources) REFERENCES lookups (id)');
        $this->addSql('ALTER TABLE data_revisions ADD CONSTRAINT FK_61E62B3C9696F3E FOREIGN KEY (id_transactions) REFERENCES transactions (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE data_revision_changes ADD CONSTRAINT FK_20E342773B78DFB5 FOREIGN KEY (id_data_revisions) REFERENCES data_revisions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE data_revision_changes ADD CONSTRAINT FK_20E3427770627804 FOREIGN KEY (id_data_cols) REFERENCES data_cols (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE data_revision_changes ADD CONSTRAINT FK_20E3427720E4EF5E FOREIGN KEY (id_languages) REFERENCES languages (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE data_revision_changes ADD CONSTRAINT FK_20E34277EF29D1FB FOREIGN KEY (id_before_values) REFERENCES data_revision_values (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE data_revision_changes ADD CONSTRAINT FK_20E34277A59CCFE FOREIGN KEY (id_after_values) REFERENCES data_revision_values (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE data_revision_values ADD CONSTRAINT FK_F95D06E631F18364 FOREIGN KEY (id_data_rows) REFERENCES data_rows (id) ON DELETE CASCADE');

        // --- The journal goes (children first) ---------------------------------------------------------------
        $this->addSql('DROP TABLE revision_changes');
        $this->addSql('DROP TABLE revision_values');
        $this->addSql('DROP TABLE revisions');

        $this->addSql(
            "DELETE FROM lookups WHERE type_code = 'dataRevisionOperations' AND lookup_code IN ('publish', 'unpublish', 'mark_deleted')"
        );
    }
}

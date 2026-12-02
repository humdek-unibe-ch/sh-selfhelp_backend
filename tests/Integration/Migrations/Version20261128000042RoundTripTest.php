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
 * Round-trip for Version20261128000042 (revision journal C2, deleted marker C3, page_ref C15 and the
 * removal of the history-erasing cascades F284 / F341).
 *
 * `up()` creates the journal tables and drops the old history tables, adds the deleted marker to the ten
 * kinds, adds `data_rows.page_ref` and `data_access_audits.record_ref`, and turns the foreign keys of
 * `scheduled_jobs` and `actions` that erased history into RESTRICT (`scheduled_jobs.id_users` stays
 * CASCADE). `down()` restores every one of them. Nothing is copied in either direction.
 */
#[Group('migration')]
final class Version20261128000042RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\Version20261128000042';

    /** The kinds that carry the deleted marker. */
    private const MARKED_TABLES = [
        'actions', 'pages', 'assets', 'assets_folders', 'groups', 'roles', 'data_tables', 'data_cols', 'data_rows', 'cms_apps',
    ];

    /** @var array<string, list<string>> The foreign keys that must not cascade after up(). */
    private const RESTRICTED = [
        'scheduled_jobs' => ['id_actions', 'id_data_tables', 'id_data_rows', 'id_job_types', 'id_job_status'],
        'actions' => ['id_action_trigger_types', 'id_data_tables'],
    ];

    public function testTheJournalTheMarkerAndTheRestrictedKeysComeAndGo(): void
    {
        $this->migrate(self::VERSION);

        $this->assertUpState();

        // A journal row exists when the migration goes down: the tables are dropped with it, nothing blocks.
        $this->execSql(
            'INSERT INTO revisions (kind, item_id, version, scope_key, created_at, actor_kind, writer, id_sources, id_operations)'
            . " VALUES ('record', 1, 1, 'record:1', NOW(), 'user', 'core@qa',"
            . " (SELECT id FROM lookups WHERE type_code = 'dataRevisionSources' AND lookup_code = 'form'),"
            . " (SELECT id FROM lookups WHERE type_code = 'dataRevisionOperations' AND lookup_code = 'create'))"
        );
        self::assertSame(1, $this->queryInt('SELECT COUNT(*) FROM revisions'), 'Setup: one journal row.');

        $this->migrate('prev'); // down()
        $this->assertDownState();

        $this->migrate(self::VERSION); // up() again
        $this->assertUpState();
        self::assertSame(0, $this->queryInt('SELECT COUNT(*) FROM revisions'), 'up(): the journal starts empty, nothing is copied.');

        $this->migrate('latest');
        $this->assertSchemaInSync('after round-trip of ' . self::VERSION);
    }

    /** No cascade of step 5 remains and the user link of a job still cascades (the user's own jobs go with the user). */
    public function testNoHistoryErasingCascadeRemainsAfterUp(): void
    {
        $this->migrate(self::VERSION);

        foreach (self::RESTRICTED as $table => $columns) {
            self::assertSame(
                0,
                $this->cascadingKeys($table, $columns),
                sprintf('%s.%s must not be ON DELETE CASCADE after up().', $table, implode(' / ', $columns))
            );
            self::assertSame(
                count($columns),
                $this->restrictingKeys($table, $columns),
                sprintf('%s.%s must be RESTRICT after up().', $table, implode(' / ', $columns))
            );
        }
        self::assertSame(
            1,
            $this->cascadingKeys('scheduled_jobs', ['id_users']),
            'scheduled_jobs.id_users stays CASCADE: a user\'s own jobs are removed with the user.'
        );
    }

    private function assertUpState(): void
    {
        foreach (['revisions', 'revision_values', 'revision_changes'] as $table) {
            self::assertSame(1, $this->tableCount($table), sprintf('up(): %s exists.', $table));
        }
        foreach (['data_revisions', 'data_revision_values', 'data_revision_changes'] as $table) {
            self::assertSame(0, $this->tableCount($table), sprintf('up(): the old table %s is gone.', $table));
        }
        self::assertSame(
            3,
            $this->queryInt(
                "SELECT COUNT(*) FROM lookups WHERE type_code = 'dataRevisionOperations'"
                . " AND lookup_code IN ('publish', 'unpublish', 'mark_deleted')"
            ),
            'up(): the three operation lookups exist.'
        );

        foreach (self::MARKED_TABLES as $table) {
            self::assertSame(1, $this->columnCount($table, 'deleted_at', 'datetime'), sprintf('up(): %s.deleted_at exists.', $table));
            self::assertSame(1, $this->columnCount($table, 'id_deleted_by_users', 'int'), sprintf('up(): %s.id_deleted_by_users exists.', $table));
            self::assertSame(
                1,
                $this->queryInt(
                    'SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()'
                    . " AND table_name = '{$table}' AND constraint_name = 'fk_{$table}_id_deleted_by_users'"
                    . " AND delete_rule = 'SET NULL' AND referenced_table_name = 'users'"
                ),
                sprintf('up(): %s.id_deleted_by_users is a foreign key to users that is set to NULL when the user goes.', $table)
            );
        }

        self::assertSame(1, $this->columnCount('data_rows', 'page_ref', 'varchar'), 'up(): data_rows.page_ref exists.');
        self::assertSame(1, $this->columnCount('data_access_audits', 'record_ref', 'varchar'), 'up(): data_access_audits.record_ref exists.');
        foreach (['idx_data_rows_table_timestamp', 'idx_data_rows_table_user_timestamp'] as $index) {
            self::assertSame(
                1,
                $this->queryInt(
                    'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE()'
                    . " AND table_name = 'data_rows' AND index_name = '{$index}' AND column_name = 'deleted_at'"
                ),
                sprintf('up(): %s ends with deleted_at.', $index)
            );
        }

        foreach (self::RESTRICTED as $table => $columns) {
            self::assertSame(0, $this->cascadingKeys($table, $columns), sprintf('up(): %s has no history-erasing cascade.', $table));
        }
        self::assertSame(
            2,
            $this->queryInt(
                'SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()'
                . " AND table_name = 'revision_changes' AND delete_rule = 'CASCADE'"
            ),
            'up(): a revision change goes with its revision and with its language.'
        );
    }

    private function assertDownState(): void
    {
        foreach (['revisions', 'revision_values', 'revision_changes'] as $table) {
            self::assertSame(0, $this->tableCount($table), sprintf('down(): %s is gone.', $table));
        }
        foreach (['data_revisions', 'data_revision_values', 'data_revision_changes'] as $table) {
            self::assertSame(1, $this->tableCount($table), sprintf('down(): the old table %s is back.', $table));
        }
        self::assertSame(
            0,
            $this->queryInt(
                "SELECT COUNT(*) FROM lookups WHERE type_code = 'dataRevisionOperations'"
                . " AND lookup_code IN ('publish', 'unpublish', 'mark_deleted')"
            ),
            'down(): the three operation lookups are removed.'
        );

        foreach (self::MARKED_TABLES as $table) {
            self::assertSame(0, $this->columnCount($table, 'deleted_at', 'datetime'), sprintf('down(): %s.deleted_at is gone.', $table));
            self::assertSame(0, $this->columnCount($table, 'id_deleted_by_users', 'int'), sprintf('down(): %s.id_deleted_by_users is gone.', $table));
        }
        self::assertSame(0, $this->columnCount('data_rows', 'page_ref', 'varchar'), 'down(): data_rows.page_ref is gone.');
        self::assertSame(0, $this->columnCount('data_access_audits', 'record_ref', 'varchar'), 'down(): data_access_audits.record_ref is gone.');

        foreach (self::RESTRICTED as $table => $columns) {
            self::assertSame(
                count($columns),
                $this->cascadingKeys($table, $columns),
                sprintf('down(): %s cascades again.', $table)
            );
        }
    }

    private function tableCount(string $table): int
    {
        return $this->queryInt(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '{$table}'"
        );
    }

    private function columnCount(string $table, string $column, string $dataType): int
    {
        return $this->queryInt(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()'
            . " AND table_name = '{$table}' AND column_name = '{$column}' AND data_type = '{$dataType}' AND is_nullable = 'YES'"
        );
    }

    /** @param list<string> $columns */
    private function cascadingKeys(string $table, array $columns): int
    {
        return $this->keysWithRule($table, $columns, 'CASCADE');
    }

    /** @param list<string> $columns */
    private function restrictingKeys(string $table, array $columns): int
    {
        return $this->keysWithRule($table, $columns, 'RESTRICT');
    }

    /**
     * Number of distinct foreign keys of `$table` on one of `$columns` with the given ON DELETE rule.
     *
     * @param list<string> $columns
     */
    private function keysWithRule(string $table, array $columns, string $rule): int
    {
        $list = implode(', ', array_map(static fn (string $column): string => "'{$column}'", $columns));

        return $this->queryInt(
            'SELECT COUNT(DISTINCT rc.constraint_name) FROM information_schema.referential_constraints rc'
            . ' JOIN information_schema.key_column_usage k ON k.constraint_schema = rc.constraint_schema'
            . ' AND k.constraint_name = rc.constraint_name AND k.table_name = rc.table_name'
            . " WHERE rc.constraint_schema = DATABASE() AND rc.table_name = '{$table}'"
            . " AND k.column_name IN ({$list}) AND rc.delete_rule = '{$rule}'"
        );
    }
}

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
 * Round-trip for Version20261128064938 (pages, assets, groups, roles, memberships and tables on the journal:
 * the live copy of a published page F362, names unique among live items C3, test users C11, excluded records C12
 * and the routes of the restore, history, erase and exclude endpoints).
 *
 * `up()` replaces `pages.id_published_page_versions` and the table `page_versions` with `pages.published_json` and
 * `pages.published_version`, moves the unique names of pages, roles, CMS apps and data columns onto generated
 * "live name" columns, adds the user and record columns and the sixteen routes, and makes `get_user_acl` leave out
 * marked pages and groups. `down()` restores each of them. Nothing is copied in either direction.
 */
#[Group('migration')]
final class Version20261128064938RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\Version20261128064938';

    /** @var list<string> The routes the migration registers, each with its one permission. */
    private const ROUTES = [
        'admin_pages_restore', 'admin_pages_access_history', 'admin_assets_restore', 'admin_assets_history',
        'admin_asset_folders_restore', 'admin_groups_restore', 'admin_groups_history', 'admin_roles_restore',
        'admin_roles_history', 'admin_users_memberships_history', 'admin_cms_apps_restore', 'admin_data_table_restore',
        'admin_data_table_erase', 'admin_data_table_column_restore', 'admin_data_record_exclude', 'admin_data_record_include',
    ];

    /**
     * Table, generated live-name column, the unique index on it, the plain index that replaces the old unique one,
     * and the old unique index.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    private const LIVE_NAMES = [
        ['pages', 'keyword_live', 'uq_pages_keyword_live', 'idx_pages_keyword', 'uq_pages_keyword'],
        ['roles', 'name_live', 'uq_roles_name_live', 'idx_roles_name', 'uq_roles_name'],
        ['cms_apps', 'slug_live', 'uq_cms_apps_slug_live', 'idx_cms_apps_slug', 'uq_cms_apps_slug'],
        [
            'data_cols', 'field_key_live', 'uq_data_cols_id_data_tables_field_key_live',
            'idx_data_cols_id_data_tables_field_key', 'uq_data_cols_id_data_tables_field_key',
        ],
    ];

    public function testTheLiveCopyTheLiveNamesTheNewColumnsAndTheRoutesComeAndGo(): void
    {
        $this->migrate(self::VERSION);
        $this->assertUpState();

        $this->migrate('prev'); // down()
        $this->assertDownState();

        $this->migrate(self::VERSION); // up() again
        $this->assertUpState();

        $this->migrate('latest');
        $this->assertSchemaInSync('after round-trip of ' . self::VERSION);
    }

    /** The unique name covers live items only: a marked item gives its name up and a second live one is refused. */
    public function testANameIsUniqueAmongLiveItemsOnly(): void
    {
        $this->migrate(self::VERSION);

        $this->execSql("INSERT INTO roles (name, description) VALUES ('qa_live_name', 'first')");
        $this->execSql("UPDATE roles SET deleted_at = NOW() WHERE name = 'qa_live_name'");
        $this->execSql("INSERT INTO roles (name, description) VALUES ('qa_live_name', 'second')");
        self::assertSame(
            2,
            $this->queryInt("SELECT COUNT(*) FROM roles WHERE name = 'qa_live_name'"),
            'A live role may take the name of a marked one.'
        );

        // `INSERT IGNORE` skips a duplicate key instead of failing: a live namesake exists, so the row is not added.
        $this->execSql("INSERT IGNORE INTO roles (name, description) VALUES ('qa_live_name', 'third')");
        self::assertSame(
            2,
            $this->queryInt("SELECT COUNT(*) FROM roles WHERE name = 'qa_live_name'"),
            'Two live roles with one name are refused.'
        );
        self::assertSame(
            1,
            $this->queryInt("SELECT COUNT(*) FROM roles WHERE name_live = 'qa_live_name'"),
            'The generated column holds the name of the live role only.'
        );
    }

    private function assertUpState(): void
    {
        self::assertSame(0, $this->tableCount('page_versions'), 'up(): the table page_versions is gone.');
        self::assertSame(0, $this->columnCount('pages', 'id_published_page_versions'), 'up(): pages.id_published_page_versions is gone.');
        self::assertSame(1, $this->columnCount('pages', 'published_json'), 'up(): pages.published_json exists.');
        self::assertSame(1, $this->columnCount('pages', 'published_version'), 'up(): pages.published_version exists.');
        // The migration copies nothing; the system pages are published after it (F140), through the journal: every
        // live copy names a `page` revision that exists.
        self::assertSame(
            0,
            $this->queryInt(
                'SELECT COUNT(*) FROM pages p WHERE p.published_version IS NOT NULL AND NOT EXISTS ('
                . " SELECT 1 FROM revisions r WHERE r.kind = 'page' AND r.item_id = p.id AND r.version = p.published_version)"
            ),
            'up(): every live copy of a page copies a revision of the journal.'
        );
        self::assertSame(
            0,
            $this->queryInt('SELECT COUNT(*) FROM pages WHERE (published_json IS NULL) <> (published_version IS NULL)'),
            'up(): a live copy always has both its snapshot and its version.'
        );

        foreach (self::LIVE_NAMES as [$table, $column, $unique, $plain, $old]) {
            self::assertSame(1, $this->generatedColumnCount($table, $column), sprintf('up(): %s.%s is a generated column.', $table, $column));
            self::assertSame(1, $this->indexCount($table, $unique, true), sprintf('up(): %s is a unique index on %s.', $unique, $table));
            self::assertSame(1, $this->indexCount($table, $plain, false), sprintf('up(): %s is an ordinary index on %s.', $plain, $table));
            self::assertSame(0, $this->indexCount($table, $old), sprintf('up(): the old unique index %s is gone.', $old));
        }

        self::assertSame(1, $this->columnCount('users', 'is_test'), 'up(): users.is_test exists.');
        self::assertSame(1, $this->columnCount('users', 'test_clock_offset_seconds'), 'up(): users.test_clock_offset_seconds exists.');
        foreach (['excluded_at', 'excluded_reason', 'id_excluded_by_users'] as $column) {
            self::assertSame(1, $this->columnCount('data_rows', $column), sprintf('up(): data_rows.%s exists.', $column));
        }
        self::assertSame(
            1,
            $this->queryInt(
                'SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()'
                . " AND table_name = 'data_rows' AND constraint_name = 'fk_data_rows_id_excluded_by_users'"
                . " AND delete_rule = 'SET NULL' AND referenced_table_name = 'users'"
            ),
            'up(): data_rows.id_excluded_by_users is set to NULL when the user goes.'
        );
        self::assertSame(
            2,
            $this->queryInt(
                "SELECT COUNT(*) FROM lookups WHERE type_code = 'dataRevisionOperations' AND lookup_code IN ('exclude', 'include')"
            ),
            'up(): the two operation lookups exist.'
        );

        self::assertSame(count(self::ROUTES), $this->routeCount(), 'up(): every route is registered.');
        self::assertSame(
            count(self::ROUTES),
            $this->routeCount(withOnePermission: true),
            'up(): every route has exactly one permission.'
        );
        self::assertSame(1, $this->procedureCount(liveOnly: true), 'up(): get_user_acl leaves out marked pages and groups.');
    }

    private function assertDownState(): void
    {
        self::assertSame(1, $this->tableCount('page_versions'), 'down(): the table page_versions is back.');
        self::assertSame(1, $this->columnCount('pages', 'id_published_page_versions'), 'down(): pages.id_published_page_versions is back.');
        self::assertSame(0, $this->columnCount('pages', 'published_json'), 'down(): pages.published_json is gone.');
        self::assertSame(0, $this->columnCount('pages', 'published_version'), 'down(): pages.published_version is gone.');

        foreach (self::LIVE_NAMES as [$table, $column, $unique, $plain, $old]) {
            self::assertSame(0, $this->columnCount($table, $column), sprintf('down(): %s.%s is gone.', $table, $column));
            self::assertSame(0, $this->indexCount($table, $unique), sprintf('down(): %s is gone.', $unique));
            self::assertSame(0, $this->indexCount($table, $plain), sprintf('down(): %s is gone.', $plain));
            self::assertSame(1, $this->indexCount($table, $old, true), sprintf('down(): the unique index %s is back.', $old));
        }

        self::assertSame(0, $this->columnCount('users', 'is_test'), 'down(): users.is_test is gone.');
        self::assertSame(0, $this->columnCount('users', 'test_clock_offset_seconds'), 'down(): users.test_clock_offset_seconds is gone.');
        foreach (['excluded_at', 'excluded_reason', 'id_excluded_by_users'] as $column) {
            self::assertSame(0, $this->columnCount('data_rows', $column), sprintf('down(): data_rows.%s is gone.', $column));
        }
        self::assertSame(
            0,
            $this->queryInt(
                "SELECT COUNT(*) FROM lookups WHERE type_code = 'dataRevisionOperations' AND lookup_code IN ('exclude', 'include')"
            ),
            'down(): the two operation lookups are removed.'
        );

        self::assertSame(0, $this->routeCount(), 'down(): every route is removed.');
        self::assertSame(0, $this->procedureCount(liveOnly: true), 'down(): get_user_acl is the old one.');
    }

    private function tableCount(string $table): int
    {
        return $this->queryInt(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '{$table}'"
        );
    }

    private function columnCount(string $table, string $column): int
    {
        return $this->queryInt(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()'
            . " AND table_name = '{$table}' AND column_name = '{$column}'"
        );
    }

    private function generatedColumnCount(string $table, string $column): int
    {
        return $this->queryInt(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()'
            . " AND table_name = '{$table}' AND column_name = '{$column}' AND extra LIKE '%GENERATED%'"
        );
    }

    /** Number of indexes of that name on the table; `$unique` narrows it to unique (true) or ordinary (false) ones. */
    private function indexCount(string $table, string $index, ?bool $unique = null): int
    {
        $uniqueness = $unique === null ? '' : ' AND non_unique = ' . ($unique ? '0' : '1');

        return $this->queryInt(
            'SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics WHERE table_schema = DATABASE()'
            . " AND table_name = '{$table}' AND index_name = '{$index}'{$uniqueness}"
        );
    }

    private function routeCount(bool $withOnePermission = false): int
    {
        $names = implode(', ', array_map(static fn (string $name): string => "'{$name}'", self::ROUTES));
        $permission = $withOnePermission
            ? ' AND (SELECT COUNT(*) FROM rel_api_routes_permissions r WHERE r.id_api_routes = ar.id) = 1'
            : '';

        return $this->queryInt(
            "SELECT COUNT(*) FROM api_routes ar WHERE ar.version = 'v1' AND ar.route_name IN ({$names}){$permission}"
        );
    }

    /** 1 when `get_user_acl` exists and its text leaves out marked items (`deleted_at IS NULL`). */
    private function procedureCount(bool $liveOnly): int
    {
        $live = $liveOnly ? " AND routine_definition LIKE '%deleted_at IS NULL%'" : '';

        return $this->queryInt(
            'SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE()'
            . " AND routine_name = 'get_user_acl'{$live}"
        );
    }
}

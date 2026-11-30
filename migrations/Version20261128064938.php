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
 * Pages, assets, groups, roles, memberships and tables on the revision journal (contract C2), the live copy of a
 * published page (F362, F364), names unique among live items only (C3), test users (C11) and excluded records
 * (C12). Part 2 of the December 2026 revision rework.
 *
 *  - `pages.published_json` and `pages.published_version` are the live copy of the published page: only publish,
 *    publish-version and unpublish write them, and every reader of a published page reads only them (never the
 *    journal, rule 5.6b). They replace `pages.id_published_page_versions`; the table `page_versions` is dropped, its
 *    versions now live in the journal (kind `page`). Nothing is copied (rule 8.4: before 1.0 every environment
 *    starts from a brand-new database).
 *  - Names unique among live items only: `keyword` of pages, `name` of roles, `slug` of CMS apps and `field_key`
 *    of data columns are covered by a STORED generated column that is NULL while the item is marked deleted
 *    (`keyword_live`, `name_live`, `slug_live`, `field_key_live`) and carries the unique index; the plain column
 *    keeps an ordinary index. The groups, data tables and folders check the live name in their service.
 *  - `users.is_test` and `users.test_clock_offset_seconds` (C11); `data_rows.excluded_at`, `excluded_reason` and
 *    `id_excluded_by_users` (C12); the lookup entries `exclude` and `include` in `dataRevisionOperations`.
 *  - `get_user_acl` leaves out marked pages and marked groups (a marked group grants nothing, a marked page
 *    answers 404).
 *  - The `api_routes` rows (with their permissions) of the restore, history, erase, exclude and include routes.
 *
 * `down()` restores the old column, the old table (empty), the old unique indexes and the old procedure, and
 * removes the rows it added; the page versions in the journal are not copied back. It cannot restore a plain
 * unique name while a marked item shares its name with a live one: remove the marked item first.
 * Created with `doctrine:migrations:generate` and completed by hand: the generated-column definitions and the
 * stored procedure are outside what `doctrine:migrations:diff` can express.
 */
final class Version20261128064938 extends AbstractMigration
{
    private const VERSION = 'v1';

    /**
     * Name, path, controller method, HTTP method, path requirements, permission.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: string}>
     */
    private const ROUTES = [
        ['admin_pages_restore', '/admin/pages/{page_id}/restore', 'AdminPageController::restorePage', 'POST', '{"page_id":"[0-9]+"}', 'admin.page.delete'],
        ['admin_pages_access_history', '/admin/pages/{page_id}/access-history', 'AdminPageController::getAccessHistory', 'GET', '{"page_id":"[0-9]+"}', 'admin.page.read'],
        ['admin_assets_restore', '/admin/assets/{assetId}/restore', 'AdminAssetController::restoreAsset', 'POST', '{"assetId":"[0-9]+"}', 'admin.asset.delete'],
        ['admin_assets_history', '/admin/assets/{assetId}/history', 'AdminAssetController::getAssetHistory', 'GET', '{"assetId":"[0-9]+"}', 'admin.asset.read'],
        ['admin_asset_folders_restore', '/admin/asset-folders/{folderId}/restore', 'AdminAssetController::restoreAssetFolder', 'POST', '{"folderId":"[0-9]+"}', 'admin.asset.delete'],
        ['admin_groups_restore', '/admin/groups/{groupId}/restore', 'AdminGroupController::restoreGroup', 'POST', '{"groupId":"[0-9]+"}', 'admin.group.delete'],
        ['admin_groups_history', '/admin/groups/{groupId}/history', 'AdminGroupController::getGroupHistory', 'GET', '{"groupId":"[0-9]+"}', 'admin.group.read'],
        ['admin_roles_restore', '/admin/roles/{roleId}/restore', 'AdminRoleController::restoreRole', 'POST', '{"roleId":"[0-9]+"}', 'admin.role.delete'],
        ['admin_roles_history', '/admin/roles/{roleId}/history', 'AdminRoleController::getRoleHistory', 'GET', '{"roleId":"[0-9]+"}', 'admin.role.read'],
        ['admin_users_memberships_history', '/admin/users/{userId}/memberships/history', 'AdminUserController::getMembershipHistory', 'GET', '{"userId":"[0-9]+"}', 'admin.user.read'],
        ['admin_cms_apps_restore', '/admin/cms-apps/{id}/restore', 'AdminCmsAppController::restoreApp', 'POST', '{"id":"[0-9]+"}', 'admin.cms_app.delete'],
        ['admin_data_table_restore', '/admin/data/tables/{tableId}/restore', 'AdminDataController::restoreDataTable', 'POST', '{"tableId":"[0-9]+"}', 'admin.data.delete'],
        ['admin_data_table_erase', '/admin/data/tables/{tableId}/erase', 'AdminDataController::eraseDataTable', 'POST', '{"tableId":"[0-9]+"}', 'admin.data.delete'],
        ['admin_data_table_column_restore', '/admin/data/tables/{tableId}/columns/{columnId}/restore', 'AdminDataController::restoreColumn', 'POST', '{"tableId":"[0-9]+","columnId":"[0-9]+"}', 'admin.data.delete_columns'],
        ['admin_data_record_exclude', '/admin/data/tables/{tableId}/records/{recordId}/exclude', 'AdminDataController::recordExclude', 'POST', '{"tableId":"[0-9]+","recordId":"[0-9]+"}', 'admin.data.read'],
        ['admin_data_record_include', '/admin/data/tables/{tableId}/records/{recordId}/include', 'AdminDataController::recordInclude', 'POST', '{"tableId":"[0-9]+","recordId":"[0-9]+"}', 'admin.data.read'],
    ];

    public function getDescription(): string
    {
        return 'Pages, assets, groups, roles, memberships and tables on the journal; live published page copy (F362); names unique among live items; test users (C11); excluded records (C12).';
    }

    public function up(Schema $schema): void
    {
        // The operations of the exclusion mark (C12).
        $this->addSql(
            'INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) VALUES '
            . "('dataRevisionOperations', 'exclude', 'Excluded', 'The record was marked as excluded from analysis'), "
            . "('dataRevisionOperations', 'include', 'Included', 'The record was included in analysis again')"
        );

        // --- The live copy of a published page replaces the page version table ----------------------------------
        $this->addSql('ALTER TABLE pages DROP FOREIGN KEY fk_pages_id_published_page_versions');
        $this->addSql('DROP INDEX idx_pages_id_published_page_versions ON pages');
        $this->addSql('ALTER TABLE pages DROP id_published_page_versions');
        $this->addSql('DROP TABLE page_versions');
        $this->addSql('ALTER TABLE pages ADD published_json LONGTEXT DEFAULT NULL, ADD published_version INT DEFAULT NULL');

        // --- Names unique among live items only (C3) ------------------------------------------------------------
        $this->addSql('ALTER TABLE pages ADD keyword_live VARCHAR(100) GENERATED ALWAYS AS (IF(deleted_at IS NULL, keyword, NULL)) STORED');
        $this->addSql('DROP INDEX uq_pages_keyword ON pages');
        $this->addSql('CREATE INDEX idx_pages_keyword ON pages (keyword)');
        $this->addSql('CREATE UNIQUE INDEX uq_pages_keyword_live ON pages (keyword_live)');

        $this->addSql('ALTER TABLE roles ADD name_live VARCHAR(50) GENERATED ALWAYS AS (IF(deleted_at IS NULL, name, NULL)) STORED');
        $this->addSql('DROP INDEX uq_roles_name ON roles');
        $this->addSql('CREATE INDEX idx_roles_name ON roles (name)');
        $this->addSql('CREATE UNIQUE INDEX uq_roles_name_live ON roles (name_live)');

        $this->addSql('ALTER TABLE cms_apps ADD slug_live VARCHAR(100) GENERATED ALWAYS AS (IF(deleted_at IS NULL, slug, NULL)) STORED');
        $this->addSql('DROP INDEX uq_cms_apps_slug ON cms_apps');
        $this->addSql('CREATE INDEX idx_cms_apps_slug ON cms_apps (slug)');
        $this->addSql('CREATE UNIQUE INDEX uq_cms_apps_slug_live ON cms_apps (slug_live)');

        $this->addSql('ALTER TABLE data_cols ADD field_key_live VARCHAR(255) GENERATED ALWAYS AS (IF(deleted_at IS NULL, field_key, NULL)) STORED');
        $this->addSql('DROP INDEX uq_data_cols_id_data_tables_field_key ON data_cols');
        $this->addSql('CREATE INDEX idx_data_cols_id_data_tables_field_key ON data_cols (id_data_tables, field_key)');
        $this->addSql('CREATE UNIQUE INDEX uq_data_cols_id_data_tables_field_key_live ON data_cols (id_data_tables, field_key_live)');

        // --- Test users (C11) and excluded records (C12) ----------------------------------------------------------
        $this->addSql('ALTER TABLE users ADD is_test TINYINT(1) DEFAULT 0 NOT NULL, ADD test_clock_offset_seconds INT DEFAULT 0 NOT NULL');
        $this->addSql(
            'ALTER TABLE data_rows ADD excluded_at DATETIME DEFAULT NULL, ADD excluded_reason LONGTEXT DEFAULT NULL,'
            . ' ADD id_excluded_by_users INT DEFAULT NULL,'
            . ' ADD INDEX idx_data_rows_id_excluded_by_users (id_excluded_by_users),'
            . ' ADD CONSTRAINT fk_data_rows_id_excluded_by_users FOREIGN KEY (id_excluded_by_users) REFERENCES users (id) ON DELETE SET NULL'
        );

        // --- A marked page and a marked group give nothing --------------------------------------------------------
        $this->replaceGetUserAclProcedure(liveOnly: true);

        // --- The routes -------------------------------------------------------------------------------------------
        foreach (self::ROUTES as [$name, $path, $controller, $method, $requirements, $permission]) {
            $this->addSql('DELETE FROM api_routes WHERE route_name = ? AND version = ?', [$name, self::VERSION]);
            $this->addSql(
                'INSERT INTO api_routes (route_name, version, path, controller, methods, requirements, params, id_plugins) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)',
                [$name, self::VERSION, $path, 'App\\Controller\\Api\\V1\\Admin\\' . $controller, $method, $requirements],
            );
            $this->addSql(
                'INSERT IGNORE INTO rel_api_routes_permissions (id_api_routes, id_permissions) '
                . 'SELECT ar.id, p.id FROM api_routes ar JOIN permissions p ON p.name = ? '
                . 'WHERE ar.route_name = ? AND ar.version = ?',
                [$permission, $name, self::VERSION],
            );
        }
    }

    public function down(Schema $schema): void
    {
        $names = array_column(self::ROUTES, 0);
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $this->addSql(
            'DELETE rarp FROM rel_api_routes_permissions rarp '
            . 'INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . "WHERE ar.route_name IN ($placeholders) AND ar.version = ?",
            [...$names, self::VERSION],
        );
        $this->addSql("DELETE FROM api_routes WHERE route_name IN ($placeholders) AND version = ?", [...$names, self::VERSION]);

        $this->replaceGetUserAclProcedure(liveOnly: false);

        $this->addSql('ALTER TABLE data_rows DROP FOREIGN KEY fk_data_rows_id_excluded_by_users');
        $this->addSql('ALTER TABLE data_rows DROP INDEX idx_data_rows_id_excluded_by_users');
        $this->addSql('ALTER TABLE data_rows DROP excluded_at, DROP excluded_reason, DROP id_excluded_by_users');
        $this->addSql('ALTER TABLE users DROP is_test, DROP test_clock_offset_seconds');

        $this->addSql('DROP INDEX uq_data_cols_id_data_tables_field_key_live ON data_cols');
        $this->addSql('DROP INDEX idx_data_cols_id_data_tables_field_key ON data_cols');
        $this->addSql('ALTER TABLE data_cols DROP field_key_live');
        $this->addSql('CREATE UNIQUE INDEX uq_data_cols_id_data_tables_field_key ON data_cols (id_data_tables, field_key)');

        $this->addSql('DROP INDEX uq_cms_apps_slug_live ON cms_apps');
        $this->addSql('DROP INDEX idx_cms_apps_slug ON cms_apps');
        $this->addSql('ALTER TABLE cms_apps DROP slug_live');
        $this->addSql('CREATE UNIQUE INDEX uq_cms_apps_slug ON cms_apps (slug)');

        $this->addSql('DROP INDEX uq_roles_name_live ON roles');
        $this->addSql('DROP INDEX idx_roles_name ON roles');
        $this->addSql('ALTER TABLE roles DROP name_live');
        $this->addSql('CREATE UNIQUE INDEX uq_roles_name ON roles (name)');

        $this->addSql('DROP INDEX uq_pages_keyword_live ON pages');
        $this->addSql('DROP INDEX idx_pages_keyword ON pages');
        $this->addSql('ALTER TABLE pages DROP keyword_live');
        $this->addSql('CREATE UNIQUE INDEX uq_pages_keyword ON pages (keyword)');

        $this->addSql('ALTER TABLE pages DROP published_json, DROP published_version');
        $this->addSql(<<<'SQL'
            CREATE TABLE page_versions (
              id INT AUTO_INCREMENT NOT NULL,
              id_pages INT NOT NULL,
              version_number INT NOT NULL COMMENT 'Incremental version number per page',
              version_name VARCHAR(255) DEFAULT NULL COMMENT 'Optional user-defined name for the version',
              page_json JSON NOT NULL COMMENT 'Complete JSON structure from getPage() including all languages, conditions, data table configs',
              id_users INT DEFAULT NULL,
              created_at DATETIME NOT NULL,
              published_at DATETIME DEFAULT NULL COMMENT 'When this version was published',
              metadata JSON DEFAULT NULL COMMENT 'Additional info like change summary, tags, etc.',
              UNIQUE INDEX uq_page_versions_id_pages_version_number (id_pages, version_number),
              INDEX idx_page_versions_id_pages (id_pages),
              INDEX idx_page_versions_id_users (id_users),
              INDEX idx_page_versions_created_at (created_at),
              INDEX idx_page_versions_published_at (published_at),
              PRIMARY KEY (id),
              CONSTRAINT fk_page_versions_id_pages FOREIGN KEY (id_pages) REFERENCES pages (id) ON DELETE CASCADE,
              CONSTRAINT fk_page_versions_id_users FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb3 ENGINE = InnoDB
            SQL);
        $this->addSql(
            'ALTER TABLE pages ADD id_published_page_versions INT DEFAULT NULL,'
            . ' ADD INDEX idx_pages_id_published_page_versions (id_published_page_versions),'
            . ' ADD CONSTRAINT fk_pages_id_published_page_versions FOREIGN KEY (id_published_page_versions) REFERENCES page_versions (id)'
        );

        $this->addSql("DELETE FROM lookups WHERE type_code = 'dataRevisionOperations' AND lookup_code IN ('exclude', 'include')");
    }

    /**
     * `get_user_acl`: the pages a user may see. With `$liveOnly` a marked page (C3) and the grants of a marked group
     * are left out; open access pages stay visible only while they are not marked.
     */
    private function replaceGetUserAclProcedure(bool $liveOnly): void
    {
        $this->addSql('DROP PROCEDURE IF EXISTS get_user_acl');

        $groupJoin = $liveOnly ? "\n                    JOIN `groups` g          ON g.id          = ug.id_groups" : '';
        $groupLive = $liveOnly ? "\n                      AND g.deleted_at IS NULL" : '';
        $pageLive = $liveOnly ? "\n                      AND p.deleted_at IS NULL" : '';
        $openPageLive = $liveOnly ? "\n                      AND p.deleted_at IS NULL" : '';

        $this->addSql(<<<SQL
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
                    JOIN users u             ON ug.id_users   = u.id{$groupJoin}
                    JOIN page_acl_groups acl ON acl.id_groups = ug.id_groups
                    JOIN pages p             ON p.id          = acl.id_pages
                    WHERE ug.id_users = param_user_id
                      AND (param_page_id = -1 OR acl.id_pages = param_page_id){$groupLive}{$pageLive}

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
                      AND (param_page_id = -1 OR p.id = param_page_id){$openPageLive}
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
}

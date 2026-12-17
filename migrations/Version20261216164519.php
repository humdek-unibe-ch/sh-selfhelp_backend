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
 * Settings, logs and history of task `2026-12-16-pre-release-architecture` P4
 * (D316, D317, D319). Generated column drop plus lookup, field, journal kinds and route rows.
 */
final class Version20261216164519 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const ROUTE_CONTROLLER_PREFIX = 'App\\Controller\\Api\\V1\\';

    /** @var array<string, string> code => value */
    private const REVISION_KINDS = [
        'language' => 'Language',
        'cms_app' => 'CMS app',
        'user' => 'User',
        'data_table' => 'Data table',
        'data_column' => 'Data column',
        'settings_page' => 'Settings page',
        'asset_folder' => 'Asset folder',
        'plugin_settings' => 'Plugin settings',
        'scheduler_settings' => 'Scheduler settings',
        'registration_code' => 'Registration code',
    ];

    /**
     * Name, path, controller (below `App\Controller\Api\V1\`), HTTP method, path requirements, the permissions of
     * which any one passes the route.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: list<string>}>
     */
    private const ROUTES = [
        ['admin_languages_history', '/admin/languages/{id}/history', 'Admin\AdminLanguageController::getLanguageHistory', 'GET', '{"id":"[0-9]+"}', ['admin.language.read']],
        ['admin_cms_apps_history', '/admin/cms-apps/{id}/history', 'Admin\AdminCmsAppController::getAppHistory', 'GET', '{"id":"[0-9]+"}', ['admin.cms_app.read']],
        ['admin_users_history', '/admin/users/{userId}/history', 'Admin\AdminUserController::getUserHistory', 'GET', '{"userId":"[0-9]+"}', ['admin.user.read']],
        ['admin_data_tables_history', '/admin/data/tables/{tableId}/history', 'Admin\AdminDataHistoryController::getTableHistory', 'GET', '{"tableId":"[0-9]+"}', ['admin.data.read']],
        ['admin_data_columns_history', '/admin/data/tables/{tableId}/columns/{columnId}/history', 'Admin\AdminDataHistoryController::getColumnHistory', 'GET', '{"tableId":"[0-9]+","columnId":"[0-9]+"}', ['admin.data.read']],
        ['admin_pages_settings_history', '/admin/pages/{page_id}/settings-history', 'Admin\AdminPageController::getSettingsHistory', 'GET', '{"page_id":"[0-9]+"}', ['admin.page.read']],
        ['admin_asset_folders_history', '/admin/asset-folders/{folderId}/history', 'Admin\AdminAssetController::getFolderHistory', 'GET', '{"folderId":"[0-9]+"}', ['admin.asset.read']],
        ['admin_plugins_settings_history', '/admin/plugins/{pluginId}/settings/history', 'Admin\Plugin\AdminPluginSettingsController::getSettingsHistory', 'GET', '{"pluginId":"[a-z][a-z0-9_-]*"}', ['admin.plugins.manage']],
        ['admin_scheduled_jobs_runner_settings_history', '/admin/scheduled-jobs/runner/settings/history', 'Admin\AdminScheduledJobRunnerController::getSettingsHistory', 'GET', null, ['admin.scheduled_job.read']],
        ['admin_registration_codes_history', '/admin/registration-codes/{id}/history', 'Admin\AdminRegistrationCodeController::getCodeHistory', 'GET', '{"id":"[A-Za-z0-9]+"}', ['admin.registration_code.read']],
    ];

    public function getDescription(): string
    {
        return 'Runner timings leave the CMS row; request-log retention field and cleanup job type; ten journal kinds and history routes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE scheduled_job_runner_settings DROP interval_seconds, DROP max_jobs_per_run');

        $this->addSql(
            "INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) "
            . "SELECT 'jobTypes', 'retention_cleanup', 'Retention cleanup', 'Deletes request-log rows past their retention' "
            . "WHERE NOT EXISTS (SELECT 1 FROM lookups WHERE type_code = 'jobTypes' AND lookup_code = 'retention_cleanup')",
        );

        $this->addSql(
            'INSERT INTO fields (name, id_field_types, translatable) SELECT ?, ft.id, 0 FROM field_types ft '
            . 'WHERE ft.name = ? AND NOT EXISTS (SELECT 1 FROM fields x WHERE x.name = ?) LIMIT 1',
            ['request_log_retention_days', 'number', 'request_log_retention_days'],
        );
        $this->addSql(
            'INSERT IGNORE INTO rel_fields_page_types (id_page_types, id_fields, default_value, help, title) '
            . "SELECT pt.id, f.id, '90', 'Days to keep request-log rows; 0 keeps them for ever', 'Request log retention days' "
            . "FROM page_types pt INNER JOIN fields f ON f.name = 'request_log_retention_days' WHERE pt.name = 'cms_preferences'",
        );
        $this->addSql(
            'INSERT INTO page_properties (id_pages, id_fields, content) '
            . "SELECT p.id, f.id, '90' FROM pages p INNER JOIN fields f ON f.name = 'request_log_retention_days' "
            . "WHERE p.keyword = 'tpfwb-cms-preferences' AND NOT EXISTS ("
            . 'SELECT 1 FROM page_properties pp WHERE pp.id_pages = p.id AND pp.id_fields = f.id)',
        );

        foreach (self::REVISION_KINDS as $code => $value) {
            $this->addSql(
                "INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) "
                . "SELECT 'revisionKinds', ?, ?, 'Kind of item in the revision journal' "
                . "WHERE NOT EXISTS (SELECT 1 FROM lookups WHERE type_code = 'revisionKinds' AND lookup_code = ? AND id_plugins IS NULL)",
                [$code, $value, $code],
            );
        }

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
        $routeNames = array_column(self::ROUTES, 0);
        $routePlaceholders = implode(',', array_fill(0, count($routeNames), '?'));
        $this->addSql(
            'DELETE rarp FROM rel_api_routes_permissions rarp INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . "WHERE ar.route_name IN ($routePlaceholders) AND ar.version = ?",
            [...$routeNames, self::VERSION],
        );
        $this->addSql("DELETE FROM api_routes WHERE route_name IN ($routePlaceholders) AND version = ?", [...$routeNames, self::VERSION]);

        foreach (array_keys(self::REVISION_KINDS) as $code) {
            $this->addSql(
                "DELETE FROM lookups WHERE type_code = 'revisionKinds' AND lookup_code = ? AND id_plugins IS NULL",
                [$code],
            );
        }

        $this->addSql(
            "DELETE pp FROM page_properties pp INNER JOIN fields f ON f.id = pp.id_fields WHERE f.name = 'request_log_retention_days'",
        );
        $this->addSql(
            "DELETE rfp FROM rel_fields_page_types rfp INNER JOIN fields f ON f.id = rfp.id_fields WHERE f.name = 'request_log_retention_days'",
        );
        $this->addSql("DELETE FROM fields WHERE name = 'request_log_retention_days' AND id_plugins IS NULL");
        $this->addSql("DELETE FROM lookups WHERE type_code = 'jobTypes' AND lookup_code = 'retention_cleanup'");
        $this->addSql('ALTER TABLE scheduled_job_runner_settings ADD interval_seconds INT DEFAULT 60 NOT NULL, ADD max_jobs_per_run INT DEFAULT 100');
    }
}

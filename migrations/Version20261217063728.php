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
 * Push to every device, Firebase keys per app, opened pushes and the job public id
 * (D315, D318, F421, F501, F695; task `2026-12-16-pre-release-architecture` P6).
 *
 * Generated with `doctrine:migrations:diff` and completed by hand (lookup, permissions,
 * routes, drop of `firebase_config`). Nothing is back-filled (rule 8.4).
 */
final class Version20261217063728 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const ROUTE_CONTROLLER_PREFIX = 'App\\Controller\\Api\\V1\\';

    /** @var array<string, string> name => description */
    private const PERMISSIONS = [
        'admin.push.read' => 'See the Firebase apps that send push',
        'admin.push.update' => 'Add, change and remove Firebase apps that send push',
    ];

    /**
     * Name, path, controller (below `App\Controller\Api\V1\`), HTTP method, path requirements, is_public,
     * the permissions of which any one passes the route.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: int, 6: list<string>}>
     */
    private const ROUTES = [
        ['auth_devices_register', '/auth/devices', 'Auth\DeviceController::register', 'POST', null, 1, []],
        ['auth_devices_remove', '/auth/devices/remove', 'Auth\DeviceController::remove', 'POST', null, 1, []],
        ['notifications_opened', '/notifications/opened', 'Frontend\NotificationController::opened', 'POST', null, 1, []],
        ['admin_push_apps_list', '/admin/push/apps', 'Admin\AdminPushController::listApps', 'GET', null, 0, ['admin.push.read']],
        ['admin_push_apps_create', '/admin/push/apps', 'Admin\AdminPushController::create', 'POST', null, 0, ['admin.push.update']],
        ['admin_push_apps_update', '/admin/push/apps/{id}', 'Admin\AdminPushController::update', 'PUT', '{"id":"[0-9]+"}', 0, ['admin.push.update']],
        ['admin_push_apps_delete', '/admin/push/apps/{id}', 'Admin\AdminPushController::delete', 'DELETE', '{"id":"[0-9]+"}', 0, ['admin.push.update']],
        ['admin_push_apps_restore', '/admin/push/apps/{id}/restore', 'Admin\AdminPushController::restore', 'POST', '{"id":"[0-9]+"}', 0, ['admin.push.update']],
        ['admin_push_apps_history', '/admin/push/apps/{id}/history', 'Admin\AdminPushController::history', 'GET', '{"id":"[0-9]+"}', 0, ['admin.push.read']],
    ];

    public function getDescription(): string
    {
        return 'Devices, Firebase apps, job public ids, opened pushes, prompt_ref; drop users.device_token and firebase_config';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE devices (id INT AUTO_INCREMENT NOT NULL, app_id VARCHAR(191) NOT NULL, platform VARCHAR(16) NOT NULL, token VARCHAR(512) NOT NULL, device_name VARCHAR(191) DEFAULT NULL, os_version VARCHAR(64) DEFAULT NULL, app_version VARCHAR(32) DEFAULT NULL, created_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, id_users INT NOT NULL, INDEX idx_devices_user (id_users), UNIQUE INDEX uq_devices_token (token), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_ai_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE firebase_apps (id INT AUTO_INCREMENT NOT NULL, app_id VARCHAR(191) NOT NULL, label VARCHAR(191) NOT NULL, project_id VARCHAR(191) NOT NULL, service_account LONGTEXT NOT NULL, key_hint VARCHAR(8) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, deleted_at DATETIME DEFAULT NULL, id_deleted_by_users INT DEFAULT NULL, INDEX idx_firebase_apps_id_deleted_by_users (id_deleted_by_users), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_ai_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE devices ADD CONSTRAINT FK_11074E9AFA06E4D9 FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE firebase_apps ADD CONSTRAINT FK_E56F959A91632311 FOREIGN KEY (id_deleted_by_users) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE data_rows ADD prompt_ref VARCHAR(191) DEFAULT NULL');
        $this->addSql('ALTER TABLE scheduled_job_recipients ADD opened_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE scheduled_jobs ADD public_id CHAR(36) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX uq_scheduled_jobs_public_id ON scheduled_jobs (public_id)');
        $this->addSql('ALTER TABLE users DROP device_token');

        $this->addSql(
            "INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) "
            . "SELECT 'revisionKinds', 'firebase_app', 'Firebase app', 'Kind of item in the revision journal' "
            . "WHERE NOT EXISTS (SELECT 1 FROM lookups WHERE type_code = 'revisionKinds' AND lookup_code = 'firebase_app' AND id_plugins IS NULL)",
        );

        foreach (self::PERMISSIONS as $name => $description) {
            $this->addSql(
                'INSERT INTO permissions (name, description) SELECT ?, ? WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE name = ?)',
                [$name, $description, $name],
            );
        }
        $this->addSql(
            'INSERT IGNORE INTO rel_permissions_roles (id_permissions, id_roles) '
            . 'SELECT p.id, r.id FROM permissions p INNER JOIN roles r ON r.is_superuser = 1 '
            . 'WHERE p.name IN (?, ?)',
            ['admin.push.read', 'admin.push.update'],
        );

        foreach (self::ROUTES as [$name, $path, $controller, $method, $requirements, $isPublic, $permissions]) {
            $this->addSql('DELETE FROM api_routes WHERE route_name = ? AND version = ?', [$name, self::VERSION]);
            $this->addSql(
                'INSERT INTO api_routes (route_name, version, path, controller, methods, requirements, params, id_plugins, is_public) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, ?)',
                [$name, self::VERSION, $path, self::ROUTE_CONTROLLER_PREFIX . $controller, $method, $requirements, $isPublic],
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

        $this->dropFirebaseConfig();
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

        $this->addSql(
            'DELETE rpr FROM rel_permissions_roles rpr INNER JOIN permissions p ON p.id = rpr.id_permissions WHERE p.name IN (?, ?)',
            ['admin.push.read', 'admin.push.update'],
        );
        $this->addSql('DELETE FROM permissions WHERE name IN (?, ?)', ['admin.push.read', 'admin.push.update']);
        $this->addSql("DELETE FROM lookups WHERE type_code = 'revisionKinds' AND lookup_code = 'firebase_app' AND id_plugins IS NULL");

        $this->addSql('ALTER TABLE users ADD device_token VARCHAR(200) DEFAULT NULL');
        $this->addSql('DROP INDEX uq_scheduled_jobs_public_id ON scheduled_jobs');
        $this->addSql('ALTER TABLE scheduled_jobs DROP public_id');
        $this->addSql('ALTER TABLE scheduled_job_recipients DROP opened_at');
        $this->addSql('ALTER TABLE data_rows DROP prompt_ref');
        $this->addSql('ALTER TABLE devices DROP FOREIGN KEY FK_11074E9AFA06E4D9');
        $this->addSql('ALTER TABLE firebase_apps DROP FOREIGN KEY FK_E56F959A91632311');
        $this->addSql('DROP TABLE devices');
        $this->addSql('DROP TABLE firebase_apps');
    }

    private function dropFirebaseConfig(): void
    {
        $this->addSql(
            "DELETE pp FROM page_properties pp INNER JOIN fields f ON f.id = pp.id_fields WHERE f.name = 'firebase_config'",
        );
        $this->addSql(
            "DELETE rfp FROM rel_fields_page_types rfp INNER JOIN fields f ON f.id = rfp.id_fields WHERE f.name = 'firebase_config'",
        );
        $this->addSql("DELETE FROM fields WHERE name = 'firebase_config' AND id_plugins IS NULL");
    }
}

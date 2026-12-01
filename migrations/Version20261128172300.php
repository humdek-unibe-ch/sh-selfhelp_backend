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
 * Entering records on behalf of a participant and the participant timeline (Part 4 of the December 2026 revision
 * rework, contracts C6 and C7).
 *
 *  - The form setting `allow_on_behalf` (checkbox, off by default) on `entry-form-list`, `form-record` and
 *    `form-log`: whether a signed-in user who manages a participant may fill the form for them.
 *  - The permission `form.on_behalf`: the right to list the participants one manages (`GET /users/managed`) and to
 *    send `on_behalf_of_user_id` with a form write. It guards the route, so rule 4.9 holds. Only the superuser role
 *    gets it here (the superuser passes every other check in code, but a route needs the row); an administrator gives
 *    it to the roles of interviewers.
 *  - The routes `GET /users/managed` (`form.on_behalf`) and `GET /admin/users/{userId}/timeline`
 *    (`admin.user.read`; the endpoint also needs read on one of the user's groups).
 *  - One index, `idx_transactions_table_entry` on `transactions (table_name, id_table_name)`: the timeline reads the
 *    journal of the jobs of one participant (when a job was cancelled, when its texts were brought to a newer version),
 *    and without the index each of those lookups would scan the whole journal (rule 11).
 *
 * Nothing is converted. Created with the migration generator and completed by hand.
 */
final class Version20261128172300 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const ROUTE_CONTROLLER_PREFIX = 'App\\Controller\\Api\\V1\\';

    /** The form styles that offer the setting. */
    private const FORM_STYLES = ['entry-form-list', 'form-record', 'form-log'];

    private const FIELD = 'allow_on_behalf';
    private const FIELD_TITLE = 'Allow entry on behalf';
    private const FIELD_HELP = 'When on, a signed-in user who holds the right "form.on_behalf" and manages a participant can pick that participant above the form and fill it for them. The record then belongs to the participant; the history names who entered it. Off by default.';

    private const PERMISSION = 'form.on_behalf';
    private const PERMISSION_DESCRIPTION = 'Can list the participants one manages and enter form records on their behalf';

    /**
     * Name, path, controller (below `App\Controller\Api\V1\`), HTTP method, path requirements, permission.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: string}>
     */
    private const ROUTES = [
        ['users_managed', '/users/managed', 'Frontend\\UsersManagedController::list', 'GET', null, self::PERMISSION],
        ['admin_users_timeline', '/admin/users/{userId}/timeline', 'Admin\\AdminUserTimelineController::getTimeline', 'GET', '{"userId":"[0-9]+"}', 'admin.user.read'],
    ];

    public function getDescription(): string
    {
        return 'On behalf entry and the participant timeline: the allow_on_behalf form setting, the permission form.on_behalf, the routes GET /users/managed and GET /admin/users/{userId}/timeline, and the index transactions (table_name, id_table_name).';
    }

    public function up(Schema $schema): void
    {
        // --- The index the timeline reads the journal of a job by ---------------------------------------------------
        $this->addSql('CREATE INDEX idx_transactions_table_entry ON transactions (table_name, id_table_name)');

        // --- The form setting ---------------------------------------------------------------------------------------
        $this->addSql(
            'INSERT IGNORE INTO fields (name, id_field_types, display, config) '
            . 'SELECT ?, ft.id, 0, NULL FROM field_types ft WHERE ft.name = ? LIMIT 1',
            [self::FIELD, 'checkbox'],
        );
        foreach (self::FORM_STYLES as $style) {
            $this->addSql(
                'INSERT IGNORE INTO rel_fields_styles (id_styles, id_fields, default_value, help, disabled, hidden, title) '
                . 'SELECT s.id, f.id, ?, ?, 0, 0, ? FROM styles s CROSS JOIN fields f WHERE s.name = ? AND f.name = ?',
                ['0', self::FIELD_HELP, self::FIELD_TITLE, $style, self::FIELD],
            );
        }

        // --- The permission: the superuser role holds it, no other role does until an administrator gives it ---------
        $this->addSql(
            'INSERT IGNORE INTO permissions (name, description) VALUES (?, ?)',
            [self::PERMISSION, self::PERMISSION_DESCRIPTION],
        );
        $this->addSql(
            'INSERT IGNORE INTO rel_permissions_roles (id_permissions, id_roles) '
            . 'SELECT p.id, r.id FROM permissions p CROSS JOIN roles r WHERE r.is_superuser = 1 AND p.name = ?',
            [self::PERMISSION],
        );

        // --- The routes and their permissions -----------------------------------------------------------------------
        foreach (self::ROUTES as [$name, $path, $controller, $method, $requirements, $permission]) {
            $this->addSql('DELETE FROM api_routes WHERE route_name = ? AND version = ?', [$name, self::VERSION]);
            $this->addSql(
                'INSERT INTO api_routes (route_name, version, path, controller, methods, requirements, params, id_plugins) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)',
                [$name, self::VERSION, $path, self::ROUTE_CONTROLLER_PREFIX . $controller, $method, $requirements],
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
        // --- The routes ---------------------------------------------------------------------------------------------
        $routeNames = array_column(self::ROUTES, 0);
        $routePlaceholders = implode(',', array_fill(0, count($routeNames), '?'));
        $this->addSql(
            'DELETE rarp FROM rel_api_routes_permissions rarp '
            . 'INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . "WHERE ar.route_name IN ($routePlaceholders) AND ar.version = ?",
            [...$routeNames, self::VERSION],
        );
        $this->addSql(
            "DELETE FROM api_routes WHERE route_name IN ($routePlaceholders) AND version = ?",
            [...$routeNames, self::VERSION],
        );

        // --- The permission (and the roles that were given it) ------------------------------------------------------
        $this->addSql(
            'DELETE rpr FROM rel_permissions_roles rpr INNER JOIN permissions p ON p.id = rpr.id_permissions WHERE p.name = ?',
            [self::PERMISSION],
        );
        $this->addSql('DELETE FROM permissions WHERE name = ?', [self::PERMISSION]);

        // --- The form setting: the field goes with its links and the values sections stored for it (cascade) --------
        $this->addSql('DELETE FROM fields WHERE name = ?', [self::FIELD]);

        // --- The index ----------------------------------------------------------------------------------------------
        $this->addSql('DROP INDEX idx_transactions_table_entry ON transactions');
    }
}

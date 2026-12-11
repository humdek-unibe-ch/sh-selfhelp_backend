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
 * Text store, part 3 (task `2026-12-04-text-store`): the routes of the system texts.
 *
 * - `texts_get`: `GET /texts/{audience}` (`web` or `mobile`), public: every text a client draws itself, in the request
 *   language.
 * - `admin_texts_system_get` (`admin.text.read`) and `admin_texts_system_save` (`admin.text.update`): the System texts
 *   screen lists and writes the overrides (owner `system` of the text store).
 */
final class Version20261210101758 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const ROUTE_CONTROLLER_PREFIX = 'App\\Controller\\Api\\V1\\';

    /**
     * Name, path, controller (below `App\Controller\Api\V1\`), HTTP method, path requirements, the permissions of
     * which any one passes the route (none: the route is public).
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: list<string>}>
     */
    private const ROUTES = [
        ['texts_get', '/texts/{audience}', 'Frontend\TextsController::getTexts', 'GET', '{"audience":"web|mobile"}', []],
        ['admin_texts_system_get', '/admin/texts/system', 'Admin\AdminSystemTextController::getSystemTexts', 'GET', null, ['admin.text.read']],
        ['admin_texts_system_save', '/admin/texts/system', 'Admin\AdminSystemTextController::saveSystemTexts', 'PUT', null, ['admin.text.update']],
    ];

    public function getDescription(): string
    {
        return 'Text store part 3: the public texts route and the admin system texts routes';
    }

    public function up(Schema $schema): void
    {
        foreach (self::ROUTES as [$name, $path, $controller, $method, $requirements, $permissions]) {
            $this->addSql('DELETE FROM api_routes WHERE route_name = ? AND version = ?', [$name, self::VERSION]);
            $this->addSql(
                'INSERT INTO api_routes (route_name, version, path, controller, methods, requirements, params, id_plugins, is_public) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, ?)',
                [$name, self::VERSION, $path, self::ROUTE_CONTROLLER_PREFIX . $controller, $method, $requirements, $permissions === [] ? 1 : 0],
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
        $placeholders = implode(',', array_fill(0, count($routeNames), '?'));
        $this->addSql(
            'DELETE rarp FROM rel_api_routes_permissions rarp INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . "WHERE ar.route_name IN ($placeholders) AND ar.version = ?",
            [...$routeNames, self::VERSION],
        );
        $this->addSql("DELETE FROM api_routes WHERE route_name IN ($placeholders) AND version = ?", [...$routeNames, self::VERSION]);
    }
}

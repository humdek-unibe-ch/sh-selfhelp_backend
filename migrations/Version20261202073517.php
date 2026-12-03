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
 * The export and import of translation files (translation-fallback task, Part 4, contracts C11 and C12).
 *
 *  - `GET /admin/translations/export` (XLIFF 1.2 or CSV of the texts the caller may read)
 *  - `POST /admin/translations/import/preview` (dry run of an uploaded file; nothing is written)
 *  - `POST /admin/translations/import/apply` (re-reads the file and writes through the same path as the screen save)
 *
 * The export and the preview pass with `admin.language.read`. The apply route passes when the caller holds any one of
 * `admin.page.update`, `admin.action.update`, `admin.navigation.update` or `admin.data.read`; what a caller may change
 * is decided per text. Going back removes the three routes.
 *
 * Created with the migration generator and completed by hand.
 */
final class Version20261202073517 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const ROUTE_CONTROLLER_PREFIX = 'App\\Controller\\Api\\V1\\';

    /**
     * Name, path, controller (below `App\Controller\Api\V1\`), HTTP method, path requirements, the permissions of
     * which any one passes the route.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: list<string>}>
     */
    private const ROUTES = [
        ['admin_translations_export', '/admin/translations/export', 'Admin\\AdminTranslationController::export', 'GET', null, ['admin.language.read']],
        ['admin_translations_import_preview', '/admin/translations/import/preview', 'Admin\\AdminTranslationController::importPreview', 'POST', null, ['admin.language.read']],
        ['admin_translations_import_apply', '/admin/translations/import/apply', 'Admin\\AdminTranslationController::importApply', 'POST', null, ['admin.page.update', 'admin.action.update', 'admin.navigation.update', 'admin.data.read']],
    ];

    public function getDescription(): string
    {
        return 'Translations export and import: GET /admin/translations/export, POST /admin/translations/import/preview and /import/apply.';
    }

    public function up(Schema $schema): void
    {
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
            'DELETE rarp FROM rel_api_routes_permissions rarp '
            . 'INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . "WHERE ar.route_name IN ($routePlaceholders) AND ar.version = ?",
            [...$routeNames, self::VERSION],
        );
        $this->addSql(
            "DELETE FROM api_routes WHERE route_name IN ($routePlaceholders) AND version = ?",
            [...$routeNames, self::VERSION],
        );
    }
}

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
 * The Translations workbench and the history of a menu item (translation-fallback task, Part 3, contracts C3 to C7).
 *
 *  - The routes `GET /admin/translations/entries`, `PUT /admin/translations/entries`,
 *    `GET /admin/translations/summary`, `GET /admin/translations/unpublished` and
 *    `GET /admin/navigation/items/{item_id}/history`, each with its permissions (rule 4.9). The save route passes
 *    when the caller holds any one of `admin.page.update`, `admin.action.update`, `admin.navigation.update` or
 *    `admin.data.read`; what a caller may change is decided per text, by the rights of its page, action, menu item or
 *    table.
 *  - The revision source `translation` (lookup `dataRevisionSources`): the door of a text written by the
 *    Translations screen or a translation import.
 *
 * Nothing is converted and no table or column is added: the journal kind `navigation_item` needs no schema (the
 * journal is generic). Going back removes the routes and the lookup row; the revisions that used the door are
 * re-pointed to `admin` first (the source column is NOT NULL and history is never deleted).
 *
 * Created with the migration generator and completed by hand.
 */
final class Version20261201170929 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const ROUTE_CONTROLLER_PREFIX = 'App\\Controller\\Api\\V1\\';

    private const SOURCE = 'translation';

    /**
     * Name, path, controller (below `App\Controller\Api\V1\`), HTTP method, path requirements, the permissions of
     * which any one passes the route.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: list<string>}>
     */
    private const ROUTES = [
        ['admin_translations_entries_get', '/admin/translations/entries', 'Admin\\AdminTranslationController::getEntries', 'GET', null, ['admin.language.read']],
        ['admin_translations_entries_save', '/admin/translations/entries', 'Admin\\AdminTranslationController::saveEntries', 'PUT', null, ['admin.page.update', 'admin.action.update', 'admin.navigation.update', 'admin.data.read']],
        ['admin_translations_summary', '/admin/translations/summary', 'Admin\\AdminTranslationController::getSummary', 'GET', null, ['admin.language.read']],
        ['admin_translations_unpublished', '/admin/translations/unpublished', 'Admin\\AdminTranslationController::getUnpublished', 'GET', null, ['admin.language.read']],
        ['admin_navigation_menu_item_history', '/admin/navigation/items/{item_id}/history', 'Admin\\AdminNavigationController::getMenuItemHistory', 'GET', '{"item_id":"[0-9]+"}', ['admin.navigation.read']],
    ];

    public function getDescription(): string
    {
        return 'Translations workbench: the routes GET/PUT /admin/translations/entries, GET /admin/translations/summary and /unpublished, GET /admin/navigation/items/{item_id}/history, and the revision source translation.';
    }

    public function up(Schema $schema): void
    {
        // --- The door -----------------------------------------------------------------------------------------------
        $this->addSql(
            'INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) VALUES (?, ?, ?, ?)',
            ['dataRevisionSources', self::SOURCE, 'Translation', 'Written through the Translations screen or a translation import'],
        );

        // --- The routes and their permissions -----------------------------------------------------------------------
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

        // --- The door: the revisions that used it move to `admin`, then the row goes --------------------------------
        $this->addSql(
            "UPDATE revisions SET id_sources = (SELECT id FROM lookups WHERE type_code = 'dataRevisionSources' AND lookup_code = 'admin') "
            . "WHERE id_sources = (SELECT id FROM lookups WHERE type_code = 'dataRevisionSources' AND lookup_code = ?)",
            [self::SOURCE],
        );
        $this->addSql("DELETE FROM lookups WHERE type_code = 'dataRevisionSources' AND lookup_code = ?", [self::SOURCE]);
    }
}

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
 * Participant activity: events table, group and user flags, settings page, section
 * setting `track_clicks`, permissions and routes (D321; task
 * `2026-12-16-pre-release-architecture` P7).
 *
 * Generated with `doctrine:migrations:diff` and completed by hand (settings page,
 * fields, permissions, routes). Nothing is back-filled (rule 8.4).
 */
final class Version20261217075246 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const ROUTE_CONTROLLER_PREFIX = 'App\\Controller\\Api\\V1\\';

    private const PAGE_TYPE = 'activity_tracking';

    private const PAGE_KEYWORD = 'tpfwb-activity-tracking';

    /** @var array<string, string> name => description */
    private const PERMISSIONS = [
        'admin.activity.read' => 'See participants\' activity and its setup',
        'admin.activity.update' => 'Change how participant activity is recorded',
    ];

    /**
     * Name, field type, default stored as a page property, editor title, help, optional JSON config.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string|null}>
     */
    private const SETTINGS_FIELDS = [
        ['activity_enabled', 'checkbox', '0', 'Activity tracking on', 'Nothing is recorded while this is off.', null],
        ['activity_track_page_time', 'checkbox', '1', 'Record page time', 'Record when a page is opened, how long it stays visible, and when it is left.', null],
        ['activity_track_clicks', 'checkbox', '0', 'Record clicks', 'Record completed clicks on sections marked "Record clicks".', null],
        ['activity_audience', 'select', 'all_users', 'Who is tracked', 'All signed-in users, or only members of groups marked as tracked.', '{"options":[{"text":"All signed-in users","value":"all_users"},{"text":"Members of tracked groups","value":"tracked_groups"}],"clearable":false}'],
        ['activity_personal_choice', 'select', 'opt_in', 'Personal choice', 'Always on, participants switch it on, or participants may switch it off.', '{"options":[{"text":"Always on","value":"none"},{"text":"They switch it on (opt-in)","value":"opt_in"},{"text":"They may switch it off (opt-out)","value":"opt_out"}],"clearable":false}'],
        ['activity_pages_mode', 'select', 'all_except', 'Pages', 'Track every page except the list, or only the pages on the list.', '{"options":[{"text":"Every page except the list","value":"all_except"},{"text":"Only the pages on the list","value":"only_selected"}],"clearable":false}'],
        ['activity_pages', 'json', '[]', 'Page list', 'Page ids the pages mode names.', null],
        ['activity_retention_days', 'number', '365', 'Activity retention days', 'Days to keep activity events; 0 keeps them for ever.', null],
    ];

    /**
     * Name, path, controller (below `App\Controller\Api\V1\`), HTTP method, path requirements, is_public,
     * the permissions of which any one passes the route.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: int, 6: list<string>}>
     */
    private const ROUTES = [
        ['activity_events_ingest', '/activity/events', 'Frontend\ActivityController::ingest', 'POST', null, 1, []],
        ['auth_user_activity_preference_update', '/auth/user/activity-preference', 'Auth\ProfileController::updateActivityPreference', 'PUT', null, 1, []],
        ['admin_activity_settings_get', '/admin/activity/settings', 'Admin\AdminActivityController::getSettings', 'GET', null, 0, ['admin.activity.read']],
        ['admin_activity_settings_update', '/admin/activity/settings', 'Admin\AdminActivityController::updateSettings', 'PUT', null, 0, ['admin.activity.update']],
        ['admin_activity_settings_history', '/admin/activity/settings/history', 'Admin\AdminActivityController::getSettingsHistory', 'GET', null, 0, ['admin.activity.read']],
        ['admin_activity_events', '/admin/activity/events', 'Admin\AdminActivityController::listEvents', 'GET', null, 0, ['admin.activity.read']],
        ['admin_activity_export', '/admin/activity/export', 'Admin\AdminActivityController::export', 'GET', null, 0, ['admin.activity.read']],
    ];

    public function getDescription(): string
    {
        return 'Participant activity events, settings page, track_clicks, group and user flags, permissions and routes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE activity_events (id BIGINT AUTO_INCREMENT NOT NULL, client_event_id CHAR(36) NOT NULL, session_id CHAR(36) NOT NULL, kind VARCHAR(16) NOT NULL, client_type VARCHAR(16) NOT NULL, client_version VARCHAR(32) DEFAULT NULL, page_ref VARCHAR(191) NOT NULL, id_sections INT DEFAULT NULL, started_at DATETIME(3) NOT NULL, ended_at DATETIME(3) DEFAULT NULL, visible_ms INT DEFAULT NULL, is_test TINYINT NOT NULL, id_scheduled_jobs INT DEFAULT NULL, created_at DATETIME NOT NULL, id_users INT NOT NULL, id_pages INT NOT NULL, INDEX IDX_1F1B74AFA06E4D9 (id_users), INDEX IDX_1F1B74ACEF1A445 (id_pages), INDEX idx_activity_events_user_time (id_users, started_at), INDEX idx_activity_events_page_time (id_pages, started_at), UNIQUE INDEX uq_activity_events_client (id_users, client_event_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_ai_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE activity_events ADD CONSTRAINT FK_1F1B74AFA06E4D9 FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE activity_events ADD CONSTRAINT FK_1F1B74ACEF1A445 FOREIGN KEY (id_pages) REFERENCES pages (id)');
        $this->addSql('ALTER TABLE `groups` ADD track_activity TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE users ADD activity_choice SMALLINT DEFAULT NULL');

        $this->seedSettingsPage();
        $this->seedTrackClicks();
        $this->seedProfileActivityFields();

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
            ['admin.activity.read', 'admin.activity.update'],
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
            ['admin.activity.read', 'admin.activity.update'],
        );
        $this->addSql('DELETE FROM permissions WHERE name IN (?, ?)', ['admin.activity.read', 'admin.activity.update']);

        $this->addSql(
            "DELETE rfs FROM rel_fields_styles rfs INNER JOIN fields f ON f.id = rfs.id_fields WHERE f.name = 'track_clicks' AND f.id_plugins IS NULL",
        );
        $this->addSql("DELETE FROM fields WHERE name = 'track_clicks' AND id_plugins IS NULL");

        $this->addSql(
            "DELETE t FROM texts t INNER JOIN fields f ON f.name = t.text_key WHERE f.name IN ('activity_share_label', 'activity_share_description') AND f.id_plugins IS NULL",
        );
        $this->addSql(
            "DELETE rfs FROM rel_fields_styles rfs INNER JOIN fields f ON f.id = rfs.id_fields WHERE f.name IN ('activity_share_label', 'activity_share_description') AND f.id_plugins IS NULL",
        );
        $this->addSql("DELETE FROM fields WHERE name IN ('activity_share_label', 'activity_share_description') AND id_plugins IS NULL");

        $fieldNames = array_map(static fn (array $field): string => $field[0], self::SETTINGS_FIELDS);
        $fieldPlaceholders = implode(',', array_fill(0, count($fieldNames), '?'));
        $this->addSql(
            "DELETE pp FROM page_properties pp INNER JOIN fields f ON f.id = pp.id_fields WHERE f.name IN ($fieldPlaceholders)",
            $fieldNames,
        );
        $this->addSql(
            "DELETE rfp FROM rel_fields_page_types rfp INNER JOIN fields f ON f.id = rfp.id_fields WHERE f.name IN ($fieldPlaceholders)",
            $fieldNames,
        );
        $this->addSql("DELETE FROM fields WHERE name IN ($fieldPlaceholders) AND id_plugins IS NULL", $fieldNames);
        $this->addSql('DELETE FROM pages WHERE keyword = ?', [self::PAGE_KEYWORD]);
        $this->addSql('DELETE FROM page_types WHERE name = ?', [self::PAGE_TYPE]);

        $this->addSql('ALTER TABLE activity_events DROP FOREIGN KEY FK_1F1B74AFA06E4D9');
        $this->addSql('ALTER TABLE activity_events DROP FOREIGN KEY FK_1F1B74ACEF1A445');
        $this->addSql('DROP TABLE activity_events');
        $this->addSql('ALTER TABLE `groups` DROP track_activity');
        $this->addSql('ALTER TABLE users DROP activity_choice');
    }

    private function seedSettingsPage(): void
    {
        $this->addSql(
            "INSERT INTO page_types (name, kind) SELECT ?, 'settings' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM page_types WHERE name = ?)",
            [self::PAGE_TYPE, self::PAGE_TYPE],
        );
        $this->addSql(
            'INSERT INTO pages (keyword, url, id_parent_page, is_headless, id_page_types, id_page_access_types, is_open_access) '
            . "SELECT ?, NULL, NULL, 0, pt.id, (SELECT id FROM lookups WHERE type_code = 'pageAccessTypes' AND lookup_code = 'mobile_and_web' LIMIT 1), 0 "
            . 'FROM page_types pt WHERE pt.name = ? AND NOT EXISTS (SELECT 1 FROM pages WHERE keyword = ?)',
            [self::PAGE_KEYWORD, self::PAGE_TYPE, self::PAGE_KEYWORD],
        );

        foreach (self::SETTINGS_FIELDS as [$name, $type, $default, $title, $help, $config]) {
            $this->addSql(
                'INSERT INTO fields (name, id_field_types, translatable, config) SELECT ?, ft.id, 0, ? FROM field_types ft '
                . 'WHERE ft.name = ? AND NOT EXISTS (SELECT 1 FROM fields x WHERE x.name = ?) LIMIT 1',
                [$name, $config, $type, $name],
            );
            $this->addSql(
                'INSERT IGNORE INTO rel_fields_page_types (id_page_types, id_fields, default_value, help, title) '
                . 'SELECT pt.id, f.id, ?, ?, ? FROM page_types pt INNER JOIN fields f ON f.name = ? WHERE pt.name = ?',
                [$default, $help, $title, $name, self::PAGE_TYPE],
            );
            $this->addSql(
                'INSERT INTO page_properties (id_pages, id_fields, content) '
                . 'SELECT p.id, f.id, ? FROM pages p INNER JOIN fields f ON f.name = ? '
                . 'WHERE p.keyword = ? AND NOT EXISTS ('
                . 'SELECT 1 FROM page_properties pp WHERE pp.id_pages = p.id AND pp.id_fields = f.id)',
                [$default, $name, self::PAGE_KEYWORD],
            );
        }
    }

    private function seedTrackClicks(): void
    {
        $this->addSql(
            'INSERT INTO fields (name, id_field_types, translatable, config, id_plugins) '
            . "SELECT 'track_clicks', ft.id, 0, NULL, NULL FROM field_types ft WHERE ft.name = 'checkbox' "
            . "AND NOT EXISTS (SELECT 1 FROM fields x WHERE x.name = 'track_clicks') LIMIT 1",
        );
        $this->addSql(
            'INSERT INTO rel_fields_styles (id_styles, id_fields, default_value, help, disabled, hidden, title) '
            . 'SELECT s.id, f.id, NULL, ?, 0, 0, ? FROM styles s INNER JOIN fields f ON f.name = ? '
            . 'WHERE NOT EXISTS (SELECT 1 FROM rel_fields_styles x WHERE x.id_styles = s.id AND x.id_fields = f.id)',
            ['Record completed clicks on this section when click tracking is on.', 'Record clicks', 'track_clicks'],
        );
    }

    private function seedProfileActivityFields(): void
    {
        $fields = [
            ['activity_share_label', 'text', 'Share my activity with the study team', 'Label of the activity share switch on the profile.', 'Meine Aktivität mit dem Studienteam teilen'],
            ['activity_share_description', 'text', 'Which pages you open and how long you stay. You can change this at any time.', 'Help under the activity share switch on the profile.', 'Welche Seiten Sie öffnen und wie lange Sie dort bleiben. Sie können das jederzeit ändern.'],
        ];
        foreach ($fields as [$name, $type, $default, $help, $german]) {
            $this->addSql(
                'INSERT INTO fields (name, id_field_types, translatable, config) SELECT ?, ft.id, 1, NULL FROM field_types ft '
                . 'WHERE ft.name = ? AND NOT EXISTS (SELECT 1 FROM fields x WHERE x.name = ?) LIMIT 1',
                [$name, $type, $name],
            );
            $this->addSql(
                'INSERT IGNORE INTO rel_fields_styles (id_styles, id_fields, default_value, help, disabled, hidden, title) '
                . 'SELECT s.id, f.id, ?, ?, 0, 0, ? FROM styles s INNER JOIN fields f ON f.name = ? WHERE s.name = ?',
                [$default, $help, $default, $name, 'profile'],
            );
            $this->addSql(
                'INSERT INTO texts (id_text_owner_kinds, owner_id, text_key, id_languages, content, updated_at) '
                . 'SELECT k.id, sec.id, ?, l.id, ?, UTC_TIMESTAMP() FROM sections sec '
                . "INNER JOIN lookups k ON k.type_code = 'textOwnerKinds' AND k.lookup_code = 'section' "
                . "INNER JOIN languages l ON l.locale = 'en-GB' "
                . "WHERE sec.name = 'profile-sys-profile' AND NOT EXISTS ("
                . 'SELECT 1 FROM texts x WHERE x.id_text_owner_kinds = k.id AND x.owner_id = sec.id AND x.text_key = ? AND x.id_languages = l.id)',
                [$name, $default, $name],
            );
            $this->addSql(
                'INSERT INTO texts (id_text_owner_kinds, owner_id, text_key, id_languages, content, updated_at) '
                . 'SELECT k.id, sec.id, ?, l.id, ?, UTC_TIMESTAMP() FROM sections sec '
                . "INNER JOIN lookups k ON k.type_code = 'textOwnerKinds' AND k.lookup_code = 'section' "
                . "INNER JOIN languages l ON l.locale = 'de-CH' "
                . "WHERE sec.name = 'profile-sys-profile' AND NOT EXISTS ("
                . 'SELECT 1 FROM texts x WHERE x.id_text_owner_kinds = k.id AND x.owner_id = sec.id AND x.text_key = ? AND x.id_languages = l.id)',
                [$name, $german, $name],
            );
        }
    }
}

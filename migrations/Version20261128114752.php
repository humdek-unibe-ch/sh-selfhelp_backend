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
 * Actions and jobs rework (Part 3 of the December 2026 revision rework): action versions in the journal, a trigger
 * log per trigger, seeded randomization with counts, assignments and sequences, the "needs attention" list, the
 * planning job, delivery that can be unknown, and per-action grants.
 *
 *  - `actions`: `id_data_tables` is nullable (the group, registration, inactivity and time triggers have no table),
 *    `trigger_config`, `random_seed` (C9) and `paused_at` (C5) are new. Every version of an action is a revision of
 *    the journal (kind `action`), so there is no version column.
 *  - `scheduled_jobs`: `action_ref`, `position`, `arm`, `id_action_trigger_logs`, `reason`, `attempt`,
 *    `id_subject_users` and `redacted_at` (C5, C18, C20).
 *  - New tables: `action_trigger_logs`, `action_randomization_counts`, `action_assignments`,
 *    `action_random_sequences`, `attention_items`.
 *  - Lookups: the trigger types of the non-record triggers, the schedule type `from_record_field`, the core job types
 *    of the planner, the job statuses `skipped` and `delivery_unknown`, and the resource type `action`.
 *  - Permissions `admin.action.create` (the right of `POST /admin/actions`, until now `admin.action.update`) and
 *    `admin.action.arms.read` (C10); both go to every role that holds `admin.action.update`, so nobody who edits
 *    actions today loses the route. A role created later gets neither until an administrator gives it.
 *  - The `api_routes` rows (with their permissions) of pause, resume, dry run, restore, history, compare, trigger
 *    logs, resolve-delivery, the attention list, its resolve route and the test clock.
 *
 * Created with `doctrine:migrations:diff` and completed by hand (lookups, permissions, routes, `down()`). Nothing is
 * copied or converted (rule 8.4: before 1.0 every environment starts from a brand-new database).
 */
final class Version20261128114752 extends AbstractMigration
{
    private const VERSION = 'v1';

    private const CONTROLLER_NAMESPACE = 'App\\Controller\\Api\\V1\\Admin\\';

    /**
     * Name, path, controller method, HTTP method, path requirements, permission.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string|null, 5: string}>
     */
    private const ROUTES = [
        ['admin_actions_pause', '/admin/actions/{actionId}/pause', 'AdminActionController::pauseAction', 'POST', '{"actionId":"[0-9]+"}', 'admin.action.update'],
        ['admin_actions_resume', '/admin/actions/{actionId}/resume', 'AdminActionController::resumeAction', 'POST', '{"actionId":"[0-9]+"}', 'admin.action.update'],
        ['admin_actions_dry_run', '/admin/actions/{actionId}/dry-run', 'AdminActionController::dryRunAction', 'POST', '{"actionId":"[0-9]+"}', 'admin.action.read'],
        ['admin_actions_restore', '/admin/actions/{actionId}/restore', 'AdminActionController::restoreAction', 'POST', '{"actionId":"[0-9]+"}', 'admin.action.delete'],
        ['admin_actions_history', '/admin/actions/{actionId}/history', 'AdminActionController::getActionHistory', 'GET', '{"actionId":"[0-9]+"}', 'admin.action.read'],
        ['admin_actions_compare', '/admin/actions/{actionId}/compare', 'AdminActionController::compareActionVersions', 'GET', '{"actionId":"[0-9]+"}', 'admin.action.read'],
        ['admin_actions_trigger_logs', '/admin/actions/{actionId}/trigger-logs', 'AdminActionController::getActionTriggerLogs', 'GET', '{"actionId":"[0-9]+"}', 'admin.action.read'],
        ['admin_scheduled_jobs_resolve_delivery', '/admin/scheduled-jobs/{jobId}/resolve-delivery', 'AdminScheduledJobController::resolveDelivery', 'POST', '{"jobId":"[0-9]+"}', 'admin.scheduled_job.manage'],
        ['admin_attention_list', '/admin/attention', 'AdminAttentionController::listItems', 'GET', null, 'admin.scheduled_job.read'],
        ['admin_attention_resolve', '/admin/attention/{itemId}/resolve', 'AdminAttentionController::resolveItem', 'POST', '{"itemId":"[0-9]+"}', 'admin.scheduled_job.manage'],
        ['admin_users_test_clock', '/admin/users/{userId}/test-clock', 'AdminUserController::setTestClock', 'POST', '{"userId":"[0-9]+"}', 'admin.user.update'],
    ];

    /**
     * Type code, lookup code, value, description.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private const LOOKUPS = [
        ['actionTriggerTypes', 'group_joined', 'Group joined', 'A user was added to one of the chosen groups'],
        ['actionTriggerTypes', 'group_left', 'Group left', 'A user was removed from one of the chosen groups'],
        ['actionTriggerTypes', 'user_registered', 'Registered', 'A user finished registering'],
        ['actionTriggerTypes', 'user_inactive', 'Inactive', 'A user has not signed in for the chosen number of days'],
        ['actionTriggerTypes', 'time', 'Time of day', 'A time of day came for the members of the chosen groups'],
        ['actionScheduleTypes', 'from_record_field', 'From a record field', 'The job runs relative to a date taken from a field of the record'],
        ['jobTypes', 'action_plan', 'Action planning', 'Plans the jobs of the actions a trigger matched'],
        ['jobTypes', 'user_inactive_scan', 'Inactivity scan', 'Finds the users an inactivity trigger applies to'],
        ['jobTypes', 'time_trigger', 'Time trigger', 'Starts a time-triggered action at its time of day'],
        ['scheduledJobsStatus', 'skipped', 'Skipped', 'The job did not run on purpose: its condition was false or a stop rule applied'],
        ['scheduledJobsStatus', 'delivery_unknown', 'Delivery unknown', 'The job was started and never finished; nobody knows whether the message was sent'],
        ['resourceTypes', 'action', 'Action', 'An action: grants are made per action'],
    ];

    private const NEW_PERMISSIONS = [
        'admin.action.create' => 'Can create actions',
        'admin.action.arms.read' => 'Can see which arm of a randomized action a participant is in and the content of randomized blocks',
    ];

    public function getDescription(): string
    {
        return 'Actions and jobs rework: action versions, trigger logs, seeded randomization, needs-attention list, planning job, delivery unknown, per-action grants.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE action_assignments (
              id INT AUTO_INCREMENT NOT NULL,
              block_keys JSON NOT NULL,
              method VARCHAR(24) NOT NULL,
              random_elements INT DEFAULT 1 NOT NULL,
              sequence VARCHAR(8) NOT NULL,
              position INT DEFAULT NULL,
              inputs JSON NOT NULL,
              action_ref VARCHAR(191) NOT NULL,
              algorithm VARCHAR(32) NOT NULL,
              assigned_at DATETIME NOT NULL,
              id_actions INT NOT NULL,
              id_users INT NOT NULL,
              INDEX idx_action_assignments_id_actions (id_actions),
              INDEX idx_action_assignments_id_users (id_users),
              UNIQUE INDEX uq_action_assignments_id_actions_id_users (id_actions, id_users),
              PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE action_random_sequences (
              id INT AUTO_INCREMENT NOT NULL,
              sequence VARCHAR(8) NOT NULL,
              position INT DEFAULT 0 NOT NULL,
              id_actions INT NOT NULL,
              INDEX idx_action_random_sequences_id_actions (id_actions),
              UNIQUE INDEX uq_action_random_sequences_id_actions_sequence (id_actions, sequence),
              PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE action_randomization_counts (
              id INT AUTO_INCREMENT NOT NULL,
              block_key VARCHAR(32) NOT NULL,
              picked_count INT DEFAULT 0 NOT NULL,
              id_actions INT NOT NULL,
              INDEX idx_action_randomization_counts_id_actions (id_actions),
              UNIQUE INDEX uq_action_randomization_counts_id_actions_block_key (id_actions, block_key),
              PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE action_trigger_logs (
              id INT AUTO_INCREMENT NOT NULL,
              action_ref VARCHAR(191) NOT NULL,
              record_ref VARCHAR(191) DEFAULT NULL,
              trigger_type VARCHAR(32) NOT NULL,
              occurred_at DATETIME NOT NULL,
              outcome JSON NOT NULL,
              id_scheduled_jobs INT DEFAULT NULL,
              id_actions INT NOT NULL,
              id_users INT DEFAULT NULL,
              INDEX idx_action_trigger_logs_id_actions (id_actions),
              INDEX idx_action_trigger_logs_id_users (id_users),
              INDEX idx_action_trigger_logs_record_ref (record_ref),
              INDEX idx_action_trigger_logs_occurred_at (occurred_at),
              INDEX idx_action_trigger_logs_id_scheduled_jobs (id_scheduled_jobs),
              INDEX idx_action_trigger_logs_id_actions_id_users_occurred_at (
                id_actions, id_users, occurred_at
              ),
              UNIQUE INDEX uq_action_trigger_logs_id_scheduled_jobs_id_actions (id_scheduled_jobs, id_actions),
              PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE attention_items (
              id INT AUTO_INCREMENT NOT NULL,
              kind VARCHAR(32) NOT NULL,
              action_ref VARCHAR(191) DEFAULT NULL,
              record_ref VARCHAR(191) DEFAULT NULL,
              detail JSON NOT NULL,
              created_at DATETIME NOT NULL,
              open_key VARCHAR(191) DEFAULT NULL,
              resolved_at DATETIME DEFAULT NULL,
              resolution VARCHAR(8) DEFAULT NULL,
              note LONGTEXT DEFAULT NULL,
              id_actions INT DEFAULT NULL,
              id_users INT DEFAULT NULL,
              id_scheduled_jobs INT DEFAULT NULL,
              id_resolved_by_users INT DEFAULT NULL,
              INDEX idx_attention_items_kind (kind),
              INDEX idx_attention_items_id_actions (id_actions),
              INDEX idx_attention_items_id_users (id_users),
              INDEX idx_attention_items_id_scheduled_jobs (id_scheduled_jobs),
              INDEX idx_attention_items_id_resolved_by_users (id_resolved_by_users),
              INDEX idx_attention_items_resolved_at (resolved_at),
              UNIQUE INDEX uq_attention_items_open_key (open_key),
              PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
        SQL);
        $this->addSql('ALTER TABLE action_assignments ADD CONSTRAINT FK_4B58D919DBD5589F FOREIGN KEY (id_actions) REFERENCES actions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE action_assignments ADD CONSTRAINT FK_4B58D919FA06E4D9 FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE action_random_sequences ADD CONSTRAINT FK_D0C68E3DDBD5589F FOREIGN KEY (id_actions) REFERENCES actions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE action_randomization_counts ADD CONSTRAINT FK_5DCC6E91DBD5589F FOREIGN KEY (id_actions) REFERENCES actions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE action_trigger_logs ADD CONSTRAINT FK_5D97A751DBD5589F FOREIGN KEY (id_actions) REFERENCES actions (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE action_trigger_logs ADD CONSTRAINT FK_5D97A751FA06E4D9 FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE attention_items ADD CONSTRAINT FK_100F2246DBD5589F FOREIGN KEY (id_actions) REFERENCES actions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE attention_items ADD CONSTRAINT FK_100F2246FA06E4D9 FOREIGN KEY (id_users) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE attention_items ADD CONSTRAINT FK_100F22465A3497EA FOREIGN KEY (id_scheduled_jobs) REFERENCES scheduled_jobs (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE attention_items ADD CONSTRAINT FK_100F2246C93D910B FOREIGN KEY (id_resolved_by_users) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql(<<<'SQL'
            ALTER TABLE
              actions
            ADD
              trigger_config JSON DEFAULT NULL,
            ADD
              random_seed VARCHAR(32) DEFAULT NULL,
            ADD
              paused_at DATETIME DEFAULT NULL,
            CHANGE
              id_data_tables id_data_tables INT DEFAULT NULL
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
              scheduled_jobs
            ADD
              action_ref VARCHAR(191) DEFAULT NULL,
            ADD
              position JSON DEFAULT NULL,
            ADD
              arm JSON DEFAULT NULL,
            ADD
              reason VARCHAR(64) DEFAULT NULL,
            ADD
              attempt INT DEFAULT 1 NOT NULL,
            ADD
              redacted_at DATETIME DEFAULT NULL,
            ADD
              id_action_trigger_logs INT DEFAULT NULL,
            ADD
              id_subject_users INT DEFAULT NULL
        SQL);
        $this->addSql('ALTER TABLE scheduled_jobs ADD CONSTRAINT FK_67522AEC1B7D3B9A FOREIGN KEY (id_action_trigger_logs) REFERENCES action_trigger_logs (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE scheduled_jobs ADD CONSTRAINT FK_67522AECBB38B554 FOREIGN KEY (id_subject_users) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_scheduled_jobs_action_ref ON scheduled_jobs (action_ref)');
        $this->addSql('CREATE INDEX idx_scheduled_jobs_id_action_trigger_logs ON scheduled_jobs (id_action_trigger_logs)');
        $this->addSql('CREATE INDEX idx_scheduled_jobs_id_subject_users ON scheduled_jobs (id_subject_users)');

        // --- Lookups ------------------------------------------------------------------------------------------------
        foreach (self::LOOKUPS as [$type, $code, $value, $description]) {
            $this->addSql(
                'INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) VALUES (?, ?, ?, ?)',
                [$type, $code, $value, $description],
            );
        }

        // --- Permissions: whoever may update actions today may also create them and see the arms ---------------------
        foreach (self::NEW_PERMISSIONS as $name => $description) {
            $this->addSql('INSERT IGNORE INTO permissions (name, description) VALUES (?, ?)', [$name, $description]);
        }
        $names = array_keys(self::NEW_PERMISSIONS);
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $this->addSql(
            'INSERT IGNORE INTO rel_permissions_roles (id_permissions, id_roles) '
            . 'SELECT pn.id, rpr.id_roles FROM rel_permissions_roles rpr '
            . "INNER JOIN permissions pu ON pu.id = rpr.id_permissions AND pu.name = 'admin.action.update' "
            . "INNER JOIN permissions pn ON pn.name IN ($placeholders)",
            $names,
        );

        // `POST /admin/actions` gets its own right: creating is no longer the same as updating.
        $this->addSql(
            'DELETE rarp FROM rel_api_routes_permissions rarp '
            . 'INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . 'INNER JOIN permissions p ON p.id = rarp.id_permissions '
            . "WHERE ar.route_name = 'admin_actions_create' AND ar.version = ? AND p.name = 'admin.action.update'",
            [self::VERSION],
        );
        $this->addSql(
            'INSERT IGNORE INTO rel_api_routes_permissions (id_api_routes, id_permissions) '
            . "SELECT ar.id, p.id FROM api_routes ar JOIN permissions p ON p.name = 'admin.action.create' "
            . "WHERE ar.route_name = 'admin_actions_create' AND ar.version = ?",
            [self::VERSION],
        );

        // --- The routes ---------------------------------------------------------------------------------------------
        foreach (self::ROUTES as [$name, $path, $controller, $method, $requirements, $permission]) {
            $this->addSql('DELETE FROM api_routes WHERE route_name = ? AND version = ?', [$name, self::VERSION]);
            $this->addSql(
                'INSERT INTO api_routes (route_name, version, path, controller, methods, requirements, params, id_plugins) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL)',
                [$name, self::VERSION, $path, self::CONTROLLER_NAMESPACE . $controller, $method, $requirements],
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

        $this->addSql(
            'DELETE rarp FROM rel_api_routes_permissions rarp '
            . 'INNER JOIN api_routes ar ON ar.id = rarp.id_api_routes '
            . 'INNER JOIN permissions p ON p.id = rarp.id_permissions '
            . "WHERE ar.route_name = 'admin_actions_create' AND ar.version = ? AND p.name = 'admin.action.create'",
            [self::VERSION],
        );
        $this->addSql(
            'INSERT IGNORE INTO rel_api_routes_permissions (id_api_routes, id_permissions) '
            . "SELECT ar.id, p.id FROM api_routes ar JOIN permissions p ON p.name = 'admin.action.update' "
            . "WHERE ar.route_name = 'admin_actions_create' AND ar.version = ?",
            [self::VERSION],
        );

        // --- Permissions --------------------------------------------------------------------------------------------
        $names = array_keys(self::NEW_PERMISSIONS);
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $this->addSql(
            'DELETE rpr FROM rel_permissions_roles rpr INNER JOIN permissions p ON p.id = rpr.id_permissions '
            . "WHERE p.name IN ($placeholders)",
            $names,
        );
        $this->addSql("DELETE FROM permissions WHERE name IN ($placeholders)", $names);

        // --- Lookups ------------------------------------------------------------------------------------------------
        foreach (self::LOOKUPS as [$type, $code]) {
            $this->addSql('DELETE FROM lookups WHERE type_code = ? AND lookup_code = ?', [$type, $code]);
        }

        // --- Schema -------------------------------------------------------------------------------------------------
        $this->addSql('ALTER TABLE action_assignments DROP FOREIGN KEY FK_4B58D919DBD5589F');
        $this->addSql('ALTER TABLE action_assignments DROP FOREIGN KEY FK_4B58D919FA06E4D9');
        $this->addSql('ALTER TABLE action_random_sequences DROP FOREIGN KEY FK_D0C68E3DDBD5589F');
        $this->addSql('ALTER TABLE action_randomization_counts DROP FOREIGN KEY FK_5DCC6E91DBD5589F');
        $this->addSql('ALTER TABLE scheduled_jobs DROP FOREIGN KEY FK_67522AEC1B7D3B9A');
        $this->addSql('ALTER TABLE scheduled_jobs DROP FOREIGN KEY FK_67522AECBB38B554');
        $this->addSql('ALTER TABLE action_trigger_logs DROP FOREIGN KEY FK_5D97A751DBD5589F');
        $this->addSql('ALTER TABLE action_trigger_logs DROP FOREIGN KEY FK_5D97A751FA06E4D9');
        $this->addSql('ALTER TABLE attention_items DROP FOREIGN KEY FK_100F2246DBD5589F');
        $this->addSql('ALTER TABLE attention_items DROP FOREIGN KEY FK_100F2246FA06E4D9');
        $this->addSql('ALTER TABLE attention_items DROP FOREIGN KEY FK_100F22465A3497EA');
        $this->addSql('ALTER TABLE attention_items DROP FOREIGN KEY FK_100F2246C93D910B');
        $this->addSql('DROP TABLE action_assignments');
        $this->addSql('DROP TABLE action_random_sequences');
        $this->addSql('DROP TABLE action_randomization_counts');
        $this->addSql('DROP TABLE attention_items');
        $this->addSql('DROP TABLE action_trigger_logs');
        // MySQL refuses to make a column NOT NULL while a foreign key uses it (error 1832): the key goes for the change
        // and comes back as the previous migration left it. An action without a table (a trigger that belongs to no
        // record) cannot exist before this migration: with one in the table the change fails and nothing is removed.
        $this->addSql('ALTER TABLE actions DROP FOREIGN KEY fk_actions_id_data_tables');
        $this->addSql(<<<'SQL'
            ALTER TABLE
              actions
            DROP
              trigger_config,
            DROP
              random_seed,
            DROP
              paused_at,
            CHANGE
              id_data_tables id_data_tables INT NOT NULL
        SQL);
        $this->addSql('ALTER TABLE actions ADD CONSTRAINT fk_actions_id_data_tables FOREIGN KEY (id_data_tables) REFERENCES data_tables (id) ON DELETE RESTRICT');
        $this->addSql('DROP INDEX idx_scheduled_jobs_action_ref ON scheduled_jobs');
        $this->addSql('DROP INDEX idx_scheduled_jobs_id_action_trigger_logs ON scheduled_jobs');
        $this->addSql('DROP INDEX idx_scheduled_jobs_id_subject_users ON scheduled_jobs');
        $this->addSql(<<<'SQL'
            ALTER TABLE
              scheduled_jobs
            DROP
              action_ref,
            DROP
              position,
            DROP
              arm,
            DROP
              reason,
            DROP
              attempt,
            DROP
              redacted_at,
            DROP
              id_action_trigger_logs,
            DROP
              id_subject_users
        SQL);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Seed;

use App\Service\Core\LookupService;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * The seed of a fresh install is TPF Workbench only (`db/seed/*.sql`, loaded by
 * `migrations/SeedFilesTrait.php`): it never reads a SelfHelp 1 dump, and the rows
 * nothing in TPF Workbench uses are not written (brief `2026-12-04-sh1-leftovers`, 3.2).
 * This runs on a database that went through every migration, so it guards the end state
 * of a fresh install and the NOT NULL columns the seed has to fill.
 */
#[Group('integration')]
final class TpfwbSeedTest extends QaKernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->em->getConnection();
    }

    public function testNoTpfwb1DumpOrDumpReaderIsPartOfTheRepository(): void
    {
        $root = dirname(__DIR__, 3);

        self::assertDirectoryDoesNotExist($root . '/db/legacy', 'The SelfHelp 1 dump is gone.');
        self::assertSame([], glob($root . '/migrations/Legacy*') ?: [], 'No migration helper reads a SelfHelp 1 dump.');
        self::assertFileExists($root . '/migrations/SeedFilesTrait.php', 'The seed migrations load db/seed/*.sql.');
        self::assertFileExists($root . '/db/seed/lookups.sql');
    }

    public function testDeadLookupRowsAreNotSeeded(): void
    {
        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM lookups WHERE type_code IN (:types)',
            ['types' => ['actionScheduleJobs', 'hookTypes', 'groupTypes', 'navigationSearchVisibilityOverrides']],
            ['types' => ArrayParameterType::STRING],
        ), 'The dead lookup types are not seeded.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM lookups WHERE type_code = :type AND lookup_code IN (:codes)',
            ['type' => LookupService::USER_STATUS, 'codes' => ['interested', 'auto_created']],
            ['codes' => ArrayParameterType::STRING],
        ), 'The user states `interested` and `auto_created` are not seeded.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM lookups WHERE type_code = :type AND lookup_code = :code',
            ['type' => 'assetTypes', 'code' => 'static'],
        ), 'The asset type `static` is not seeded.');
    }

    public function testDeadPageTypesPagesAndSectionsAreNotSeeded(): void
    {
        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM page_types WHERE name IN (:names)',
            ['names' => ['intern', 'maintenance', 'emails', 'tpfwb_global_css', 'tpfwb_security_questions']],
            ['names' => ArrayParameterType::STRING],
        ), 'The five unused page types are not seeded.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM pages WHERE keyword IN (:keywords)',
            ['keywords' => ['profile-link', 'logout']],
            ['keywords' => ArrayParameterType::STRING],
        ), 'The SelfHelp 1 pages `profile-link` and `logout` are not seeded.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM sections WHERE name IN (:names)',
            ['names' => ['login-login', 'goBack-button', 'goHome-button', 'toLogin-button', 'register-register', 'impressum-version']],
            ['names' => ArrayParameterType::STRING],
        ), 'The six sections that belong to no page are not seeded.');
    }

    public function testDeadFieldsAndPermissionsAreNotSeeded(): void
    {
        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM fields WHERE name IN (:names)',
            ['names' => [
                'value_name',
                'export_pdf', 'color_background', 'color_border', 'color_text', 'count_max', 'id_prefix',
                'is_inline', 'is_striped', 'has_label', 'delete_title', 'delete_content',
                'alert_del_fail', 'alert_del_success', 'label_security_question_1', 'label_security_question_2',
                'anonymous_users_registration', 'markdown_editor', 'live_search', 'image_selector',
                'has_crossfade', 'is_paragraph', 'maintenance', 'maintenance_date', 'maintenance_time',
            ]],
            ['names' => ArrayParameterType::STRING],
        ), 'The fields nothing in TPF Workbench reads are not seeded.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM permissions WHERE name IN (:names)',
            ['names' => ['admin.page.insert', 'admin.user.unblock', 'admin.page_version.create', 'admin.page_version.unpublish', 'admin.settings']],
            ['names' => ArrayParameterType::STRING],
        ), 'The dead permissions are not seeded.');
    }

    public function testTablesOfTheOldSeedAreGone(): void
    {
        foreach (['libraries', 'rel_fields_pages'] as $table) {
            self::assertSame(0, $this->scalarCount(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
                ['table' => $table],
            ), sprintf('The table `%s` does not exist on a fresh install.', $table));
        }
    }

    public function testEveryCoreStyleHasAnExplicitRenderTarget(): void
    {
        self::assertGreaterThan(0, $this->scalarCount('SELECT COUNT(*) FROM styles WHERE id_plugins IS NULL'), 'The core styles are seeded.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM styles s
             LEFT JOIN lookups t ON t.id = s.id_render_target AND t.type_code = :type
             WHERE t.id IS NULL',
            ['type' => LookupService::STYLE_RENDER_TARGETS],
        ), 'Every style names a platform: web, mobile or both.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column AND IS_NULLABLE = :nullable',
            ['table' => 'styles', 'column' => 'id_render_target', 'nullable' => 'YES'],
        ), 'styles.id_render_target is NOT NULL.');
    }

    public function testUserTypeHasNoDatabaseDefault(): void
    {
        self::assertSame(1, $this->scalarCount(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column
               AND IS_NULLABLE = :nullable AND COLUMN_DEFAULT IS NULL',
            ['table' => 'users', 'column' => 'id_user_types', 'nullable' => 'NO'],
        ), 'users.id_user_types is NOT NULL and has no default: every user-create path sets the type by code.');

        self::assertSame(1, $this->scalarCount(
            'SELECT COUNT(*) FROM lookups WHERE type_code = :type AND lookup_code = :code',
            ['type' => LookupService::USER_TYPES, 'code' => LookupService::USER_TYPES_USER],
        ), 'The `user` type that every path resolves by code is seeded.');
    }

    public function testEveryPageHasAnAccessType(): void
    {
        self::assertGreaterThan(0, $this->scalarCount('SELECT COUNT(*) FROM pages'), 'The system pages are seeded.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM pages p
             LEFT JOIN lookups t ON t.id = p.id_page_access_types AND t.type_code = :type
             WHERE t.id IS NULL',
            ['type' => LookupService::PAGE_ACCESS_TYPES],
        ), 'Every page names the platforms it is served to.');

        self::assertSame(0, $this->scalarCount(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column AND IS_NULLABLE = :nullable',
            ['table' => 'pages', 'column' => 'id_page_access_types', 'nullable' => 'YES'],
        ), 'pages.id_page_access_types is NOT NULL.');
    }

    public function testLinkAndRadioAllowNoChildren(): void
    {
        /** @var \App\Repository\StyleRepository $styles */
        $styles = self::getContainer()->get(\App\Repository\StyleRepository::class);
        $byName = [];
        foreach ($styles->findAllStylesGroupedByGroup() as $group) {
            $groupStyles = $group['styles'] ?? null;
            if (!is_array($groupStyles)) {
                continue;
            }
            foreach ($groupStyles as $style) {
                if (!is_array($style)) {
                    continue;
                }
                $name = is_string($style['name'] ?? null) ? $style['name'] : '';
                if ($name !== '') {
                    $byName[$name] = $style;
                }
            }
        }

        foreach (['link', 'radio'] as $name) {
            self::assertArrayHasKey($name, $byName, sprintf('Style `%s` is seeded.', $name));
            $relationships = $byName[$name]['relationships'] ?? null;
            self::assertIsArray($relationships);
            $allowed = $relationships['allowedChildren'] ?? null;
            self::assertIsArray($allowed);
            self::assertSame(
                [],
                $allowed,
                sprintf('Style `%s` allows no children (can_have_children=0 and no allowed-relationship rows).', $name),
            );
            // With can_have_children=0 and an empty allowed list, the empty array means "none",
            // not "any" (any is signalled by can_have_children=1).
            self::assertSame(
                0,
                $this->scalarCount(
                    'SELECT can_have_children FROM styles WHERE name = :name',
                    ['name' => $name],
                ),
                sprintf('Style `%s` is seeded with can_have_children = 0.', $name),
            );
        }
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, ArrayParameterType::*> $types
     */
    private function scalarCount(string $sql, array $params = [], array $types = []): int
    {
        return self::coerceInt($this->connection->fetchOne($sql, $params, $types));
    }
}

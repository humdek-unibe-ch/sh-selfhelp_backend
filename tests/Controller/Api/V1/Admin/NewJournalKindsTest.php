<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataCol;
use App\Entity\DataTable;
use App\Entity\ScheduledJobRunnerSetting;
use App\Entity\User;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataService;
use App\Service\Revision\Kind\RegistrationCodeRevisionAdapter;
use App\Service\Revision\RevisionChangeRow;
use App\Service\Revision\RevisionJournal;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Plugin\QaPlatformPluginFixture;
use App\Tests\Support\Plugin\ReloadsApiRoutes;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * P4-A9: each of the ten new journal kinds records a CMS write and lists it on its history route.
 */
final class NewJournalKindsTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use ReloadsApiRoutes;

    private const API = '/cms-api/v1';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reloadApiRoutes();
        $em = $this->service(EntityManagerInterface::class);
        $this->em = $em;
    }

    protected function tearDown(): void
    {
        QaPlatformPluginFixture::forgetCaches(
            $this->service(CacheService::class),
            $this->service(PluginCacheInvalidator::class),
        );
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function kinds(): iterable
    {
        yield 'language' => ['language', 'language'];
        yield 'cms_app' => ['cms_app', 'name'];
        yield 'user' => ['user', 'name'];
        yield 'data_table' => ['data_table', 'display_name'];
        yield 'data_column' => ['data_column', 'display_name'];
        yield 'settings_page' => ['settings_page', 'request_log_retention_days'];
        yield 'asset_folder' => ['asset_folder', 'name'];
        yield 'plugin_settings' => ['plugin_settings', QaPlatformPluginFixture::SETTING_LABEL];
        yield 'scheduler_settings' => ['scheduler_settings', 'lock_ttl_seconds'];
        yield 'registration_code' => ['registration_code', 'code'];
    }

    #[DataProvider('kinds')]
    public function testKindRecordsAChange(string $kind, string $part): void
    {
        $admin = $this->loginAsQaAdmin();
        [$historyPath, $itemId] = $this->applyOneChange($kind, $admin);

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . $historyPath, null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');

        $total = $this->coerceInt($data['total'] ?? 0);
        self::assertContains($total, [1, 2], $kind . ': total is 1, or 2 when the create is recorded too.');
        $items = $this->asList($data['items'] ?? null);
        self::assertNotSame([], $items);
        $last = $this->asArray($items[0]);
        self::assertIsInt($last['changed_fields'] ?? null);
        self::assertGreaterThanOrEqual(1, $last['changed_fields']);

        $version = $this->coerceInt($data['current_version'] ?? ($last['version'] ?? 0));
        $paths = $this->changedPaths($kind, $itemId, $version);
        self::assertContains($part, $paths, $kind . ': last version changed the part ' . $part . '. Paths: ' . implode(', ', $paths));

        $missing = str_contains($historyPath, 'registration-codes/')
            ? preg_replace('#/[^/]+/history$#', '/NOCODE00/history', $historyPath)
            : (str_contains($historyPath, '/settings/history')
                ? '/admin/plugins/no-such-plugin/settings/history'
                : preg_replace('#/\d+/#', '/999999999/', $historyPath));
        if (is_string($missing) && $missing !== $historyPath) {
            $this->assertEnvelope404($this->jsonRequest('GET', self::API . $missing, null, $admin));
        }
    }

    public function testPluginSecretIsHinted(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->installPlatformPlugin();

        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . '/admin/plugins/' . QaPlatformPluginFixture::PLUGIN_ID . '/settings',
            ['values' => [QaPlatformPluginFixture::SETTING_KEY => 'sk-live-1234567890']],
            $admin,
        ));

        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            self::API . '/admin/plugins/' . QaPlatformPluginFixture::PLUGIN_ID . '/settings/history',
            null,
            $admin,
        ));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        $items = $this->asList($data['items'] ?? null);
        self::assertNotSame([], $items);
        $last = $this->asArray($items[0]);
        $pluginId = $this->pluginRowId();
        $paths = $this->changedRows('plugin_settings', $pluginId, $this->coerceInt($last['version'] ?? 0));
        $secret = null;
        foreach ($paths as $row) {
            if ($row->path === QaPlatformPluginFixture::SETTING_KEY) {
                $secret = $row;
                break;
            }
        }
        self::assertInstanceOf(RevisionChangeRow::class, $secret);
        self::assertIsString($secret->after);
        self::assertMatchesRegularExpression('/^changed \(…\w{4}\)$/', $secret->after);
        self::assertStringNotContainsString('sk-live-1234567890', (string) $secret->after);
        self::assertStringNotContainsString('sk-live-1234567890', (string) json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function applyOneChange(string $kind, string $admin): array
    {
        return match ($kind) {
            'language' => $this->changeLanguage($admin),
            'cms_app' => $this->changeCmsApp($admin),
            'user' => $this->changeUser($admin),
            'data_table' => $this->changeDataTable($admin),
            'data_column' => $this->changeDataColumn($admin),
            'settings_page' => $this->changeSettingsPage($admin),
            'asset_folder' => $this->changeFolder($admin),
            'plugin_settings' => $this->changePluginSettings($admin),
            'scheduler_settings' => $this->changeScheduler($admin),
            'registration_code' => $this->changeRegistrationCode($admin),
            default => throw new \InvalidArgumentException($kind),
        };
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeLanguage(string $admin): array
    {
        $created = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::API . '/admin/languages',
            ['locale' => 'qa-J1', 'language' => 'QA Journal'],
            $admin,
        ));
        $id = $this->coerceInt($created['id'] ?? null);
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . '/admin/languages/' . $id,
            ['locale' => 'qa-J1', 'language' => 'QA Journal Updated'],
            $admin,
        ));

        return ['/admin/languages/' . $id . '/history', $id];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeCmsApp(string $admin): array
    {
        $created = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::API . '/admin/cms-apps',
            ['name' => 'QA Journal App', 'slug' => 'qa-journal-app'],
            $admin,
        ), Response::HTTP_CREATED);
        $id = $this->coerceInt($created['id'] ?? null);
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PATCH',
            self::API . '/admin/cms-apps/' . $id,
            ['name' => 'QA Journal App Updated'],
            $admin,
        ));

        return ['/admin/cms-apps/' . $id . '/history', $id];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeUser(string $admin): array
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $id = (int) $user->getId();
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . '/admin/users/' . $id,
            ['name' => 'QA Journal User'],
            $admin,
        ));

        return ['/admin/users/' . $id . '/history', $id];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeDataTable(string $admin): array
    {
        [$table] = $this->tables()->createTableWithRow('qa_journal_table', $this->qaUserId(), 'qa-v');
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PATCH',
            self::API . '/admin/data/tables/' . $table->getName() . '/display-name',
            ['displayName' => 'QA Journal Table'],
            $admin,
        ));

        return ['/admin/data/tables/' . (int) $table->getId() . '/history', (int) $table->getId()];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeDataColumn(string $admin): array
    {
        [$table] = $this->tables()->createTableWithRow('qa_journal_column', $this->qaUserId(), 'qa-v');
        $this->em->clear();
        $live = $this->em->getRepository(DataTable::class)->find((int) $table->getId());
        self::assertInstanceOf(DataTable::class, $live);
        $column = $this->em->getRepository(DataCol::class)->findOneBy(['dataTable' => $live, 'fieldKey' => 'qa_field']);
        self::assertInstanceOf(DataCol::class, $column);
        $columnId = (int) $column->getId();
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PATCH',
            self::API . '/admin/data/tables/' . $live->getName() . '/columns/display-name',
            ['fieldKey' => 'qa_field', 'displayName' => 'QA Journal Column'],
            $admin,
        ));

        return ['/admin/data/tables/' . (int) $live->getId() . '/columns/' . $columnId . '/history', $columnId];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeSettingsPage(string $admin): array
    {
        $pageId = $this->coerceInt($this->em->getConnection()->fetchOne(
            "SELECT id FROM pages WHERE keyword = 'tpfwb-cms-preferences'",
        ));
        $fieldId = $this->coerceInt($this->em->getConnection()->fetchOne(
            "SELECT id FROM fields WHERE name = 'request_log_retention_days'",
        ));
        $current = $this->coerceInt($this->em->getConnection()->fetchOne(
            'SELECT content FROM page_properties WHERE id_pages = :p AND id_fields = :f',
            ['p' => $pageId, 'f' => $fieldId],
        ));
        $next = $current === 45 ? '30' : '45';
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . '/admin/pages/' . $pageId,
            ['pageData' => new \stdClass(), 'fields' => [['fieldId' => $fieldId, 'content' => $next]]],
            $admin,
        ));

        return ['/admin/pages/' . $pageId . '/settings-history', $pageId];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeFolder(string $admin): array
    {
        $created = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::API . '/admin/asset-folders',
            ['name' => 'qa_journal_folder'],
            $admin,
        ));
        $id = $this->folderIdNamed($created, 'qa_journal_folder');
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . '/admin/asset-folders/' . $id,
            ['name' => 'qa_journal_folder_renamed'],
            $admin,
        ));

        return ['/admin/asset-folders/' . $id . '/history', $id];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changePluginSettings(string $admin): array
    {
        $this->installPlatformPlugin();
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . '/admin/plugins/' . QaPlatformPluginFixture::PLUGIN_ID . '/settings',
            ['values' => [QaPlatformPluginFixture::SETTING_LABEL => 'qa-journal-label']],
            $admin,
        ));
        $id = $this->pluginRowId();

        return ['/admin/plugins/' . QaPlatformPluginFixture::PLUGIN_ID . '/settings/history', $id];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeScheduler(string $admin): array
    {
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            self::API . '/admin/scheduled-jobs/runner/status',
            null,
            $admin,
        ));
        $this->em->clear();
        $settings = $this->em->getRepository(ScheduledJobRunnerSetting::class)->findOneBy([]);
        self::assertInstanceOf(ScheduledJobRunnerSetting::class, $settings);
        $id = (int) $settings->getId();
        $next = $settings->getLockTtlSeconds() === 90 ? 91 : 90;
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . '/admin/scheduled-jobs/runner/settings',
            ['lock_ttl_seconds' => $next],
            $admin,
        ));

        return ['/admin/scheduled-jobs/runner/settings/history', $id];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function changeRegistrationCode(string $admin): array
    {
        $group = (new GroupFactory($this->em))->createGroup('qa_journal_regcode');
        $generated = $this->assertEnvelopeSuccess(
            $this->jsonRequest(
                'POST',
                self::API . '/admin/registration-codes/generate',
                ['count' => 1, 'group_ids' => [(int) $group->getId()]],
                $admin,
            ),
            Response::HTTP_CREATED,
        );
        $codes = $this->asList($generated['codes'] ?? null);
        self::assertCount(1, $codes);
        $row = $this->asArray($codes[0]);
        $code = $this->asString($row['code'] ?? null);

        return ['/admin/registration-codes/' . $code . '/history', RegistrationCodeRevisionAdapter::itemId($code)];
    }

    /**
     * @return list<string>
     */
    private function changedPaths(string $kind, int $itemId, int $version): array
    {
        $paths = [];
        foreach ($this->changedRows($kind, $itemId, $version) as $row) {
            $paths[] = $row->path;
        }

        return $paths;
    }

    /**
     * @return list<RevisionChangeRow>
     */
    private function changedRows(string $kind, int $itemId, int $version): array
    {
        return $this->service(RevisionJournal::class)->changes($kind, $itemId, $version);
    }

    private function tables(): DataTableFactory
    {
        return new DataTableFactory($this->em, $this->service(DataService::class));
    }

    private function qaUserId(): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return (int) $user->getId();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function folderIdNamed(array $payload, string $name): int
    {
        $folders = $this->asList($payload);
        foreach ($folders as $row) {
            $folder = $this->asArray($row);
            if (($folder['name'] ?? null) === $name) {
                return $this->coerceInt($folder['id'] ?? null);
            }
        }

        self::fail('Created folder ' . $name . ' is missing from the list.');
    }

    private function installPlatformPlugin(): void
    {
        QaPlatformPluginFixture::install(
            $this->em,
            $this->service(PluginCatalogueSynchronizer::class),
            $this->service(PluginCacheInvalidator::class),
        );
        $this->reloadApiRoutes();
    }

    private function pluginRowId(): int
    {
        return $this->coerceInt($this->em->getConnection()->fetchOne(
            'SELECT id FROM plugins WHERE plugin_id = :id',
            ['id' => QaPlatformPluginFixture::PLUGIN_ID],
        ));
    }
}

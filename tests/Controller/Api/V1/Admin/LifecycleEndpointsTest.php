<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\AssetFixtures;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithAssetApi;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The routes that bring a marked item back, read the history of an item, erase a table and exclude a record
 * (rules 4.13 and 4.14): each one has an `api_routes` row with an existing permission, an answer that follows its
 * schema, and a permission matrix. Only qa.admin holds the permissions, so every other persona is refused (403) and
 * an anonymous caller is unauthorised (401) before anything is read or changed.
 */
#[Group('security')]
final class LifecycleEndpointsTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithAssetApi;
    use PermissionMatrixProvider;

    private const API = '/cms-api/v1';

    /** Every route of this task and the one permission that guards it (no permission was added for them). */
    private const ROUTE_PERMISSIONS = [
        'admin_pages_restore' => 'admin.page.delete',
        'admin_pages_access_history' => 'admin.page.read',
        'admin_assets_restore' => 'admin.asset.delete',
        'admin_assets_history' => 'admin.asset.read',
        'admin_asset_folders_restore' => 'admin.asset.delete',
        'admin_groups_restore' => 'admin.group.delete',
        'admin_groups_history' => 'admin.group.read',
        'admin_roles_restore' => 'admin.role.delete',
        'admin_roles_history' => 'admin.role.read',
        'admin_users_memberships_history' => 'admin.user.read',
        'admin_cms_apps_restore' => 'admin.cms_app.delete',
        'admin_data_table_restore' => 'admin.data.delete',
        'admin_data_table_erase' => 'admin.data.delete',
        'admin_data_table_column_restore' => 'admin.data.delete_columns',
        'admin_data_record_exclude' => 'admin.data.read',
        'admin_data_record_include' => 'admin.data.read',
    ];

    private EntityManagerInterface $em;
    private Connection $db;
    private PageSectionFactory $pages;
    private GroupFactory $groups;
    private UserFactory $users;
    private DataTableFactory $tables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $this->groups = new GroupFactory($this->em);
        $this->users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class));
        $this->tables = new DataTableFactory($this->em, $this->service(DataService::class));
    }

    protected function tearDown(): void
    {
        $this->removeUploadedAssetFiles();
        parent::tearDown();
    }

    // -- the matrix ---------------------------------------------------------------

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>|null}>
     */
    public static function routeProvider(): iterable
    {
        yield 'pages restore' => ['POST', '/cms-api/v1/admin/pages/1/restore', null];
        yield 'pages access history' => ['GET', '/cms-api/v1/admin/pages/1/access-history', null];
        yield 'assets restore' => ['POST', '/cms-api/v1/admin/assets/1/restore', null];
        yield 'assets history' => ['GET', '/cms-api/v1/admin/assets/1/history', null];
        yield 'asset folders restore' => ['POST', '/cms-api/v1/admin/asset-folders/1/restore', null];
        yield 'groups restore' => ['POST', '/cms-api/v1/admin/groups/1/restore', null];
        yield 'groups history' => ['GET', '/cms-api/v1/admin/groups/1/history', null];
        yield 'roles restore' => ['POST', '/cms-api/v1/admin/roles/1/restore', null];
        yield 'roles history' => ['GET', '/cms-api/v1/admin/roles/1/history', null];
        yield 'memberships history' => ['GET', '/cms-api/v1/admin/users/1/memberships/history', null];
        yield 'cms apps restore' => ['POST', '/cms-api/v1/admin/cms-apps/1/restore', null];
        yield 'data tables restore' => ['POST', '/cms-api/v1/admin/data/tables/1/restore', null];
        yield 'data tables erase' => ['POST', '/cms-api/v1/admin/data/tables/1/erase', ['confirm_name' => 'qa-perm-probe']];
        yield 'data columns restore' => ['POST', '/cms-api/v1/admin/data/tables/1/columns/1/restore', null];
        yield 'data records exclude' => ['POST', '/cms-api/v1/admin/data/tables/1/records/1/exclude', ['reason' => 'qa-perm-probe']];
        yield 'data records include' => ['POST', '/cms-api/v1/admin/data/tables/1/records/1/include', null];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('routeProvider')]
    public function testForbiddenForNonAdmins(string $method, string $uri, ?array $body): void
    {
        $this->assertForbiddenForNonAdmins($method, $uri, $body);
    }

    public function testEveryRouteIsRegisteredWithItsOneExistingPermission(): void
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT ar.route_name, p.name AS permission FROM api_routes ar'
            . ' JOIN rel_api_routes_permissions rarp ON rarp.id_api_routes = ar.id'
            . ' JOIN permissions p ON p.id = rarp.id_permissions'
            . ' WHERE ar.route_name IN (:names) AND ar.version = :version ORDER BY ar.route_name, p.name',
            ['names' => array_keys(self::ROUTE_PERMISSIONS), 'version' => 'v1'],
            ['names' => ArrayParameterType::STRING],
        );

        $found = [];
        foreach ($rows as $row) {
            $found[$this->coerceString($row['route_name'])][] = $this->coerceString($row['permission']);
        }
        $expected = array_map(static fn (string $permission): array => [$permission], self::ROUTE_PERMISSIONS);
        ksort($found);
        ksort($expected);
        self::assertSame($expected, $found, 'Each route has an api_routes row and exactly one permission, an existing one.');
    }

    // -- the history routes ---------------------------------------------------------

    public function testTheHistoryRoutesAnswerTheirSchemaAndRefuseWhatDoesNotExist(): void
    {
        $admin = $this->loginAsQaAdmin();

        // A group.
        $group = $this->groups->createGroup('qa_lc_history_group');
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/groups/' . $group->getId() . '/history', null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/admin/groups/999999999/history', null, $admin));

        // A role (its creation is its first version).
        $role = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles', ['name' => 'qa_lc_history_role'], $admin), 201);
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/roles/' . $this->coerceInt($role['id'] ?? null) . '/history', null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/admin/roles/999999999/history', null, $admin));

        // An asset (its upload is its first version).
        $asset = $this->uploadAsset($admin, AssetFixtures::upload('qa-lc-history.png', null, 'history'));
        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/assets/' . $this->coerceInt($asset['id'] ?? null) . '/history', null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        self::assertGreaterThanOrEqual(1, $history['total']);
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/admin/assets/999999999/history', null, $admin));

        // Who may see a page.
        [$page] = $this->pages->createFormPage('qa_lc_history_page', openAccess: true);
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/pages/' . $page->getId() . '/access-history', null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/admin/pages/999999999/access-history', null, $admin));

        // The memberships of a user.
        $user = $this->users->createUser('qa.lc.history@example.test', 'QA lifecycle history');
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/users/' . $user->getId() . '/memberships/history', null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/admin/users/999999999/memberships/history', null, $admin));
    }

    public function testAHistoryPageCanBeCutAndAPageSizeAboveTheLimitIsRefused(): void
    {
        $admin = $this->loginAsQaAdmin();
        $role = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles', ['name' => 'qa_lc_paged_role', 'description' => 'v1'], $admin), 201);
        $roleId = $this->coerceInt($role['id'] ?? null);
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . "/admin/roles/{$roleId}", ['description' => 'v2'], $admin));

        $page = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/admin/roles/{$roleId}/history?page=1&page_size=1", null, $admin));

        $items = $this->asList($page['items'] ?? null);
        self::assertSame(2, $page['total']);
        self::assertSame(1, $page['page_size']);
        self::assertCount(1, $items);
        self::assertSame(2, $this->asArray($items[0])['version'] ?? null, 'Newest first.');
    }

    // -- the restore routes -----------------------------------------------------------

    public function testTheRestoreRoutesAnswerTheirSchemaAndRefuseWhatIsNotMarked(): void
    {
        $admin = $this->loginAsQaAdmin();
        $ownerId = $this->coerceInt($this->db->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => QaBaselineFixture::QA_USER_EMAIL]));

        // A page (made through the API, so it carries the surface every real page has).
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/pages', [
            'keyword' => 'qa_lc_restore_page',
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/qa_lc_restore_page',
            'parent' => null,
        ], $admin), 201);
        $pageId = $this->coerceInt($created['id'] ?? null);
        // A live page is not restorable.
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/admin/pages/{$pageId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/pages/{$pageId}", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/pages/{$pageId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/pages/page');

        // An asset.
        $asset = $this->uploadAsset($admin, AssetFixtures::upload('qa-lc-restore.png', null, 'restore'));
        $assetId = $this->coerceInt($asset['id'] ?? null);
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/admin/assets/{$assetId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/assets/{$assetId}", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/assets/{$assetId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/assets/asset_envelope');

        // An asset folder.
        $folderId = $this->createFolder($admin, 'qa_lc_restore_folder');
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/admin/asset-folders/{$folderId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/asset-folders/{$folderId}", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/asset-folders/{$folderId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/assets/asset_folders_envelope');

        // A group.
        $groupId = $this->coerceInt($this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/groups', ['name' => 'qa_lc_restore_group'], $admin), 201)['id'] ?? null);
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/admin/groups/{$groupId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/groups/{$groupId}", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/groups/{$groupId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/restored');

        // A role.
        $roleId = $this->coerceInt($this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles', ['name' => 'qa_lc_restore_role'], $admin), 201)['id'] ?? null);
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/admin/roles/{$roleId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/roles/{$roleId}", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/roles/{$roleId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/restored');

        // A CMS app.
        $appId = $this->coerceInt($this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/cms-apps', ['name' => 'QA lifecycle app', 'slug' => 'qa-lc-restore-app'], $admin), 201)['id'] ?? null);
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/admin/cms-apps/{$appId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/cms-apps/{$appId}", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/cms-apps/{$appId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/cms_apps/detail');

        // A data table and one of its columns.
        [$table] = $this->tables->createTableWithRow('qa_lc_restore_table', $ownerId, 'value');
        $tableId = (int) $table->getId();
        $columnId = $this->coerceInt($this->db->fetchOne("SELECT id FROM data_cols WHERE id_data_tables = :t AND field_key = 'qa_field'", ['t' => $tableId]));
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/admin/data/tables/{$tableId}/columns/{$columnId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/data/tables/qa_lc_restore_table/columns', ['columns' => ['qa_field']], $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/data/tables/{$tableId}/columns/{$columnId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/restored');
        // A live table is not restorable.
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/admin/data/tables/{$tableId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/data/tables/qa_lc_restore_table', null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/data/tables/{$tableId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/restored');
    }

    public function testARestoreThatMeetsALiveNamesakeIsRefusedWithNameTaken(): void
    {
        $admin = $this->loginAsQaAdmin();

        $folderId = $this->createFolder($admin, 'qa_lc_taken_folder');
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/asset-folders/{$folderId}", null, $admin));
        $this->createFolder($admin, 'qa_lc_taken_folder');

        $refused = $this->jsonRequest('POST', self::API . "/admin/asset-folders/{$folderId}/restore", null, $admin);
        $this->assertEnvelopeError($refused, 409);
        self::assertSame('name_taken', $refused['error'] ?? null);
        self::assertSame('name_taken', $this->asArray($refused['data'] ?? null)['code'] ?? null);
    }

    public function testTheDeletedFilterOfAListShowsOnlyOrAlsoTheMarkedItems(): void
    {
        $admin = $this->loginAsQaAdmin();
        $folderId = $this->createFolder($admin, 'qa_lc_filter_folder');
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/asset-folders/{$folderId}", null, $admin));

        $listed = fn (string $query): array => array_map(
            fn (mixed $row): int => $this->coerceInt(is_array($row) ? ($row['id'] ?? null) : null),
            $this->asList($this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/asset-folders' . $query, null, $admin))),
        );

        self::assertNotContains($folderId, $listed(''), 'A marked folder is left out of the list.');
        self::assertContains($folderId, $listed('?deleted=only'), 'The deleted list shows it.');
        self::assertContains($folderId, $listed('?deleted=include'), 'The list that includes deleted items shows it.');
    }
}

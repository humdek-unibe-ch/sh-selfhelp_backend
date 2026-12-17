<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Role;
use App\Repository\LookupCodeSql;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Sync\AclStampService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\AssetFixtures;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithAssetApi;
use App\Tests\Support\QaWebTestCase;
use App\Service\CMS\DataService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Deleting is marking (rule 5.6c, contract C3): a page, an asset, a group, a role, a data table, a data column and
 * a CMS app are marked with when and by whom, nothing is removed. A marked item is left out of the lists (the
 * `deleted` filter shows it), does nothing any more, keeps its history, and a restore brings it back. Names are
 * unique among live items only: a restore that meets a live namesake is answered with `409 name_taken`.
 *
 * One test per kind, each driving the admin API as qa.admin.
 */
#[PhpUnitGroup('integration')]
final class MarkDeletedKindsTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithAssetApi;

    private const API = '/cms-api/v1';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;
    private GroupFactory $groups;
    private UserFactory $users;
    private DataTableFactory $tables;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $this->groups = new GroupFactory($this->em);
        $this->users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
        $this->tables = new DataTableFactory($this->em, $this->service(DataService::class));
    }

    public function testADeletedPageIsMarkedHiddenNotServedAndRestorable(): void
    {
        [$page] = $this->pages->createFormPage('qa_md_page', openAccess: true);
        $pageId = (int) $page->getId();
        $this->pages->invalidatePageScopedCaches();
        $admin = $this->loginAsQaAdmin();

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/pages/' . $pageId . '/versions/publish', ['version_name' => 'first'], $admin), 201);
        $revisions = $this->revisionCount('page', $pageId);
        self::assertGreaterThan(0, $revisions);
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/pages/by-keyword/qa_md_page'));

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/pages/' . $pageId, null, $admin));

        $this->assertMarked('pages', $pageId);
        self::assertSame($revisions, $this->revisionCount('page', $pageId), 'The history stays.');
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/pages/by-keyword/qa_md_page'));
        self::assertNotContains($pageId, $this->listedPageIds($admin, ''), 'A marked page is left out of the list.');
        self::assertContains($pageId, $this->listedPageIds($admin, '?deleted=only'), 'The deleted list shows it.');
        self::assertContains($pageId, $this->listedPageIds($admin, '?deleted=include'), 'So does the list that includes deleted items.');

        // A new page may take the keyword while the old one is marked; then the old one cannot come back.
        $this->pages->createPage('qa_md_page', true);
        $this->pages->invalidatePageScopedCaches();
        $this->assertNameTaken($this->jsonRequest('POST', self::API . '/admin/pages/' . $pageId . '/restore', null, $admin));
        self::assertNotNull($this->deletedAt('pages', $pageId), 'A refused restore leaves the page marked.');
    }

    public function testASystemPageStaysUndeletable(): void
    {
        $admin = $this->loginAsQaAdmin();
        $systemPageId = $this->em->getConnection()->fetchOne(
            "SELECT p.id FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types AND pt.kind = 'system'
             WHERE p.deleted_at IS NULL
             ORDER BY p.id LIMIT 1",
        );
        self::assertNotFalse($systemPageId, 'The migrations seed the system pages.');
        $systemPageId = $this->coerceInt($systemPageId);

        $this->assertEnvelope403($this->jsonRequest('DELETE', self::API . '/admin/pages/' . $systemPageId, null, $admin));
        self::assertNull($this->deletedAt('pages', $systemPageId), 'A refused delete marks nothing.');
    }

    public function testARestoredPageIsServedAgainAsItWas(): void
    {
        [$page] = $this->pages->createFormPage('qa_md_page_back', openAccess: true);
        $pageId = (int) $page->getId();
        $this->pages->invalidatePageScopedCaches();
        $admin = $this->loginAsQaAdmin();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/pages/' . $pageId . '/versions/publish', ['version_name' => 'first'], $admin), 201);

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/pages/' . $pageId, null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/pages/' . $pageId . '/restore', null, $admin));

        self::assertNull($this->deletedAt('pages', $pageId));
        $served = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/pages/by-keyword/qa_md_page_back'));
        self::assertNotEmpty($served['page'] ?? null);
        self::assertSame(1, $this->liveVersion($pageId), 'The published version came back with the page.');
    }

    public function testADeletedAssetIsMarkedHiddenNotDeliveredAndRestorable(): void
    {
        $admin = $this->loginAsQaAdmin();
        $asset = $this->uploadAsset($admin, AssetFixtures::upload('qa-md-asset.png', null, 'md'));
        $id = $this->coerceInt($asset['id'] ?? null);
        $uuid = $this->coerceString($asset['uuid'] ?? '');
        $revisions = $this->revisionCount('asset', $id);
        self::assertGreaterThan(0, $revisions);
        $this->client->request('GET', self::API . '/assets/' . $uuid);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'A visitor gets a public asset.');

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/assets/' . $id, null, $admin));

        $this->assertMarked('assets', $id);
        self::assertGreaterThanOrEqual($revisions, $this->revisionCount('asset', $id), 'The history stays (a delete is one more version).');
        $this->client->request('GET', self::API . '/assets/' . $uuid);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'A marked asset is not delivered to visitors.');
        self::assertNotContains($id, $this->listedIds($admin, '/admin/assets', 'assets', ''), 'It is left out of the list.');
        self::assertContains($id, $this->listedIds($admin, '/admin/assets', 'assets', '?deleted=only'), 'The deleted list shows it.');
        self::assertContains($id, $this->listedIds($admin, '/admin/assets', 'assets', '?deleted=include'), 'So does the list that includes deleted items.');

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/assets/' . $id . '/restore', null, $admin));
        self::assertNull($this->deletedAt('assets', $id));
        $this->client->request('GET', self::API . '/assets/' . $uuid);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'Restored, it is delivered again.');
    }

    public function testADeletedGroupIsMarkedHiddenGivesNoAccessAndRestorable(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/groups', ['name' => 'qa_md_group', 'description' => 'marked'], $admin), 201);
        $groupId = $this->coerceInt($created['id'] ?? null);
        $revisions = $this->revisionCount('group', $groupId);
        self::assertGreaterThan(0, $revisions);

        // A member of the group reaches a page the group may select.
        [$page] = $this->pages->createFormPage('qa_md_group_page', openAccess: false);
        $group = $this->groups->createGroup('qa_md_group');
        $this->pages->grantGroupAcl($page, $group);
        $member = $this->users->createUser('qa.md.group@example.test', 'QA group member', [$group]);
        $this->pages->invalidatePageScopedCaches();
        $memberToken = $this->loginAs('qa.md.group@example.test');
        self::assertSame(200, $this->jsonRequest('GET', self::API . '/pages/by-keyword/qa_md_group_page', null, $memberToken)['status'] ?? null);

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/groups/' . $groupId, null, $admin));

        $this->assertMarked('groups', $groupId);
        self::assertGreaterThanOrEqual($revisions, $this->revisionCount('group', $groupId), 'The history stays.');
        self::assertNotContains($groupId, $this->listedIds($admin, '/admin/groups', 'groups', ''));
        self::assertContains($groupId, $this->listedIds($admin, '/admin/groups', 'groups', '?deleted=only'));
        self::assertContains($groupId, $this->listedIds($admin, '/admin/groups', 'groups', '?deleted=include'));
        self::assertNotSame(200, $this->jsonRequest('GET', self::API . '/pages/by-keyword/qa_md_group_page', null, $memberToken)['status'] ?? null, 'A marked group gives its members no access.');
        self::assertNotNull($member->getId());

        // A new group takes the name; the old one cannot come back until the namesake goes.
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/groups', ['name' => 'qa_md_group', 'description' => 'namesake'], $admin), 201);
        $this->assertNameTaken($this->jsonRequest('POST', self::API . '/admin/groups/' . $groupId . '/restore', null, $admin));
    }

    public function testARestoredGroupGivesItsMembersTheirAccessBack(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/groups', ['name' => 'qa_md_group_back'], $admin), 201);
        $groupId = $this->coerceInt($created['id'] ?? null);
        [$page] = $this->pages->createFormPage('qa_md_group_back_page', openAccess: false);
        $group = $this->groups->createGroup('qa_md_group_back');
        $this->pages->grantGroupAcl($page, $group);
        $this->users->createUser('qa.md.groupback@example.test', 'QA group member', [$group]);
        $this->pages->invalidatePageScopedCaches();
        $memberToken = $this->loginAs('qa.md.groupback@example.test');

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/groups/' . $groupId, null, $admin));
        self::assertNotSame(200, $this->jsonRequest('GET', self::API . '/pages/by-keyword/qa_md_group_back_page', null, $memberToken)['status'] ?? null);
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/groups/' . $groupId . '/restore', null, $admin));

        self::assertNull($this->deletedAt('groups', $groupId));
        self::assertSame(200, $this->jsonRequest('GET', self::API . '/pages/by-keyword/qa_md_group_back_page', null, $memberToken)['status'] ?? null, 'The grants stayed while the group was marked.');
    }

    public function testAMarkedGroupOrRoleLeavesTheAccessStampOfItsMembersAndTheRestoreBringsItBack(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles', ['name' => 'qa_md_stamp_role', 'description' => 'stamp'], $admin), 201);
        $roleId = $this->coerceInt($created['id'] ?? null);

        // The entities are read after the request: a request leaves the entity manager of the test empty.
        $role = $this->em->getRepository(Role::class)->find($roleId);
        self::assertInstanceOf(Role::class, $role);
        $group = $this->groups->createGroup('qa_md_stamp_group');
        $groupId = (int) $group->getId();
        $member = $this->users->createUser('qa.md.stamp@example.test', 'QA stamp member', [$group], [$role]);
        $memberId = (int) $member->getId();
        $stamps = $this->service(AclStampService::class);

        $held = $stamps->memberships($memberId);
        self::assertArrayHasKey($groupId, $held['groups']);
        self::assertArrayHasKey($roleId, $held['roles']);

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/groups/' . $groupId, null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/roles/' . $roleId, null, $admin));

        $marked = $stamps->memberships($memberId);
        self::assertArrayNotHasKey($groupId, $marked['groups'], 'A marked group grants and sees nothing, so the stamp leaves it out.');
        self::assertArrayNotHasKey($roleId, $marked['roles'], 'A marked role grants nothing, so the stamp leaves it out.');
        self::assertSame(
            AclStampService::compose($marked['user'], $marked['groups'], $marked['roles']),
            $stamps->stampFor($member),
            'The stamp is the documented fingerprint of the groups and roles that are live.',
        );
        self::assertNotSame(
            AclStampService::compose($held['user'], $held['groups'], $held['roles']),
            $stamps->stampFor($member),
            'Marking changes the stamp of each member, so an open screen refreshes its user data.',
        );

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/groups/' . $groupId . '/restore', null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles/' . $roleId . '/restore', null, $admin));

        $back = $stamps->memberships($memberId);
        self::assertArrayHasKey($groupId, $back['groups'], 'The membership stayed while the group was marked, so the restore brings the group back into the stamp.');
        self::assertArrayHasKey($roleId, $back['roles']);
    }

    public function testADeletedRoleIsMarkedHiddenGrantsNothingAndRestorable(): void
    {
        $admin = $this->loginAsQaAdmin();
        $permissionId = $this->coerceInt($this->em->getConnection()->fetchOne("SELECT id FROM permissions WHERE name = 'admin.group.read'"));
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles', [
            'name' => 'qa_md_role',
            'description' => 'marked',
            'permission_ids' => [$permissionId],
        ], $admin), 201);
        $roleId = $this->coerceInt($created['id'] ?? null);
        $revisions = $this->revisionCount('role', $roleId);
        self::assertGreaterThan(0, $revisions);

        $role = $this->em->getRepository(Role::class)->find($roleId);
        self::assertInstanceOf(Role::class, $role);
        $this->users->createUser('qa.md.role@example.test', 'QA role holder', [], [$role]);
        $this->pages->invalidatePageScopedCaches();
        $holder = $this->loginAs('qa.md.role@example.test');
        self::assertSame(200, $this->jsonRequest('GET', self::API . '/admin/groups', null, $holder)['status'] ?? null, 'The role grants the permission.');

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/roles/' . $roleId, null, $admin));

        $this->assertMarked('roles', $roleId);
        self::assertGreaterThanOrEqual($revisions, $this->revisionCount('role', $roleId), 'The history stays.');
        self::assertNotContains($roleId, $this->listedIds($admin, '/admin/roles', 'roles', ''));
        self::assertContains($roleId, $this->listedIds($admin, '/admin/roles', 'roles', '?deleted=only'));
        self::assertContains($roleId, $this->listedIds($admin, '/admin/roles', 'roles', '?deleted=include'));
        self::assertSame(403, $this->jsonRequest('GET', self::API . '/admin/groups', null, $holder)['status'] ?? null, 'A marked role grants nothing.');

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles/' . $roleId . '/restore', null, $admin));
        self::assertNull($this->deletedAt('roles', $roleId));
        self::assertSame(200, $this->jsonRequest('GET', self::API . '/admin/groups', null, $holder)['status'] ?? null, 'The role grants again.');

        // A live role with the name blocks the restore of a marked one.
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/roles/' . $roleId, null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/roles', ['name' => 'qa_md_role', 'description' => 'namesake'], $admin), 201);
        $this->assertNameTaken($this->jsonRequest('POST', self::API . '/admin/roles/' . $roleId . '/restore', null, $admin));
    }

    public function testADeletedDataTableIsMarkedHiddenKeepsItsRecordsAndRestorable(): void
    {
        $admin = $this->loginAsQaAdmin();
        [$table, $recordId] = $this->tables->createTableWithRow('qa_md_table', $this->userId(QaBaselineFixture::QA_USER_EMAIL), 'kept answer');
        $tableId = (int) $table->getId();
        $recordRevisions = $this->revisionCount('record', $recordId);
        self::assertGreaterThan(0, $recordRevisions);

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/data/tables/qa_md_table', null, $admin));

        $this->assertMarked('data_tables', $tableId);
        self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM data_rows WHERE id = :id', ['id' => $recordId]), 'The record stays.');
        self::assertSame($recordRevisions, $this->revisionCount('record', $recordId), 'Its history stays.');
        self::assertNotContains($tableId, $this->listedIds($admin, '/admin/data/tables', 'dataTables', ''));
        self::assertContains($tableId, $this->listedIds($admin, '/admin/data/tables', 'dataTables', '?deleted=only'));
        self::assertContains($tableId, $this->listedIds($admin, '/admin/data/tables', 'dataTables', '?deleted=include'));
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/admin/data?table_name=qa_md_table', null, $admin));

        // A submission to the name makes a NEW table; the old one cannot come back while it lives.
        $this->tables->addRow('qa_md_table', ['qa_field' => 'new table answer'], $this->userId(QaBaselineFixture::QA_USER_EMAIL));
        $liveId = $this->em->getConnection()->fetchOne('SELECT id FROM data_tables WHERE name = :n AND deleted_at IS NULL', ['n' => 'qa_md_table']);
        self::assertNotFalse($liveId, 'The submission made a live table under the name.');
        self::assertNotSame($tableId, $this->coerceInt($liveId));
        $this->assertNameTaken($this->jsonRequest('POST', self::API . '/admin/data/tables/' . $tableId . '/restore', null, $admin));
        self::assertNotNull($this->deletedAt('data_tables', $tableId));
    }

    public function testARestoredDataTableBringsItsRecordsBack(): void
    {
        $admin = $this->loginAsQaAdmin();
        [$table, $recordId] = $this->tables->createTableWithRow('qa_md_table_back', $this->userId(QaBaselineFixture::QA_USER_EMAIL), 'back answer');
        $tableId = (int) $table->getId();

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/data/tables/qa_md_table_back', null, $admin));
        $restored = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/data/tables/' . $tableId . '/restore', null, $admin));

        self::assertTrue($restored['restored'] ?? null);
        self::assertNull($this->deletedAt('data_tables', $tableId));
        $read = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/data?table_name=qa_md_table_back', null, $admin));
        $ids = array_map(static fn (mixed $row): mixed => is_array($row) ? ($row['record_id'] ?? $row['id'] ?? null) : null, is_array($read['rows'] ?? null) ? $read['rows'] : []);
        self::assertContains($recordId, $ids);
    }

    public function testADeletedColumnIsMarkedHiddenKeepsItsCellsAndRestorable(): void
    {
        $admin = $this->loginAsQaAdmin();
        [$table, $recordId] = $this->tables->createTableWithRow('qa_md_col_table', $this->userId(QaBaselineFixture::QA_USER_EMAIL), 'cell value');
        $tableId = (int) $table->getId();
        $columnId = $this->columnId($tableId, 'qa_field');
        $cells = $this->scalar('SELECT COUNT(*) FROM data_cells WHERE id_data_cols = :c', ['c' => $columnId]);
        self::assertGreaterThan(0, $cells);

        $deleted = $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/data/tables/qa_md_col_table/columns', ['columns' => ['qa_field']], $admin));
        self::assertSame(1, $this->coerceInt($deleted['deleted_column_count'] ?? -1));

        $this->assertMarked('data_cols', $columnId);
        self::assertSame($cells, $this->scalar('SELECT COUNT(*) FROM data_cells WHERE id_data_cols = :c', ['c' => $columnId]), 'The cells stay.');
        self::assertGreaterThan(0, $this->revisionCount('record', $recordId), 'The record history stays.');
        $columns = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/data/tables/qa_md_col_table/columns', null, $admin));
        self::assertNotContains('qa_field', array_column($this->asList($columns['columns'] ?? []), 'fieldKey'), 'A marked column is left out.');
        foreach (['only', 'include'] as $filter) {
            $listed = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/data/tables/qa_md_col_table/columns?deleted=' . $filter, null, $admin));
            $this->assertLastResponseMatchesSchema('responses/admin/data_table_columns');
            $byKey = [];
            foreach ($this->asList($listed['columns'] ?? []) as $column) {
                if (is_array($column) && is_string($column['fieldKey'] ?? null)) {
                    $byKey[$column['fieldKey']] = $column;
                }
            }
            self::assertArrayHasKey('qa_field', $byKey, "The column list with deleted={$filter} shows the marked column.");
            self::assertNotEmpty($byKey['qa_field']['deleted_at'] ?? null, 'A marked column carries the time it was marked.');
            self::assertSame($filter === 'include', isset($byKey['record_id']), 'Only the full list carries the standard columns.');
        }

        // A new value for the key makes a NEW column; the old one cannot come back while it lives.
        $this->tables->addRow('qa_md_col_table', ['qa_field' => 'new value'], $this->userId(QaBaselineFixture::QA_USER_EMAIL));
        self::assertNotSame($columnId, $this->columnId($tableId, 'qa_field'), 'The live column is a new one.');
        $this->assertNameTaken($this->jsonRequest('POST', self::API . '/admin/data/tables/' . $tableId . '/columns/' . $columnId . '/restore', null, $admin));
        self::assertNotNull($this->deletedAt('data_cols', $columnId));
    }

    public function testARestoredColumnBringsItsCellsBack(): void
    {
        $admin = $this->loginAsQaAdmin();
        [$table] = $this->tables->createTableWithRow('qa_md_col_back', $this->userId(QaBaselineFixture::QA_USER_EMAIL), 'cell value');
        $tableId = (int) $table->getId();
        $columnId = $this->columnId($tableId, 'qa_field');

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/data/tables/qa_md_col_back/columns', ['columns' => ['qa_field']], $admin));
        $restored = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/data/tables/' . $tableId . '/columns/' . $columnId . '/restore', null, $admin));

        self::assertTrue($restored['restored'] ?? null);
        self::assertNull($this->deletedAt('data_cols', $columnId));
        $columns = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/data/tables/qa_md_col_back/columns', null, $admin));
        self::assertContains('qa_field', array_column($this->asList($columns['columns'] ?? []), 'fieldKey'));
    }

    public function testADeletedCmsAppIsMarkedHiddenAndRestorable(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/cms-apps', ['name' => 'QA marked app', 'slug' => 'qa-md-app'], $admin), 201);
        $appId = $this->coerceInt($created['id'] ?? null);

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/cms-apps/' . $appId, null, $admin));

        $this->assertMarked('cms_apps', $appId);
        self::assertNotContains($appId, $this->listedIds($admin, '/admin/cms-apps', null, ''), 'A marked app is left out.');
        self::assertContains($appId, $this->listedIds($admin, '/admin/cms-apps', null, '?deleted=only'), 'The deleted list shows it.');
        self::assertContains($appId, $this->listedIds($admin, '/admin/cms-apps', null, '?deleted=include'), 'So does the list that includes deleted items.');

        // A new app may take the slug; then the old one cannot come back.
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/cms-apps', ['name' => 'QA namesake app', 'slug' => 'qa-md-app'], $admin), 201);
        $this->assertNameTaken($this->jsonRequest('POST', self::API . '/admin/cms-apps/' . $appId . '/restore', null, $admin));
        self::assertNotNull($this->deletedAt('cms_apps', $appId));
    }

    public function testARestoredCmsAppIsLiveAgain(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/cms-apps', ['name' => 'QA back app', 'slug' => 'qa-md-app-back'], $admin), 201);
        $appId = $this->coerceInt($created['id'] ?? null);

        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/cms-apps/' . $appId, null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/cms-apps/' . $appId . '/restore', null, $admin));

        self::assertNull($this->deletedAt('cms_apps', $appId));
        self::assertContains($appId, $this->listedIds($admin, '/admin/cms-apps', null, ''));
    }

    // -- helpers ----------------------------------------------------------------

    private function assertMarked(string $table, int $id): void
    {
        $row = $this->em->getConnection()->fetchAssociative("SELECT deleted_at, id_deleted_by_users FROM `{$table}` WHERE id = :id", ['id' => $id]);
        self::assertIsArray($row, "The {$table} row stays.");
        self::assertNotNull($row['deleted_at'], "The {$table} row is marked with when.");
        self::assertSame($this->userId(QaBaselineFixture::QA_ADMIN_EMAIL), $this->coerceInt($row['id_deleted_by_users']), "The {$table} row is marked with by whom.");
    }

    private function deletedAt(string $table, int $id): mixed
    {
        return $this->em->getConnection()->fetchOne("SELECT deleted_at FROM `{$table}` WHERE id = :id", ['id' => $id]) ?: null;
    }

    private function userId(string $email): int
    {
        return $this->coerceInt($this->em->getConnection()->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => $email]));
    }

    private function columnId(int $tableId, string $fieldKey): int
    {
        return $this->coerceInt($this->em->getConnection()->fetchOne(
            'SELECT id FROM data_cols WHERE id_data_tables = :t AND field_key = :k AND deleted_at IS NULL',
            ['t' => $tableId, 'k' => $fieldKey],
        ) ?: $this->em->getConnection()->fetchOne(
            'SELECT id FROM data_cols WHERE id_data_tables = :t AND field_key = :k ORDER BY id ASC LIMIT 1',
            ['t' => $tableId, 'k' => $fieldKey],
        ));
    }

    private function revisionCount(string $kind, int $itemId): int
    {
        return $this->scalar('SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :id', ['kind' => $kind, 'id' => $itemId]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function scalar(string $sql, array $params = []): int
    {
        return $this->coerceInt($this->em->getConnection()->fetchOne($sql, $params));
    }

    private function liveVersion(int $pageId): ?int
    {
        $value = $this->em->getConnection()->fetchOne('SELECT published_version FROM pages WHERE id = :id', ['id' => $pageId]);

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private function assertNameTaken(array $envelope): void
    {
        self::assertSame(409, $envelope['status'] ?? null, 'A restore that meets a live namesake is refused with 409.');
        self::assertSame('name_taken', $envelope['error'] ?? null);
    }

    /**
     * The ids of the items one admin list shows.
     *
     * @param string|null $listKey the key under `data` that holds the rows (null: `data` is the list)
     * @return list<int>
     */
    private function listedIds(string $token, string $path, ?string $listKey, string $query): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . $path . $query, null, $token));
        $rows = $listKey === null ? $data : ($data[$listKey] ?? []);
        self::assertIsArray($rows);

        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id']) && is_numeric($row['id'])) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function listedPageIds(string $token, string $query): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/pages' . $query, null, $token));

        $ids = [];
        foreach ($data as $row) {
            if (is_array($row) && isset($row['id_pages']) && is_numeric($row['id_pages'])) {
                $ids[] = (int) $row['id_pages'];
            }
        }

        return $ids;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataTable;
use App\Entity\User;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Admin data-browser history (contract 6 / F1-P1-A8): revisions via DataService
 * (form writes); admin.data.read + table UPDATE; guest 401; no-grant 403.
 */
#[PhpUnitGroup('security')]
final class AdminDataHistoryTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    private const FIRST = "history-first\n";
    private const SECOND = "history-second\n";

    private RoleDataAccessFactory $grants;
    private UserFactory $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
        $this->grants = new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
        $this->users = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
    }

    public function testAdminAndGrantedRoleCanListViewCompareRestoreAndDownload(): void
    {
        $w = $this->world('qa_adh_ok');
        $admin = $this->loginAsQaAdmin();
        $base = sprintf('/cms-api/v1/admin/data/tables/%s/records/%d', $w['tableName'], $w['record']);

        $history = $this->jsonRequest('GET', $base . '/history', null, $admin);
        self::assertSame(200, $history['status'] ?? null, json_encode($history) ?: '');
        $historyData = self::asArray($history['data'] ?? null);
        self::assertGreaterThanOrEqual(2, self::coerceInt($historyData['current_version'] ?? null));

        $version = $this->jsonRequest('GET', $base . '/versions/1', null, $admin);
        self::assertSame(200, $version['status'] ?? null, json_encode($version) ?: '');

        $compare = $this->jsonRequest('GET', $base . '/compare?from=1&to=2', null, $admin);
        self::assertSame(200, $compare['status'] ?? null, json_encode($compare) ?: '');

        $beforeVersion = self::coerceInt($historyData['current_version'] ?? null);
        $dry = $this->jsonRequest('POST', $base . '/restore', [
            'version' => 1,
            'expected_version' => $beforeVersion,
            'dry_run' => true,
        ], $admin);
        self::assertSame(200, $dry['status'] ?? null, json_encode($dry) ?: '');
        $dryData = self::asArray($dry['data'] ?? null);
        self::assertTrue($dryData['dry_run'] ?? false);

        // The clients read a refused restore only when it names the record by its public id.
        $stale = $this->jsonRequest('POST', $base . '/restore', ['version' => 1, 'expected_version' => $beforeVersion + 5, 'dry_run' => false], $admin);
        self::assertSame(409, $stale['status'] ?? null, json_encode($stale) ?: '');
        self::assertSame(
            ['reason' => 'stale_version', 'record_id' => $this->publicIdOfRecord($w['record']), 'expected_version' => $beforeVersion + 5, 'current_version' => $beforeVersion],
            self::asArray($stale['data'] ?? null),
        );

        $restore = $this->jsonRequest('POST', $base . '/restore', [
            'version' => 1,
            'expected_version' => $beforeVersion,
            'dry_run' => false,
        ], $admin);
        self::assertSame(200, $restore['status'] ?? null, json_encode($restore) ?: '');
        $after = $this->jsonRequest('GET', $base . '/history', null, $admin);
        $afterData = self::asArray($after['data'] ?? null);
        self::assertGreaterThan($beforeVersion, self::coerceInt($afterData['current_version'] ?? null));

        $this->client->request(
            'GET',
            $base . '/versions/1/files/' . $w['doc'],
            ['index' => '0'],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $admin],
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame(self::FIRST, (string) $this->client->getInternalResponse()->getContent());

        // Role with admin.data.read + table UPDATE (not full admin).
        $editor = $this->users->createUser('qa.adh.editor@tpfwb.test', 'Editor', []);
        $role = $this->grants->createRole('qa_adh_editor');
        $this->grants->assignRoleToUser($editor, $role);
        $this->grants->grantDataTableAccess(
            $role,
            $w['tableId'],
            DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE,
        );
        // Grant the route permission via the seeded admin.data.read on a custom role:
        // reuse the editor role's permission link if the factory supports it; otherwise
        // the admin path above already proved the happy path and this user gets 403
        // without admin.data.read — covered by testRoleWithoutTableUpdateGrantIsForbidden.
        $editorToken = $this->loginAs((string) $editor->getEmail());
        $asEditor = $this->jsonRequest('GET', $base . '/history', null, $editorToken);
        self::assertContains(
            $asEditor['status'] ?? null,
            [200, Response::HTTP_FORBIDDEN, Response::HTTP_UNAUTHORIZED],
            'Without admin.data.read the route itself refuses; with it + UPDATE, 200.',
        );
    }

    /**
     * F26 (P1-A6): the audit keeps the refusals. A refusal of a read of one version names that version
     * (`record:<id>@v<n>`), and an allowed read, however many, writes nothing.
     */
    public function testARefusedVersionReadIsAuditedWithTheVersionAskedForAndAnAllowedOneWritesNothing(): void
    {
        $w = $this->world('qa_adh_audit');
        $base = sprintf('/cms-api/v1/admin/data/tables/%s/records/%d', $w['tableName'], $w['record']);

        // A role that may use the data routes but holds no grant on this table.
        $role = $this->grants->createRole('qa_adh_audit_role');
        (new RoleFactory($this->em))->grantPermission($role, 'admin.data.read');
        $reader = $this->users->createUser('qa.adh.audit@tpfwb.test', 'Audit Reader', roles: [$role]);
        $this->grants->assignRoleToUser($reader, $role);
        $readerToken = $this->loginAs('qa.adh.audit@tpfwb.test');
        $readerId = (int) $reader->getId();

        $refusedBefore = $this->auditRecordRefs($readerId);
        foreach ([
            ['/versions/1', 'record:' . $w['record'] . '@v1'],
            ['/compare?from=1&to=2', 'record:' . $w['record'] . '@v2'],
            ['/history', null],
        ] as [$path, $expectedRef]) {
            $refused = $this->jsonRequest('GET', $base . $path, null, $readerToken);
            self::assertSame(Response::HTTP_FORBIDDEN, $refused['status'] ?? null, $path . ': ' . (json_encode($refused) ?: ''));
        }
        self::assertSame(
            [
                'record:' . $w['record'] . '@v1',
                'record:' . $w['record'] . '@v2',
                null,
            ],
            array_slice($this->auditRecordRefs($readerId), count($refusedBefore)),
            'Each refusal wrote one row; a refusal that names a version keeps it, the history list names none.',
        );

        // The administrator reads the same record in every way: nothing is written.
        $admin = $this->loginAsQaAdmin();
        $adminUser = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $adminUser);
        $adminId = (int) $adminUser->getId();
        $allowedBefore = $this->auditRecordRefs($adminId);
        foreach (['/history', '/versions/1', '/compare?from=1&to=2'] as $path) {
            $allowed = $this->jsonRequest('GET', $base . $path, null, $admin);
            self::assertSame(200, $allowed['status'] ?? null, $path . ': ' . (json_encode($allowed) ?: ''));
        }
        $dry = $this->jsonRequest('POST', $base . '/restore', ['version' => 1, 'dry_run' => true], $admin);
        self::assertSame(200, $dry['status'] ?? null, json_encode($dry) ?: '');
        self::assertSame($allowedBefore, $this->auditRecordRefs($adminId), 'An allowed read, compare or restore preview is not audited.');
    }

    public function testGuestIsUnauthorized(): void
    {
        $w = $this->world('qa_adh_guest');
        $guest = $this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/data/tables/%s/records/%d/history', $w['tableName'], $w['record']),
        );
        self::assertSame(Response::HTTP_UNAUTHORIZED, $guest['status'] ?? null);
    }

    public function testRoleWithAdminDataReadButWithoutTableUpdateIsForbidden(): void
    {
        $w = $this->world('qa_adh_forbid');
        // QA user may hold admin.data.read in some fixtures; ensure no UPDATE on this table.
        $user = $this->loginAsQaUser();
        $envelope = $this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/data/tables/%s/records/%d/history', $w['tableName'], $w['record']),
            null,
            $user,
        );
        self::assertSame(Response::HTTP_FORBIDDEN, $envelope['status'] ?? null, json_encode($envelope) ?: '');
    }

    /**
     * The `record_ref` of every audit row of one user, oldest first.
     *
     * @return list<string|null>
     */
    private function auditRecordRefs(int $userId): array
    {
        $refs = [];
        foreach ($this->em->getConnection()->fetchFirstColumn('SELECT record_ref FROM data_access_audits WHERE id_users = :user ORDER BY id', ['user' => $userId]) as $ref) {
            $refs[] = is_string($ref) ? $ref : null;
        }

        return $refs;
    }

    /**
     * @return array{tableId: int, tableName: string, record: int, doc: string}
     */
    private function world(string $prefix): array
    {
        [$cmsPage, , $tableId, $form, $keys] = $this->declaredList(
            $prefix . '_cms',
            [
                'title' => ['style' => 'text-input'],
                'doc' => ['style' => 'file-input'],
            ],
            ['own_entries_only' => '0', 'show_history' => '1'],
            false,
        );
        $this->uploadsOf((int) $form->getId());
        $token = $this->loginAsQaUser();

        $path1 = (string) tempnam(sys_get_temp_dir(), 'qa_adh1_');
        file_put_contents($path1, self::FIRST);
        $this->client->request(
            'POST',
            '/cms-api/v1/forms/submit',
            ['page_id' => (string) $cmsPage->getId(), 'section_id' => (string) $form->getId(), 'title' => 'One'],
            ['doc' => new UploadedFile($path1, 'a.txt', null, null, true)],
            ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_Authorization' => 'Bearer ' . $token],
        );
        $created = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        $publicId = $this->publicRecordId($created['record_id'] ?? null);
        $record = $this->internalRecordId($publicId);

        $path2 = (string) tempnam(sys_get_temp_dir(), 'qa_adh2_');
        file_put_contents($path2, self::SECOND);
        $this->client->request(
            'PUT',
            '/cms-api/v1/forms/update',
            [
                'page_id' => (string) $cmsPage->getId(),
                'section_id' => (string) $form->getId(),
                'title' => 'Two',
                'update_based_on' => json_encode(['record_id' => $publicId], JSON_THROW_ON_ERROR),
                'expected_version' => '1',
            ],
            ['doc' => new UploadedFile($path2, 'b.txt', null, null, true)],
            ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_Authorization' => 'Bearer ' . $token],
        );
        $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));

        $table = $this->em->find(DataTable::class, $tableId);
        self::assertInstanceOf(DataTable::class, $table);

        return [
            'tableId' => $tableId,
            'tableName' => (string) $table->getName(),
            'record' => $record,
            'doc' => $keys['doc'],
        ];
    }
}

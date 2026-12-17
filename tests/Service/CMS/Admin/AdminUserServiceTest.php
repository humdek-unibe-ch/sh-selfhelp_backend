<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Lookup;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\UserRepository;
use App\Service\CMS\Admin\AdminUserActivationService;
use App\Service\CMS\Admin\AdminUserBatchService;
use App\Service\CMS\Admin\AdminUserImpersonationService;
use App\Service\CMS\Admin\AdminUserReader;
use App\Service\CMS\Admin\AdminUserService;
use App\Service\Core\LookupService;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service-level coverage for the user services ({@see AdminUserService}, {@see AdminUserReader},
 * {@see AdminUserBatchService}, {@see AdminUserActivationService}, {@see AdminUserImpersonationService}; plan Phase 5 — users).
 *
 * Migrated off the old developer-data variant: it now extends
 * {@see QaKernelTestCase} (seeded QA baseline + DAMA rollback), acts as the
 * seeded `qa.admin` persona for permission-scoped reads, and writes only
 * `qa.`-prefixed records. Negative permission behaviour for the HTTP surface
 * lives in the controller permission-matrix tests; this class asserts the
 * service contract (shapes, pagination, lifecycle, system-user guards).
 */
class AdminUserServiceTest extends QaKernelTestCase
{
    private AdminUserService $adminUserService;
    private AdminUserReader $adminUserReader;
    private AdminUserBatchService $adminUserBatch;
    private AdminUserActivationService $adminUserActivation;
    private AdminUserImpersonationService $adminUserImpersonation;
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminUserService = $this->service(AdminUserService::class);
        $this->adminUserReader = $this->service(AdminUserReader::class);
        $this->adminUserBatch = $this->service(AdminUserBatchService::class);
        $this->adminUserActivation = $this->service(AdminUserActivationService::class);
        $this->adminUserImpersonation = $this->service(AdminUserImpersonationService::class);

        $admin = $this->service(UserRepository::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin, 'QA admin persona must be seeded.');
        $this->adminId = (int) $admin->getId();
    }

    /** Unique qa.-prefixed e-mail for a throwaway user created inside one test. */
    private function qaEmail(string $slug): string
    {
        return 'qa.svc.' . $slug . '.' . uniqid('', false) . '@tpfwb.test';
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function createQaUser(string $slug, array $overrides = []): array
    {
        $data = array_merge([
            'email' => $this->qaEmail($slug),
            'name' => 'qa_svc_' . $slug,
            'user_name' => 'qa_svc_' . $slug . '_' . uniqid('', false),
            'password' => QaBaselineFixture::QA_PASSWORD,
            'enable_validation' => false,
        ], $overrides);

        return $this->adminUserService->createUser($this->adminId, $data);
    }

    /**
     * @group user-service
     */
    public function testGetFilteredUsersWithDefaultParameters(): void
    {
        $result = $this->adminUserReader->getFilteredUsers($this->adminId);

        $this->assertIsArray($result['users']);
        $this->assertArrayHasKey('pagination', $result);

        $pagination = $this->asArray($result['pagination']);
        foreach (['page', 'pageSize', 'totalCount', 'totalPages', 'hasNext', 'hasPrevious'] as $key) {
            $this->assertArrayHasKey($key, $pagination);
        }
        $this->assertSame(1, $pagination['page']);
        $this->assertSame(20, $pagination['pageSize']);
        $this->assertFalse($pagination['hasPrevious']);
        // The seeded QA personas guarantee the admin sees a non-empty list.
        $this->assertGreaterThan(0, $pagination['totalCount']);
    }

    /**
     * @group user-service
     */
    public function testGetFilteredUsersWithPagination(): void
    {
        $result = $this->adminUserReader->getFilteredUsers($this->adminId, 1, 2);

        $this->assertLessThanOrEqual(2, count($this->asList($result['users'])));
        $pagination = $this->asArray($result['pagination']);
        $this->assertSame(1, $pagination['page']);
        $this->assertSame(2, $pagination['pageSize']);
    }

    /**
     * @group user-service
     */
    public function testGetFilteredUsersWithSearchFindsTheSeededAdmin(): void
    {
        $result = $this->adminUserReader->getFilteredUsers($this->adminId, 1, 50, 'qa.admin');

        $this->assertIsArray($result['users']);
        $emails = array_column($result['users'], 'email');
        $this->assertContains(QaBaselineFixture::QA_ADMIN_EMAIL, $emails);
    }

    /**
     * @group user-service
     */
    public function testGetFilteredUsersWithSorting(): void
    {
        $result = $this->adminUserReader->getFilteredUsers($this->adminId, 1, 50, null, 'email', 'asc');

        $this->assertIsArray($result['users']);
        if (count($result['users']) > 1) {
            $emails = array_column($result['users'], 'email');
            $sorted = $emails;
            sort($sorted);
            $this->assertSame($sorted, $emails, 'Users should be sorted by email ascending.');
        }
    }

    /**
     * @group user-service
     */
    public function testCreateUserSuccess(): void
    {
        $email = $this->qaEmail('create');
        $result = $this->createQaUser('create', ['email' => $email]);

        $this->assertArrayHasKey('id', $result);
        $this->assertSame($email, $result['email']);
        $this->assertSame('qa_svc_create', $result['name']);
        $this->assertFalse($result['blocked']);

        $this->adminUserService->deleteUser($this->adminId, $this->asInt($result['id']));
    }

    /**
     * `users.id_user_types` has no database default: the admin screen sets the type by code.
     *
     * @group user-service
     */
    public function testCreateUserSetsTheUserTypeByCode(): void
    {
        $result = $this->createQaUser('type-by-code');
        $userId = $this->asInt($result['id']);

        $typeCode = $this->em->getConnection()->fetchOne(
            'SELECT t.lookup_code FROM users u JOIN lookups t ON t.id = u.id_user_types AND t.type_code = :type WHERE u.id = :id',
            ['type' => LookupService::USER_TYPES, 'id' => $userId],
        );
        $this->assertSame(LookupService::USER_TYPES_USER, $typeCode, 'An admin-created user has the user type.');

        $this->adminUserService->deleteUser($this->adminId, $userId);
    }

    /**
     * @group user-service
     */
    public function testCreateUserWithMissingEmailThrowsException(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_BAD_REQUEST);

        $this->adminUserService->createUser($this->adminId, [
            'name' => 'qa_svc_no_email',
            'password' => QaBaselineFixture::QA_PASSWORD,
        ]);
    }

    /**
     * @group user-service
     */
    public function testCreateUserWithDuplicateEmailThrowsException(): void
    {
        $email = $this->qaEmail('dup');
        $first = $this->createQaUser('dup', ['email' => $email]);

        try {
            $this->expectException(ServiceException::class);
            $this->adminUserService->createUser($this->adminId, [
                'email' => $email,
                'name' => 'qa_svc_dup_2',
                'password' => QaBaselineFixture::QA_PASSWORD,
                'enable_validation' => false,
            ]);
        } finally {
            $this->adminUserService->deleteUser($this->adminId, $this->asInt($first['id']));
        }
    }

    /**
     * @group user-service
     */
    public function testGetUserByIdReturnsDetailWithGroupsAndRoles(): void
    {
        $created = $this->createQaUser('getbyid');
        $userId = $this->asInt($created['id']);

        $result = $this->adminUserReader->getUserById($userId);

        $this->assertSame($userId, $result['id']);
        $this->assertSame($created['email'], $result['email']);
        $this->assertArrayHasKey('groups', $result);
        $this->assertArrayHasKey('roles', $result);
        $this->assertIsArray($result['groups']);
        $this->assertIsArray($result['roles']);

        $this->adminUserService->deleteUser($this->adminId, $userId);
    }

    /**
     * @group user-service
     */
    public function testGetUserByIdNotFoundThrowsException(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('user_not_found');
        $this->expectExceptionCode(Response::HTTP_NOT_FOUND);

        $this->adminUserReader->getUserById(999999);
    }

    /**
     * @group user-service
     */
    public function testUpdateUserSuccess(): void
    {
        $created = $this->createQaUser('update', ['name' => 'qa_svc_update']);
        $userId = $this->asInt($created['id']);

        $result = $this->adminUserService->updateUser($this->adminId, $userId, [
            'name' => 'qa_svc_update_changed',
            'blocked' => true,
        ]);

        $this->assertSame($userId, $result['id']);
        $this->assertSame('qa_svc_update_changed', $result['name']);
        $this->assertTrue($result['blocked']);
        $this->assertSame($created['email'], $result['email']);

        $this->adminUserService->deleteUser($this->adminId, $userId);
    }

    /**
     * @group user-service
     */
    public function testUpdateUserNotFoundThrowsException(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('user_not_found');
        $this->expectExceptionCode(Response::HTTP_NOT_FOUND);

        $this->adminUserService->updateUser($this->adminId, 999999, ['name' => 'qa_svc_ghost']);
    }

    /**
     * @group user-service
     */
    public function testToggleUserBlockSuccess(): void
    {
        $created = $this->createQaUser('block');
        $userId = $this->asInt($created['id']);

        $blocked = $this->adminUserService->toggleUserBlock($userId, true);
        $this->assertTrue($blocked['blocked']);

        $unblocked = $this->adminUserService->toggleUserBlock($userId, false);
        $this->assertFalse($unblocked['blocked']);

        $this->adminUserService->deleteUser($this->adminId, $userId);
    }

    /**
     * @group user-service
     */
    public function testDeleteUserSuccess(): void
    {
        $created = $this->createQaUser('delete');
        $userId = $this->asInt($created['id']);

        $this->assertTrue($this->adminUserService->deleteUser($this->adminId, $userId));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('user_not_found');
        $this->adminUserReader->getUserById($userId);
    }

    /**
     * @group user-service
     */
    public function testDeleteUserNotFoundThrowsException(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('user_not_found');
        $this->expectExceptionCode(Response::HTTP_NOT_FOUND);

        $this->adminUserService->deleteUser($this->adminId, 999999);
    }

    /**
     * @group user-service
     */
    public function testDeleteSystemUserThrowsException(): void
    {
        // The QA baseline ships no system account, so promote a throwaway qa
        // user with is_system at the entity level (DAMA rolls it back).
        $created = $this->createQaUser('sysguard');
        $userId = $this->asInt($created['id']);

        $entity = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $entity);
        $entity->setIsSystem(true);
        $this->em->flush();

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('cannot_delete_system_users');
        $this->expectExceptionCode(Response::HTTP_FORBIDDEN);

        $this->adminUserService->deleteUser($this->adminId, $userId);
    }

    /**
     * @group user-service
     */
    public function testGetUserGroupsAndRolesReturnArrays(): void
    {
        $created = $this->createQaUser('relations');
        $userId = $this->asInt($created['id']);

        $this->assertGreaterThanOrEqual(0, count($this->adminUserReader->getUserGroups($userId)));
        $this->assertGreaterThanOrEqual(0, count($this->adminUserReader->getUserRoles($userId)));

        $this->adminUserService->deleteUser($this->adminId, $userId);
    }

    /**
     * @group user-service
     */
    public function testInvalidPageParametersGetNormalized(): void
    {
        // validatePaginationParams clamps via max(1, min(MAX_PAGE_SIZE, n)):
        // page floors at 1, pageSize is clamped into [1, 100].
        $this->assertSame(1, $this->jsonGet($this->adminUserReader->getFilteredUsers($this->adminId, 0, 20), 'pagination', 'page'));
        $this->assertSame(1, $this->jsonGet($this->adminUserReader->getFilteredUsers($this->adminId, 1, 0), 'pagination', 'pageSize'));
        $this->assertSame(100, $this->jsonGet($this->adminUserReader->getFilteredUsers($this->adminId, 1, 150), 'pagination', 'pageSize'));
    }

    /**
     * @group user-service
     */
    public function testInvalidSortDirectionGetsNormalized(): void
    {
        $result = $this->adminUserReader->getFilteredUsers($this->adminId, 1, 20, null, 'email', 'invalid');

        $this->assertIsArray($result['users']);
        $this->assertArrayHasKey('pagination', $result);
    }

    /**
     * @group user-service
     */
    public function testSendActivationMailReturnsSuccessWithoutRealOutbound(): void
    {
        $created = $this->createQaUser('activation', ['enable_validation' => false]);
        $userId = $this->asInt($created['id']);

        // Simulate a user awaiting activation.
        $entity = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $entity);
        $entity->setBlocked(true);
        $this->em->flush();

        $result = $this->adminUserActivation->sendActivationMail($userId);

        $this->assertTrue($result['success']);
        $this->assertSame('Activation email sent successfully', $result['message']);
        $this->assertSame($userId, $result['user_id']);
        $this->assertSame($created['email'], $result['email']);
        $this->assertArrayHasKey('token', $result);
        $this->assertArrayHasKey('job_id', $result);
        $this->assertArrayHasKey('validation_url', $result);

        $this->adminUserService->deleteUser($this->adminId, $userId);
    }

    /**
     * @group user-service
     */
    /**
     * Seed one data row (with a cell) owned by the given user, so a clean-data
     * test has real user-produced content to erase.
     */
    private function seedDataRowFor(int $userId): int
    {
        $dataTable = new \App\Entity\DataTable(new \DateTimeImmutable('now'));
        $dataTable->setName('qa_clean_' . uniqid('', false));
        $this->em->persist($dataTable);

        $dataCol = new \App\Entity\DataCol();
        $dataCol->setFieldKey('qa_clean_col');
        $dataCol->setDataTable($dataTable);
        $this->em->persist($dataCol);

        $dataRow = new \App\Entity\DataRow(new \DateTimeImmutable('now'), \App\Service\Core\PublicId::generate());
        $dataRow->setDataTable($dataTable);
        $dataRow->setOwner($this->em->getReference(\App\Entity\User::class, $userId));
        $this->em->persist($dataRow);

        $language = $this->em->getRepository(\App\Entity\Language::class)->find(1);
        self::assertInstanceOf(\App\Entity\Language::class, $language);

        $dataCell = new \App\Entity\DataCell();
        $dataCell->setDataRow($dataRow);
        $dataCell->setDataCol($dataCol);
        $dataCell->setLanguage($language);
        $dataCell->setValue('qa_clean_secret_value');
        $this->em->persist($dataCell);

        $this->em->flush();

        return (int) $dataRow->getId();
    }

    /**
     * The core erasure contract: everything the user produced goes, the account
     * itself stays. Asserts the side effects rather than the return value —
     * the previous stub returned true while deleting nothing.
     *
     * @group user-service
     */
    public function testCleanUserDataErasesProducedContentButKeepsTheAccount(): void
    {
        $created = $this->createQaUser('clean');
        $userId = $this->asInt($created['id']);

        $user = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $user);

        // Seed each erasable kind: a data row + cell, and a scheduled job.
        $dataRowId = $this->seedDataRowFor($userId);
        $jobFactory = new \App\Tests\Support\Factories\ScheduledJobFactory($this->em);
        $jobFactory->createDueQueuedEmailJob($user, 'qa_clean_job');

        // Transaction.id_users is the ACTING user (TransactionService reads
        // getCurrentUser()), and this kernel test has no authenticated request,
        // so seed the user's activity rows directly. This is the same relation
        // the admin Users list counts as its "Activity" column
        // (User::$transactions, mappedBy 'user').
        foreach (['qa_clean_activity_1', 'qa_clean_activity_2'] as $verbalLog) {
            $transaction = new \App\Entity\Transaction(new \DateTimeImmutable('now'));
            $transaction->setUser($user);
            $transaction->setTransactionLog($verbalLog);
            $this->em->persist($transaction);
        }
        $this->em->flush();

        $transactionsBefore = $this->countRowsForUser(\App\Entity\Transaction::class, 'user', $userId);
        self::assertSame(2, $transactionsBefore, 'User must have activity before cleaning.');

        $result = $this->adminUserService->cleanUserData($this->adminId, $userId);

        self::assertTrue($result['cleaned']);
        $removed = $this->asArray($result['removed']);
        self::assertSame(1, $removed['data_rows']);
        self::assertSame(1, $removed['data_cells']);
        self::assertSame(1, $removed['scheduled_jobs']);
        // Audit rows are kept and only lose the link to the user; the count is
        // the number of rows detached, not deleted.
        self::assertSame(2, $removed['transactions']);
        self::assertSame(0, $removed['data_access_audits']);

        $this->em->clear();

        // The produced content is gone...
        self::assertNull($this->em->getRepository(\App\Entity\DataRow::class)->find($dataRowId));
        self::assertSame(0, $this->countRowsForUser(\App\Entity\ScheduledJob::class, 'user', $userId));
        self::assertSame(0, $this->countRowsForUser(\App\Entity\DataCell::class, null, $userId));

        // ...but the account survives — this is the whole point of clean-data.
        $stillThere = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $stillThere);
        self::assertSame($created['email'], $stillThere->getEmail());

        // The user's own activity no longer points at them, so the admin Users
        // list "Activity" column (User::$transactions) drops to zero as the UI
        // promises ...
        self::assertSame(0, $this->countRowsForUser(\App\Entity\Transaction::class, 'user', $userId));
        // ... but the audit rows themselves are kept: the history of what
        // changed survives, only the person is cut loose.
        $keptRows = (int) $this->em
            ->createQuery('SELECT COUNT(t) FROM App\Entity\Transaction t WHERE t.transactionLog LIKE :log')
            ->setParameter('log', 'qa_clean_activity_%')
            ->getSingleScalarResult();
        self::assertSame(2, $keptRows, 'Audit rows must survive the erasure without the user link.');

        // The erasure itself is still audited. The entry is attributed to the
        // ACTING admin (TransactionService uses getCurrentUser(), null here in
        // a kernel test), so it is found by its log text, not by the subject.
        $auditEntries = (int) $this->em
            ->createQuery(
                'SELECT COUNT(t) FROM App\Entity\Transaction t WHERE t.transactionLog LIKE :log'
            )
            // transaction_log stores a JSON blob, so the message is nested
            // inside its "verbal_log" key rather than starting the column.
            ->setParameter('log', '%User data cleaned: ' . $this->asString($created['email']) . '%')
            ->getSingleScalarResult();
        self::assertSame(1, $auditEntries, 'The erasure must leave an audit entry behind.');
    }

    /**
     * Count rows of an entity belonging to a user. For DataCell (which has no
     * id_users of its own) the ownership is resolved through its data row.
     *
     * @param class-string $entityClass
     */
    private function countRowsForUser(string $entityClass, ?string $field, int $userId): int
    {
        if ($entityClass === \App\Entity\DataCell::class) {
            return (int) $this->em
                ->createQuery(
                    // COUNT(c.value): DataCell has a composite primary key, so
                    // Doctrine cannot count the entity alias itself.
                    'SELECT COUNT(c.value) FROM App\Entity\DataCell c WHERE c.dataRow IN ('
                    . 'SELECT dr FROM App\Entity\DataRow dr WHERE IDENTITY(dr.owner) = :userId)'
                )
                ->setParameter('userId', $userId)
                ->getSingleScalarResult();
        }

        return (int) $this->em
            ->createQuery('SELECT COUNT(e) FROM ' . $entityClass . ' e WHERE e.' . $field . ' = :userId')
            ->setParameter('userId', $userId)
            ->getSingleScalarResult();
    }

    /**
     * @group user-service
     */
    public function testCleanUserDataOnSystemUserThrowsException(): void
    {
        $created = $this->createQaUser('cleansysguard');
        $userId = $this->asInt($created['id']);

        $entity = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $entity);
        $entity->setIsSystem(true);
        $this->em->flush();

        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_FORBIDDEN);

        $this->adminUserService->cleanUserData($this->adminId, $userId);
    }

    /**
     * @group user-service
     */
    public function testCleanUserDataNotFoundThrowsException(): void
    {
        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('user_not_found');
        $this->expectExceptionCode(Response::HTTP_NOT_FOUND);

        $this->adminUserService->cleanUserData($this->adminId, 999999);
    }

    /**
     * @group user-service
     */
    public function testCleanUserDataErasesTheUsersUploadedFormFiles(): void
    {
        $created = $this->createQaUser('clean-files');
        $userId = $this->asInt($created['id']);
        $userDir = $this->service(\App\Service\CMS\FormFileUploadService::class)->storageRoot() . '/user_' . $userId;
        mkdir($userDir . '/section_1/field_qa_upload', 0755, true);
        file_put_contents($userDir . '/section_1/field_qa_upload/qa_upload.txt', 'qa');

        try {
            $result = $this->adminUserService->cleanUserData($this->adminId, $userId);

            $this->assertTrue($result['cleaned']);
            $this->assertSame(1, $result['removed']['form_files'] ?? null);
            $this->assertDirectoryDoesNotExist($userDir);
        } finally {
            if (is_dir($userDir)) {
                @unlink($userDir . '/section_1/field_qa_upload/qa_upload.txt');
                @rmdir($userDir . '/section_1/field_qa_upload');
                @rmdir($userDir . '/section_1');
                @rmdir($userDir);
            }
            $this->adminUserService->deleteUser($this->adminId, $userId);
        }
    }

    /**
     * @group user-service
     */
    public function testCsvImportRefusesGroupsTheCallerCannotCreateUsersIn(): void
    {
        $editor = $this->service(UserRepository::class)->findOneBy(['email' => QaBaselineFixture::QA_EDITOR_EMAIL]);
        self::assertInstanceOf(User::class, $editor, 'QA editor persona must be seeded.');
        $email = $this->qaEmail('import-denied');

        $result = $this->adminUserBatch->importUsers((int) $editor->getId(), [
            ['email' => $email, 'name' => 'qa_svc_import_denied', 'user_name' => '', 'groups' => 'subject'],
        ]);

        $this->assertSame(0, $result['imported']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringContainsString('Access denied', $result['errors'][0]['message']);
        $this->assertNull($this->service(UserRepository::class)->findOneByEmail($email), 'A denied row must not create the user.');
    }

    /**
     * @group user-service
     */
    public function testCsvImportByAdminCreatesUserInNamedGroup(): void
    {
        $email = $this->qaEmail('import-allowed');

        $result = $this->adminUserBatch->importUsers($this->adminId, [
            ['email' => $email, 'name' => 'qa_svc_import_allowed', 'user_name' => '', 'groups' => 'subject'],
        ]);

        $this->assertSame(1, $result['imported'], json_encode($result['errors']) ?: '');
        $this->service(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $created = $this->service(UserRepository::class)->findOneByEmail($email);
        self::assertInstanceOf(User::class, $created);
        $this->assertContains('subject', array_map(static fn ($g) => $g->getName(), $created->getGroups()->toArray()));

        $this->adminUserService->deleteUser($this->adminId, (int) $created->getId());
    }

    /**
     * The CSV import creates users like the admin screen does: the type is set by code.
     *
     * @group user-service
     */
    public function testCsvImportSetsTheUserTypeByCode(): void
    {
        $email = $this->qaEmail('import-type');

        $result = $this->adminUserBatch->importUsers($this->adminId, [
            ['email' => $email, 'name' => 'qa_svc_import_type', 'user_name' => '', 'groups' => 'subject'],
        ]);

        $this->assertSame(1, $result['imported'], json_encode($result['errors']) ?: '');
        $this->service(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $created = $this->service(UserRepository::class)->findOneByEmail($email);
        self::assertInstanceOf(User::class, $created);
        $userType = $created->getUserType();
        self::assertInstanceOf(Lookup::class, $userType, 'An imported user has a user type.');
        $this->assertSame(LookupService::USER_TYPES, $userType->getTypeCode());
        $this->assertSame(LookupService::USER_TYPES_USER, $userType->getLookupCode(), 'An imported user has the user type.');

        $this->adminUserService->deleteUser($this->adminId, (int) $created->getId());
    }

    /**
     * @group user-service
     */
    public function testImpersonateUserReturnsToken(): void
    {
        $created = $this->createQaUser('impersonate');
        $userId = $this->asInt($created['id']);

        $result = $this->adminUserImpersonation->impersonateUser($this->adminId, $userId);

        $this->assertArrayHasKey('impersonation_token', $result);
        $this->assertNotEmpty($result['impersonation_token']);
        $this->assertSame($created['email'], $result['target_email']);

        $this->adminUserService->deleteUser($this->adminId, $userId);
    }
}

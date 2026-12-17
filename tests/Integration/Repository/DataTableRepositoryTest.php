<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Repository\DataTableRepository;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataService;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Integration coverage for {@see DataTableRepository} (the id by name) and for the reads of the
 * generic data store behind the admin data + frontend list views, which live in {@see DataReadService}
 * since a repository calls no service (plan Phase 9: repository integration tests). Rows are seeded through
 * the real save path so the reads see them exactly as production would.
 */
final class DataTableRepositoryTest extends QaKernelTestCase
{
    private DataTableRepository $repository;
    private DataReadService $reader;
    private DataTableFactory $tables;
    private DataService $dataService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->service(DataTableRepository::class);
        $this->reader = $this->service(DataReadService::class);
        $this->dataService = $this->service(DataService::class);
        $this->tables = new DataTableFactory($this->em, $this->dataService);
    }

    public function testGetDataTableIdByNameResolves(): void
    {
        $table = $this->tables->createTable('qa_dt_repo_id');

        self::assertSame((int) $table->getId(), $this->repository->getDataTableIdByName('qa_dt_repo_id'));
    }

    public function testGetDataTableWithFilterReturnsTheSeededRow(): void
    {
        $userId = $this->qaUserId();
        [$table, ] = $this->tables->createTableWithRow('qa_dt_repo_rows', $userId, 'qa-repo-value');

        $rows = $this->reader->rows(new DataQuery(
            tableId: (int) $table->getId(),
            ownerScope: DataQuery::OWNER_USER,
            userId: $userId,
            limit: null,
            excludeDeleted: true,
        ));

        self::assertNotEmpty($rows, 'The seeded row must be readable through the data query engine.');
        self::assertStringContainsString('qa-repo-value', $this->flatten($rows));
    }

    public function testInsertLiveIfAbsentReturnsTheSameTableTwice(): void
    {
        $first = $this->repository->insertLiveIfAbsent('qa_dbf_table', null);
        $second = $this->repository->insertLiveIfAbsent('qa_dbf_table', null);

        self::assertTrue($first['created']);
        self::assertFalse($second['created']);
        self::assertSame($first['id'], $second['id']);
        self::assertSame(
            1,
            self::coerceInt($this->em->getConnection()->fetchOne(
                'SELECT COUNT(*) FROM data_tables WHERE name_live = :n',
                ['n' => 'qa_dbf_table'],
            )),
        );
    }

    public function testTheUniqueKeyRefusesASecondLiveName(): void
    {
        $this->repository->insertLiveIfAbsent('qa_dbf_table2', null);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->getConnection()->executeStatement(
            "INSERT INTO data_tables (name, timestamp) VALUES ('qa_dbf_table2', UTC_TIMESTAMP())"
        );
    }

    public function testExcludeDeletedHidesSoftDeletedRows(): void
    {
        $userId = $this->qaUserId();
        [$table, $recordId] = $this->tables->createTableWithRow('qa_dt_repo_softdelete', $userId, 'qa-soft-deleted');

        // Soft-delete through the real service (ownEntriesOnly=false: no logged-in
        // user in a kernel test). This also invalidates the data-table cache.
        self::assertTrue($this->dataService->deleteData((int) $table->getId(), $recordId, false));

        $visible = $this->reader->rows(new DataQuery(
            tableId: (int) $table->getId(),
            ownerScope: DataQuery::OWNER_USER,
            userId: $userId,
            limit: null,
            excludeDeleted: true,
        ));
        self::assertStringNotContainsString('qa-soft-deleted', $this->flatten($visible), 'excludeDeleted=true must hide soft-deleted rows.');

        $all = $this->reader->rows(new DataQuery(
            tableId: (int) $table->getId(),
            ownerScope: DataQuery::OWNER_USER,
            userId: $userId,
            limit: null,
            excludeDeleted: false,
        ));
        self::assertStringContainsString('qa-soft-deleted', $this->flatten($all), 'excludeDeleted=false must still include soft-deleted rows.');
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function flatten(array $rows): string
    {
        return (string) json_encode($rows);
    }

    private function qaUserId(): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user, 'qa.user must be seeded. Run: composer test:reset-db');

        return (int) $user->getId();
    }
}

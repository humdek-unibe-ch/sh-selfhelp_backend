<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Field;
use App\Entity\Language;
use App\Entity\Section;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Common\DataTableFilterService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Security regression matrix for every audited SQL filter call site
 * (see docs/developer/data-table-filter-safety.md).
 */
final class FilterSafetyTest extends QaWebTestCase
{
    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var EntityManagerInterface $em */
        $em = $this->service(EntityManagerInterface::class);
        $this->em = $em;
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    /** Call site #1 — DataTableFilterService::prepareFilter (direct). */
    public function testCallSitePrepareFilterRejectsMaliciousRouteRecordId(): void
    {
        $service = $this->service(DataTableFilterService::class);
        $filter = $service->prepareFilter(
            'record_id = {{route.record_id}}',
            ['route' => ['record_id' => "1 OR 1=1"]],
        );

        self::assertSame('', $filter);
    }

    /** Call site #1 — SQL denylist. */
    public function testCallSitePrepareFilterRejectsSqlInjectionFragment(): void
    {
        $service = $this->service(DataTableFilterService::class);
        $filter = $service->prepareFilter("status = 'ok'; DROP TABLE data_rows", []);

        self::assertSame('', $filter);
    }

    /** Call site #4 — DataReadService::getData boundary strips unsafe filters. */
    public function testCallSiteDataServiceGetDataStripsUnsafeFilter(): void
    {
        [$tableId] = $this->seedSingleRowTable('qa_fs_getdata');

        $dataRead = $this->service(DataReadService::class);
        $rows = $dataRead->getData(
            $tableId,
            "'; DELETE FROM data_rows WHERE '1'='1",
            ownEntriesOnly: false,
            userId: -1,
        );

        self::assertSame([], $rows, 'Unsafe filter must return no rows, never inject SQL.');
    }

    /** Call site #4 — DataReadService::getDataWithUserGroupFilter boundary. */
    public function testCallSiteDataServiceGetDataWithUserGroupFilterStripsUnsafeFilter(): void
    {
        [$tableId] = $this->seedSingleRowTable('qa_fs_group');

        $dataRead = $this->service(DataReadService::class);
        $rows = $dataRead->getDataWithUserGroupFilter(
            $tableId,
            2,
            "1; DROP TABLE data_rows",
        );

        self::assertSame([], $rows);
    }

    /** Call site #3 — SectionDataApplicator::fetchData / retrieveData (data_config path). */
    public function testCallSiteDataConfigRetrieveDataRejectsMaliciousFilter(): void
    {
        [, , $tableName] = $this->seedSingleRowTable('qa_fs_datacfg', returnTableName: true);
        self::assertIsString($tableName);

        $utility = $this->service(SectionUtilityService::class);
        $rows = $utility->retrieveData([
            'table' => $tableName,
            'retrieve' => 'all',
            'filter' => "'; DELETE FROM data_rows WHERE '1'='1",
            'current_user' => false,
        ]);

        self::assertSame([], $rows, 'Malicious data_config filter must return no rows.');
    }

    /** Call site #6 — DataService update-path typed predicate builder. */
    public function testCallSiteUpdatePredicateEscapesQuotes(): void
    {
        $service = $this->service(DataTableFilterService::class);
        self::assertSame(
            " AND title = 'O''Reilly'",
            $service->buildStringEqualityPredicate('title', "O'Reilly"),
        );
        self::assertSame('', $service->buildStringEqualityPredicate("title; DROP", 'x'));
    }

    /** Call site #5 — repository last-line guard (via service API used by repository). */
    #[DataProvider('repositoryGuardProvider')]
    public function testCallSiteRepositoryGuardRejectsBadFragments(string $raw, string $expected): void
    {
        $service = $this->service(DataTableFilterService::class);
        self::assertSame($expected, $service->guardForStoredProcedure($raw));
    }

    /**
     * @return list<array{string, string}>
     */
    public static function repositoryGuardProvider(): array
    {
        return [
            ['AND status = 1', 'AND status = 1'],
            ['AND x = {{route.record_id}}', ''],
            [str_repeat('A', DataTableFilterService::MAX_FILTER_LENGTH + 5), ''],
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: string|null}
     */
    private function seedSingleRowTable(string $keyword, bool $returnTableName = false): array
    {
        [$formPage, $formSection] = $this->pages->createFormPage($keyword . '_form', openAccess: true);
        $envelope = $this->jsonRequest('POST', '/cms-api/v1/forms/submit', [
            'page_id' => (int) $formPage->getId(),
            'section_id' => (int) $formSection->getId(),
            'form_data' => ['qa_answer' => 'seed'],
        ]);
        $recordId = $this->assertEnvelopeSuccess($envelope)['record_id'] ?? null;
        self::assertIsInt($recordId);

        $row = $this->em->getRepository(DataRow::class)->find($recordId);
        self::assertInstanceOf(DataRow::class, $row);
        $dataTable = $row->getDataTable();
        self::assertInstanceOf(DataTable::class, $dataTable);
        $tableId = (int) $dataTable->getId();

        return [$tableId, $recordId, $returnTableName ? (string) $dataTable->getName() : null];
    }

}

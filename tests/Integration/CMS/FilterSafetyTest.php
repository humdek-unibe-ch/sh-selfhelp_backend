<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\DataQuery\DataConfigValidator;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A structured filter never pastes author text into SQL. A leftover SQL-like
 * `data_config` filter reads nothing.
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

    public function testAStringFilterIsRefusedByTheValidator(): void
    {
        $problems = $this->service(DataConfigValidator::class)->problems([[
            'scope' => 'rows',
            'table' => 1,
            'retrieve' => 'all',
            'limit' => 10,
            'sort' => [['column' => 'record_id', 'direction' => 'asc']],
            'filter' => "status = 'ok'; DROP TABLE data_rows",
        ]]);

        self::assertSame([['code' => 'data_config_filter_text', 'path' => '[0].filter']], $problems);
    }

    public function testCallSiteDataConfigRetrieveDataRejectsMaliciousFilter(): void
    {
        [, , $tableName] = $this->seedSingleRowTable('qa_fs_datacfg', returnTableName: true);
        self::assertIsString($tableName);

        $utility = $this->service(SectionUtilityService::class);
        $rows = $utility->retrieveData([
            'table' => $tableName,
            'retrieve' => 'all',
            'limit' => 10,
            'sort' => [['column' => 'record_id', 'direction' => 'asc']],
            'filter' => "'; DELETE FROM data_rows WHERE '1'='1",
            'current_user' => false,
        ]);

        self::assertSame([], $rows, 'Malicious data_config filter must return no rows.');
    }

    public function testALeftoverSqlFilterOnACompleteReadReturnsNoRows(): void
    {
        [$tableId] = $this->seedSingleRowTable('qa_fs_getdata');

        $rows = $this->service(DataReadService::class)->getData(
            $tableId,
            "'; DELETE FROM data_rows WHERE '1'='1",
            ownEntriesOnly: false,
            userId: -1,
        );

        self::assertSame([], $rows);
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
        $publicId = $this->assertEnvelopeSuccess($envelope)['record_id'] ?? null;
        self::assertIsString($publicId);

        $row = $this->em->getRepository(DataRow::class)->findOneBy(['publicId' => $publicId]);
        self::assertInstanceOf(DataRow::class, $row);
        $recordId = (int) $row->getId();
        $dataTable = $row->getDataTable();
        self::assertInstanceOf(DataTable::class, $dataTable);
        $tableId = (int) $dataTable->getId();

        return [$tableId, $recordId, $returnTableName ? (string) $dataTable->getName() : null];
    }
}

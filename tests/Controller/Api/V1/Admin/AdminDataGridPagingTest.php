<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\CMS\DataService;
use App\Service\Core\PublicId;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The admin data grid pages, sorts and filters on the server (D322, 3h.2).
 */
final class AdminDataGridPagingTest extends QaWebTestCase
{
    private const BASE = '/cms-api/v1/admin/data';

    private DataTableFactory $tables;
    private string $tableName;
    /** @var list<int> */
    private array $recordIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $em = $this->service(EntityManagerInterface::class);
        $this->tables = new DataTableFactory($em, $this->service(DataService::class));
        $this->tableName = 'qa_grid_page';
        $this->tables->createTable($this->tableName);
        $owner = $this->qaUserId();
        $this->recordIds = [];
        for ($i = 1; $i <= 5; $i++) {
            $this->recordIds[] = $this->tables->addRow($this->tableName, ['note' => 'row-' . $i], $owner);
        }
    }

    public function testSecondPage(): void
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            self::BASE . '?table_name=' . $this->tableName . '&page=2&page_size=2&sort=record_id&direction=asc',
            null,
            $this->loginAsQaAdmin(),
        ));
        $rows = $this->asList($data['rows'] ?? null);
        self::assertCount(2, $rows);
        self::assertSame($this->recordIds[2], $this->asInt($this->asArray($rows[0])['record_id'] ?? null));
        self::assertSame($this->recordIds[3], $this->asInt($this->asArray($rows[1])['record_id'] ?? null));
        self::assertSame(
            ['page' => 2, 'page_size' => 2, 'total' => 5],
            $this->asArray($data['pagination'] ?? null),
        );
    }

    public function testPageSizeAbove100Is400(): void
    {
        $this->assertEnvelope400($this->jsonRequest(
            'GET',
            self::BASE . '?table_name=' . $this->tableName . '&page_size=101',
            null,
            $this->loginAsQaAdmin(),
        ));
    }

    public function testRowsCarryPublicId(): void
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            self::BASE . '?table_name=' . $this->tableName,
            null,
            $this->loginAsQaAdmin(),
        ));
        $rows = $this->asList($data['rows'] ?? null);
        self::assertNotSame([], $rows);
        $publicId = $this->asArray($rows[0])['public_id'] ?? null;
        self::assertIsString($publicId);
        self::assertTrue(PublicId::isValid($publicId));
    }

    private function qaUserId(): int
    {
        $user = $this->service(EntityManagerInterface::class)
            ->getRepository(\App\Entity\User::class)
            ->findOneBy(['email' => \App\DataFixtures\Test\QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(\App\Entity\User::class, $user);

        return (int) $user->getId();
    }
}

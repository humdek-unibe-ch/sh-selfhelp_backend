<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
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

    public function testSearchFindsARecordOnAnotherPage(): void
    {
        $term = $this->uniqueNoteOnRecord5();
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            self::BASE . '?table_name=' . $this->tableName . '&page=1&page_size=2&q=' . rawurlencode($term),
            null,
            $this->loginAsQaAdmin(),
        ));
        $rows = $this->asList($data['rows'] ?? null);
        self::assertCount(1, $rows);
        self::assertSame(
            ['page' => 1, 'page_size' => 2, 'total' => 1],
            $this->asArray($data['pagination'] ?? null),
        );
        self::assertSame($this->recordIds[4], $this->asInt($this->asArray($rows[0])['record_id'] ?? null));
    }

    public function testSearchOfOneCharacterIs400(): void
    {
        $envelope = $this->jsonRequest(
            'GET',
            self::BASE . '?table_name=' . $this->tableName . '&q=a',
            null,
            $this->loginAsQaAdmin(),
        );
        $this->assertEnvelope400($envelope);
        self::assertSame('request_invalid', $envelope['error'] ?? null);
    }

    public function testSearchAndFilterCombine(): void
    {
        $term = $this->uniqueNoteOnRecord5();
        $filter = rawurlencode(json_encode([
            'mode' => 'and',
            'children' => [
                ['column' => 'note', 'operator' => 'neq', 'value' => $term],
            ],
        ], JSON_THROW_ON_ERROR));
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            self::BASE . '?table_name=' . $this->tableName . '&page=1&page_size=2&q=' . rawurlencode($term) . '&filter=' . $filter,
            null,
            $this->loginAsQaAdmin(),
        ));
        self::assertCount(0, $this->asList($data['rows'] ?? null));
        self::assertSame(
            ['page' => 1, 'page_size' => 2, 'total' => 0],
            $this->asArray($data['pagination'] ?? null),
        );
    }

    private function uniqueNoteOnRecord5(): string
    {
        $term = 'qa-search-' . bin2hex(random_bytes(4));
        $saved = $this->service(DataService::class)->saveData(
            $this->tableName,
            [
                'note' => $term,
                'id_users' => $this->qaUserId(),
                'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            ],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            ['record_id' => $this->recordIds[4]],
            false,
        );
        self::assertSame($this->recordIds[4], $saved);

        return $term;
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

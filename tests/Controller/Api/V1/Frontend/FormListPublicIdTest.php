<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Service\Core\PublicId;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Response;

/**
 * List rows and history routes address a record by its public id (D313).
 */
#[PhpUnitGroup('form-list')]
final class FormListPublicIdTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testRowsCarryPublicIds(): void
    {
        $w = $this->ownRecord('qa_pid_rows');
        $state = $this->assertEnvelopeSuccess($this->state($w['page'], $w['list'], '', $w['token']));
        $rows = $state['rows'] ?? null;
        self::assertIsArray($rows);
        self::assertNotSame([], $rows);
        $row = $rows[0];
        self::assertIsArray($row);
        self::assertIsString($row['record_id'] ?? null);
        self::assertTrue(PublicId::isValid($row['record_id']));
        self::assertSame($w['publicId'], $row['record_id']);
    }

    public function testFormValuesCarryOnlyThePublicId(): void
    {
        $w = $this->ownRecord('qa_pid_fv');
        $this->pages->setSectionField($w['list'], 'allow_update', '1');
        $data = $this->assertEnvelopeSuccess($this->state(
            $w['page'],
            $w['list'],
            'list.record=' . $w['publicId'] . '&list.mode=edit',
            $w['token'],
        ));
        $selected = $data['selected'] ?? null;
        self::assertIsArray($selected);
        $formValues = $selected['form_values'] ?? null;
        self::assertIsArray($formValues);
        self::assertNotSame([], $formValues);
        $row = $formValues[0];
        self::assertIsArray($row);
        self::assertSame($w['publicId'], $row['record_id'] ?? null);
        self::assertArrayNotHasKey('public_id', $row);
        self::assertArrayNotHasKey('owner_public_id', $row);
    }

    public function testHistoryByPublicId(): void
    {
        $w = $this->ownRecord('qa_pid_hist');
        $uri = sprintf(
            '/cms-api/v1/lists/%d/records/%s/history?page_id=%d',
            $w['list']->getId(),
            $w['publicId'],
            $w['page']->getId(),
        );
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri, null, $w['token']));
    }

    public function testHistoryByIntegerIs404(): void
    {
        $w = $this->ownRecord('qa_pid_int');
        $this->client->request(
            'GET',
            sprintf(
                '/cms-api/v1/lists/%d/records/%d/history?page_id=%d',
                $w['list']->getId(),
                $w['internalId'],
                $w['page']->getId(),
            ),
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $w['token']],
        );

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
    }

    public function testHistoryCarriesNoInternalIds(): void
    {
        $w = $this->ownRecord('qa_pid_keys');
        $uri = sprintf(
            '/cms-api/v1/lists/%d/records/%s/history?page_id=%d',
            $w['list']->getId(),
            $w['publicId'],
            $w['page']->getId(),
        );
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $uri, null, $w['token']));
        $items = $data['items'] ?? null;
        self::assertIsArray($items);
        self::assertNotSame([], $items);
        $item = $items[0];
        self::assertIsArray($item);
        self::assertSame(
            ['version', 'created_at', 'operation', 'source', 'actor_kind', 'actor', 'impersonated_by', 'restored_from_version', 'changed_fields', 'is_checkpoint', 'content_ref', 'page_ref'],
            array_keys($item),
        );
        self::assertIsArray($item['actor']);
        self::assertSame(['name', 'is_self'], array_keys($item['actor']));
        self::assertTrue($item['actor']['is_self']);
        self::assertNull($item['impersonated_by']);
        self::assertArrayNotHasKey('job_id', $item);
        self::assertArrayNotHasKey('membership_ref', $item);
    }

    /**
     * @return array{page: \App\Entity\Page, list: \App\Entity\Section, token: string, publicId: string, internalId: int}
     */
    private function ownRecord(string $prefix): array
    {
        [$page, $list] = $this->declaredList(
            $prefix,
            ['title' => ['style' => 'text-input']],
            ['show_history' => '1'],
            false,
        );
        $token = $this->loginAsQaUser();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            '/cms-api/v1/forms/submit',
            [
                'page_id' => (int) $page->getId(),
                'section_id' => (int) $list->getId(),
                'form_data' => ['title' => 'mine'],
            ],
            $token,
        ));
        $publicId = $created['record_id'] ?? null;
        self::assertIsString($publicId);
        self::assertTrue(PublicId::isValid($publicId));
        $internalId = self::coerceInt($this->db->fetchOne('SELECT id FROM data_rows WHERE public_id = :p', ['p' => $publicId]));
        self::assertGreaterThan(0, $internalId);

        return [
            'page' => $page,
            'list' => $list,
            'token' => $token,
            'publicId' => $publicId,
            'internalId' => $internalId,
        ];
    }
}

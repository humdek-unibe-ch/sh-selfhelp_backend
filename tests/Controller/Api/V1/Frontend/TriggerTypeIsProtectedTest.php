<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\DataRow;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A client cannot choose the record trigger (F426): the form endpoint pins
 * `finished` on the write context, and a body that still names `trigger_type`
 * is `400 protected_field`.
 */
final class TriggerTypeIsProtectedTest extends QaWebTestCase
{
    private const SUBMIT = '/cms-api/v1/forms/submit';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    public function testBodyTriggerIs400(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_trigger_protected', openAccess: true);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'nope', 'trigger_type' => 'updated'],
        ]);

        $this->assertEnvelope400($envelope);
        self::assertSame('protected_field', $envelope['error'] ?? null);
    }

    public function testSubmitStoresFinished(): void
    {
        [$page, $section] = $this->pages->createFormPage('qa_form_trigger_finished', openAccess: true);

        $envelope = $this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $section->getId(),
            'form_data' => ['qa_answer' => 'ok'],
        ]);
        $data = $this->assertEnvelopeSuccess($envelope);
        $publicId = $this->publicRecordId($data['record_id'] ?? null);

        $row = $this->em->getRepository(DataRow::class)->findOneBy(['publicId' => $publicId]);
        self::assertInstanceOf(DataRow::class, $row);

        $code = $this->service(Connection::class)->fetchOne(
            'SELECT l.lookup_code FROM data_rows r JOIN lookups l ON l.id = r.id_action_trigger_types WHERE r.id = :id',
            ['id' => $row->getId()],
        );
        self::assertSame(LookupService::ACTION_TRIGGER_TYPES_FINISHED, $code);
        self::assertSame(Response::HTTP_OK, $envelope['status'] ?? null);
    }
}

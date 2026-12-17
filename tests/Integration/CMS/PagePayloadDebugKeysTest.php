<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Entity\Group;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * F11 / F102: `condition`, `condition_debug`, `data_config` and `retrieved_data`
 * reach a client only when the section has `debug` on.
 */
final class PagePayloadDebugKeysTest extends QaWebTestCase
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

    public function testConditionAndDataConfigReachOnlyADebugSection(): void
    {
        [$formPage, $formSection] = $this->pages->createFormPage('qa_payload_keys_form', openAccess: true);
        $envelope = $this->jsonRequest('POST', '/cms-api/v1/forms/submit', [
            'page_id' => (int) $formPage->getId(),
            'section_id' => (int) $formSection->getId(),
            'form_data' => ['qa_answer' => 'payload-keys'],
        ]);
        $publicId = $this->assertEnvelopeSuccess($envelope)['record_id'] ?? null;
        self::assertIsString($publicId);
        $firstRow = $this->em->getRepository(DataRow::class)->findOneBy(['publicId' => $publicId]);
        self::assertInstanceOf(DataRow::class, $firstRow);
        $dataTable = $firstRow->getDataTable();
        self::assertInstanceOf(DataTable::class, $dataTable);
        $tableName = (string) $dataTable->getName();

        $page = $this->pages->createPage('qa_payload_keys', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup(), affectedUserIds: []);

        $plain = $this->pages->createSection('qa_payload_keys_plain', 'text');
        $debug = $this->pages->createSection('qa_payload_keys_debug', 'text');
        $this->pages->linkSectionToPage($page, $plain, 10);
        $this->pages->linkSectionToPage($page, $debug, 20);

        $dataConfig = json_encode([
            ['scope' => 'rows', 'table' => $tableName, 'retrieve' => 'all', 'current_user' => false, 'limit' => 10, 'sort' => [['column' => 'record_id', 'direction' => 'asc']]],
        ], JSON_THROW_ON_ERROR);
        $condition = '{"==":[1,1]}';

        $this->pages->setSectionField($plain, 'condition', $condition);
        $this->pages->setSectionField($plain, 'data_config', $dataConfig);
        $this->pages->setSectionField($plain, 'text', 'plain', 1);

        $this->pages->setSectionField($debug, 'condition', $condition);
        $this->pages->setSectionField($debug, 'data_config', $dataConfig);
        $this->pages->setSectionField($debug, 'debug', '1');
        $this->pages->setSectionField($debug, 'text', 'debug', 1);

        $this->em->flush();
        $this->pages->invalidatePageScopedCaches();

        $data = $this->assertEnvelopeSuccess(
            $this->jsonRequest(
                'GET',
                '/cms-api/v1/pages/by-keyword/qa_payload_keys?preview=true',
                null,
                $this->loginAsQaAdmin(),
            ),
        );

        $sections = $this->sectionsFromPayload($data);
        self::assertCount(2, $sections, 'Both sections pass their condition and must appear.');

        $first = $sections[0];
        foreach (['retrieved_data', 'condition', 'condition_debug', 'data_config'] as $key) {
            self::assertArrayNotHasKey($key, $first, 'A section without debug must not carry ' . $key);
        }

        $second = $sections[1];
        self::assertTrue(
            is_array($second['condition_debug'] ?? null) && ($second['condition_debug']['result'] ?? null) === true,
            'A debug section must carry condition_debug.result = true',
        );
        self::assertArrayHasKey('data_config', $second, 'A debug section must carry data_config');
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function sectionsFromPayload(array $data): array
    {
        $raw = null;
        if (is_array($data['page'] ?? null) && is_array($data['page']['sections'] ?? null)) {
            $raw = $data['page']['sections'];
        } elseif (is_array($data['sections'] ?? null)) {
            $raw = $data['sections'];
        }

        if (!is_array($raw)) {
            return [];
        }

        $sections = [];
        foreach ($raw as $section) {
            if (!is_array($section)) {
                continue;
            }
            $normalized = [];
            foreach ($section as $key => $value) {
                $normalized[(string) $key] = $value;
            }
            $sections[] = $normalized;
        }

        return $sections;
    }

    private function subjectGroup(): Group
    {
        $group = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $group, 'QA baseline subject group missing. Run: composer test:reset-db');

        return $group;
    }
}

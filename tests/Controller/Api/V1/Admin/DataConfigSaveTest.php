<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\Field;
use App\Entity\Page;
use App\Entity\Section;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\BundleEnvelope;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Saving or importing a section refuses a data_config that is not the
 * structured shape of 3h.2.
 */
final class DataConfigSaveTest extends QaWebTestCase
{
    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    public function testStringFilterIsRefused(): void
    {
        $this->assertSaveRefused(
            'qa_dc_save_filter',
            [['scope' => 'rows', 'table' => 1, 'retrieve' => 'all', 'limit' => 10, 'sort' => [['column' => 'record_id', 'direction' => 'asc']], 'filter' => 'AND record_id = 1']],
            'data_config_filter_text',
            '[0].filter',
        );
    }

    public function testMissingLimitIsRefused(): void
    {
        $this->assertSaveRefused(
            'qa_dc_save_limit',
            [['scope' => 'rows', 'table' => 1, 'retrieve' => 'all', 'sort' => [['column' => 'record_id', 'direction' => 'asc']]]],
            'data_config_limit_required',
            '[0].limit',
        );
    }

    public function testMissingSortIsRefused(): void
    {
        $this->assertSaveRefused(
            'qa_dc_save_sort',
            [['scope' => 'rows', 'table' => 1, 'retrieve' => 'all', 'limit' => 10]],
            'data_config_sort_required',
            '[0].sort',
        );
    }

    public function testLimitAbove1000IsRefused(): void
    {
        $this->assertSaveRefused(
            'qa_dc_save_limit_high',
            [['scope' => 'rows', 'table' => 1, 'retrieve' => 'all', 'limit' => 1001, 'sort' => [['column' => 'record_id', 'direction' => 'asc']]]],
            'data_config_limit',
            '[0].limit',
        );
    }

    public function testImportListsTheProblems(): void
    {
        $admin = $this->loginAsQaAdmin();
        [$page] = $this->sectionPage('qa_dc_import');

        $envelope = $this->jsonRequest(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/sections/import', $page->getId()),
            [
                'format' => BundleEnvelope::FORMAT_SECTION,
                'version' => BundleEnvelope::VERSION,
                'position' => 0,
                'sections' => [[
                    'section_name' => 'qa_dc_import_node',
                    'style_name' => 'text',
                    'properties' => [
                        'data_config' => [
                            ['scope' => 'rows', 'table' => 1, 'retrieve' => 'all', 'limit' => 10, 'sort' => [['column' => 'record_id', 'direction' => 'asc']], 'filter' => 'AND 1=1'],
                            ['scope' => 'rows', 'table' => 1, 'retrieve' => 'all'],
                        ],
                    ],
                ]],
            ],
            $admin,
        );

        $this->assertEnvelopeError($envelope, 422);
        self::assertSame('import_validation_failed', $envelope['error'] ?? null);
        $errors = is_array($envelope['data'] ?? null) ? ($envelope['data']['errors'] ?? null) : null;
        self::assertIsArray($errors);
        $codes = [];
        foreach ($errors as $error) {
            if (is_array($error) && is_string($error['code'] ?? null)) {
                $codes[] = $error['code'];
            }
        }
        self::assertContains('data_config_filter_text', $codes);
        self::assertContains('data_config_limit_required', $codes);
        self::assertContains('data_config_sort_required', $codes);
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function assertSaveRefused(string $keyword, array $entries, string $code, string $path): void
    {
        $admin = $this->loginAsQaAdmin();
        [$page, $section] = $this->sectionPage($keyword);
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => 'data_config']);
        self::assertInstanceOf(Field::class, $field);

        $envelope = $this->jsonRequest(
            'PUT',
            sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $page->getId(), $section->getId()),
            [
                'contentFields' => [],
                'propertyFields' => [[
                    'fieldId' => (int) $field->getId(),
                    'value' => (string) json_encode($entries),
                ]],
            ],
            $admin,
        );

        $this->assertEnvelope400($envelope);
        self::assertSame($code, $envelope['error'] ?? null);
        $meta = is_array($envelope['meta'] ?? null) ? $envelope['meta'] : [];
        self::assertSame($path, $meta['path'] ?? null);
    }

    /**
     * @return array{0: Page, 1: Section}
     */
    private function sectionPage(string $keyword): array
    {
        $page = $this->pages->createPage($keyword, openAccess: true);
        $section = $this->pages->createSection($keyword . '_text', 'text');
        $this->pages->linkSectionToPage($page, $section, 10);

        return [$page, $section];
    }
}

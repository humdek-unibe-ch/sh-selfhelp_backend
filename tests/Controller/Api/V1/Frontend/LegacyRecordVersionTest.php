<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Group;
use App\Entity\Page;
use App\Entity\Section;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * A record form offers the version of its prefilled record; a stale save is refused.
 * (Versions on entry-form-list / data-view are covered by the form-list suite.)
 */
#[PhpUnitGroup('form-list')]
final class LegacyRecordVersionTest extends QaWebTestCase
{
    private const SUBMIT = '/cms-api/v1/forms/submit';
    private const UPDATE = '/cms-api/v1/forms/update';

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

    public function testTheRecordFormOffersTheVersionOfItsRecordAndAStaleSaveIsRefused(): void
    {
        [$page, $form] = $this->pages->createFormPage('qa_lrv_form', openAccess: false);
        $this->grantSubject($page);
        $token = $this->loginAsQaUser();
        $recordId = $this->submit($token, $page, $form, 'first');

        $offered = $this->prefillRows($page, $form, $token);
        self::assertNotSame([], $offered, 'The page prefills the record of the signed-in person.');
        foreach ($offered as $row) {
            self::assertSame($this->publicIdOfRecord($recordId), $row['record_id'] ?? null);
            self::assertArrayNotHasKey('public_id', $row);
            self::assertArrayNotHasKey('owner_public_id', $row);
            self::assertIsString($row['id_users'] ?? null);
            self::assertSame(1, $row['_version'] ?? null, 'Every prefilled row carries the version the record has now.');
        }

        $saved = $this->assertEnvelopeSuccess($this->update($token, $page, $form, $recordId, 'second', 1));
        self::assertSame(2, $saved['version'] ?? null);

        foreach ($this->prefillRows($page, $form, $token) as $row) {
            self::assertSame('second', $row['qa_answer'] ?? null, 'The reloaded page prefills the saved value.');
            self::assertSame(2, $row['_version'] ?? null, 'The reloaded page offers the version of the saved record.');
        }

        $stale = $this->update($token, $page, $form, $recordId, 'lost edit', 1);
        self::assertSame(409, $stale['status'] ?? null, 'The tab that still shows version 1 is refused.');
        self::assertSame('second', $this->cellValue($recordId));
    }

    private function grantSubject(Page $page): void
    {
        $subject = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $subject);
        $this->pages->grantGroupAcl($page, $subject);
    }

    /**
     * @return array<string, mixed>
     */
    private function pagePayload(Page $page, string $token): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/pages/by-keyword/' . $page->getKeyword(), null, $token));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function prefillRows(Page $page, Section $form, string $token): array
    {
        $sections = $this->sectionsByStyle($this->at($this->pagePayload($page, $token), 'page')['sections'] ?? [], 'form-record');
        foreach ($sections as $section) {
            if (self::coerceInt($section['id'] ?? null) === (int) $form->getId()) {
                return $this->rows($section['section_data'] ?? []);
            }
        }
        self::fail('The record form is on the page.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(mixed $value): array
    {
        $rows = [];
        foreach (is_array($value) ? $value : [] as $row) {
            if (is_array($row)) {
                $keyed = [];
                foreach ($row as $key => $cell) {
                    $keyed[(string) $key] = $cell;
                }
                $rows[] = $keyed;
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function at(mixed $value, string $key): array
    {
        self::assertIsArray($value);
        $found = $value[$key] ?? null;
        self::assertIsArray($found, 'Missing "' . $key . '" in the payload.');
        $keyed = [];
        foreach ($found as $name => $item) {
            $keyed[(string) $name] = $item;
        }

        return $keyed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sectionsByStyle(mixed $sections, string $styleName): array
    {
        $found = [];
        foreach (is_array($sections) ? $sections : [] as $section) {
            if (!is_array($section)) {
                continue;
            }
            $keyed = [];
            foreach ($section as $key => $value) {
                $keyed[(string) $key] = $value;
            }
            if (($keyed['style_name'] ?? null) === $styleName) {
                $found[] = $keyed;
            }
            array_push($found, ...$this->sectionsByStyle($keyed['children'] ?? [], $styleName));
        }

        return $found;
    }

    private function submit(string $token, Page $page, Section $form, string $value): int
    {
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::SUBMIT, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $form->getId(),
            'form_data' => ['qa_answer' => $value],
        ], $token));

        return $this->internalRecordId($this->publicRecordId($created['record_id'] ?? null));
    }

    /**
     * @return array<string, mixed>
     */
    private function update(string $token, Page $page, Section $form, int $recordId, string $value, int $expectedVersion): array
    {
        return $this->jsonRequest('PUT', self::UPDATE, [
            'page_id' => (int) $page->getId(),
            'section_id' => (int) $form->getId(),
            'form_data' => ['qa_answer' => $value],
            'update_based_on' => ['record_id' => $this->recordToken($recordId)],
            'expected_version' => $expectedVersion,
        ], $token);
    }

    private function cellValue(int $recordId): ?string
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT c.value FROM data_cells c JOIN data_cols col ON col.id = c.id_data_cols WHERE c.id_data_rows = :row AND col.field_key = :key AND c.id_languages IS NULL',
            ['row' => $recordId, 'key' => 'qa_answer'],
        );

        return $value === false ? null : self::coerceString($value);
    }
}

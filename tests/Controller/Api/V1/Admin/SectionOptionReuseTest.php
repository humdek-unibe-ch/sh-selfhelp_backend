<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\Field;
use App\Entity\Section;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\DataGridFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Item identity of an option catalogue (text store, 3.2): an option `value` is the code participant records hold and
 * names one answer for as long as it exists. A save that adds a value the records of the input already hold is not
 * refused; its answer names the value (`reused_values`) so the editor can tell the author that old answers with this
 * code will read as the new option.
 */
#[Group('text-store')]
final class SectionOptionReuseTest extends QaWebTestCase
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

    public function testASaveThatAddsAValueRecordsAlreadyHoldNamesItAndStillStoresTheOptions(): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->pages->createPage('qa_ov_route', true);
        $select = $this->pages->createSection('qa_ov_route_select', 'select');
        $this->pages->linkSectionToPage($page, $select, 10);
        $this->pages->setSectionField($select, 'options', '[{"value":"a"}]');

        $column = 'section_' . $select->getId();
        $grid = new DataGridFactory($this->em->getConnection());
        $table = $grid->table('qa_ov_route_form', [$column => 'text']);
        $grid->row($table, null, [$column => 'old']);
        $grid->row($table, null, [$column => 'x,old2']);
        $grid->row($table, null, [$column => 'gone'], null, 'deleted');

        // Added: old (the whole answer of a record), old2 (one answer of a multi-select), gone (only a deleted record
        // holds it), OLD (another case: another answer), new (no record). `a` is not added.
        $answer = $this->saveOptions($page->getId(), $select, ['a', 'old', 'old2', 'gone', 'OLD', 'new'], $admin);

        self::assertSame(
            [['field' => 'options', 'values' => ['old', 'old2']]],
            $answer['reused_values'] ?? null,
            'The values records hold are named; a deleted record, another case and an unused value are not.',
        );
        self::assertSame(
            ['a', 'old', 'old2', 'gone', 'OLD', 'new'],
            $this->storedValues($page->getId(), $select, $admin),
            'The save is not refused: the options are stored.',
        );

        $again = $this->saveOptions($page->getId(), $select, ['a', 'old', 'old2', 'gone', 'OLD', 'new'], $admin);
        self::assertArrayNotHasKey('reused_values', $again, 'Nothing is added by the same list: nothing to tell.');
    }

    public function testASaveThatAddsOnlyValuesNoRecordHoldsHasNoReusedValues(): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->pages->createPage('qa_ov_none', true);
        $select = $this->pages->createSection('qa_ov_none_select', 'select');
        $this->pages->linkSectionToPage($page, $select, 10);
        $this->pages->setSectionField($select, 'options', '[{"value":"a"}]');

        $answer = $this->saveOptions($page->getId(), $select, ['a', 'b'], $admin);

        self::assertArrayNotHasKey('reused_values', $answer);
    }

    /**
     * @param list<string> $values
     *
     * @return array<string, mixed> the `data` of the answer
     */
    private function saveOptions(?int $pageId, Section $section, array $values, string $token): array
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => 'options']);
        self::assertInstanceOf(Field::class, $field);
        $json = json_encode(array_map(static fn (string $value): array => ['value' => $value], $values), JSON_THROW_ON_ERROR);

        return $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $section->getId()),
            ['contentFields' => [], 'propertyFields' => [['fieldId' => (int) $field->getId(), 'value' => $json]]],
            $token,
        ));
    }

    /**
     * @return list<string> the values of the stored options, in order
     */
    private function storedValues(?int $pageId, Section $section, string $token): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $pageId, $section->getId()),
            null,
            $token,
        ));
        foreach (self::asList($data['fields'] ?? null) as $field) {
            $field = self::asArray($field);
            if (($field['name'] ?? null) === 'options') {
                return array_map(
                    static fn (mixed $item): string => self::coerceString(self::asArray($item)['value'] ?? null),
                    self::asList(json_decode(self::asString($field['value'] ?? null), true)),
                );
            }
        }
        self::fail('The section answer has no options field.');
    }
}

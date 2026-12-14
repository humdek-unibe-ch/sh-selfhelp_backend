<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\Style;
use App\Service\CMS\Common\StyleNames;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two "add an existing section" routes take one request shape: the batch
 * `{sections: [{sectionId, position?, oldParentSectionId?, oldParentPageId?}]}`
 * (1 to 20 items) and always answer the array of results. A single-section body
 * and the old `childSectionId` spelling are refused by the request schema with 400.
 *
 * - `PUT /admin/pages/{page_id}/sections`
 * - `PUT /admin/pages/{page_id}/sections/{parent_section_id}/sections`
 *
 * Task 2026-12-04-sh1-leftovers, P2 acceptance A2. Every row is `qa_`-prefixed and
 * rolled back by the DAMA transaction.
 */
#[Group('admin')]
final class AdminAddSectionBatchTest extends QaWebTestCase
{
    private const PAGES = '/cms-api/v1/admin/pages';

    public function testAddingToAPageTakesTheBatchAndAnswersTheArray(): void
    {
        $admin = $this->loginAsQaAdmin();
        $source = $this->createPage('qa_addsec_page_source', $admin);
        $target = $this->createPage('qa_addsec_page_target', $admin);
        $first = $this->createSection($source, 10, 'qa_addsec_first', $admin, StyleNames::STYLE_REF_CONTAINER);
        $second = $this->createSection($source, 20, 'qa_addsec_second', $admin, StyleNames::STYLE_REF_CONTAINER);

        $envelope = $this->jsonRequest('PUT', self::PAGES . '/' . $target . '/sections', [
            'sections' => [
                ['sectionId' => $first, 'position' => 0],
                ['sectionId' => $second, 'position' => 10],
            ],
        ], $admin);
        $this->assertEnvelopeSuccess($envelope);

        $results = $envelope['data'] ?? null;
        self::assertIsArray($results);
        self::assertTrue(array_is_list($results), 'The answer is the array of results, not an object.');
        self::assertCount(2, $results, 'One result per input section, in the same order.');
        foreach ($results as $result) {
            self::assertArrayHasKey('id', $this->asArray($result));
        }
        self::assertSame([0, 10], array_map(fn ($r): mixed => $this->asArray($r)['position'] ?? null, $results));
    }

    public function testAddingOneSectionToAPageStillAnswersAnArrayOfOne(): void
    {
        $admin = $this->loginAsQaAdmin();
        $source = $this->createPage('qa_addsec_one_source', $admin);
        $target = $this->createPage('qa_addsec_one_target', $admin);
        $section = $this->createSection($source, 10, 'qa_addsec_one', $admin, StyleNames::STYLE_REF_CONTAINER);

        $envelope = $this->jsonRequest('PUT', self::PAGES . '/' . $target . '/sections', [
            'sections' => [['sectionId' => $section]],
        ], $admin);
        $this->assertEnvelopeSuccess($envelope);

        $results = $envelope['data'] ?? null;
        self::assertIsArray($results);
        self::assertTrue(array_is_list($results));
        self::assertCount(1, $results);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedPageBodies(): iterable
    {
        yield 'a single section (the removed shape)' => [['sectionId' => 1, 'position' => 0]];
        yield 'a single section with the old parent' => [['sectionId' => 1, 'oldParentPageId' => 1]];
        yield 'the old childSectionId spelling' => [['childSectionId' => 1]];
        yield 'an empty body' => [[]];
        yield 'an empty batch' => [['sections' => []]];
        yield 'an item with the old childSectionId spelling' => [['sections' => [['childSectionId' => 1]]]];
        yield 'an item without a section' => [['sections' => [['position' => 0]]]];
        yield 'a batch next to a single section' => [['sectionId' => 1, 'sections' => [['sectionId' => 1]]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedPageBodies')]
    public function testAddingToAPageRefusesEveryOtherShapeWithBadRequest(array $body): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->createPage('qa_addsec_refused_page', $admin);

        $this->assertEnvelope400($this->jsonRequest('PUT', self::PAGES . '/' . $page . '/sections', $body, $admin));
    }

    public function testAddingToAPageRefusesMoreThanTwentySections(): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->createPage('qa_addsec_too_many_page', $admin);
        $sections = array_fill(0, 21, ['sectionId' => 1]);

        $this->assertEnvelope400($this->jsonRequest('PUT', self::PAGES . '/' . $page . '/sections', ['sections' => $sections], $admin));
    }

    public function testAddingToASectionTakesTheBatchAndAnswersTheArray(): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->createPage('qa_addsec_parent_page', $admin);
        $other = $this->createPage('qa_addsec_child_page', $admin);
        $parent = $this->createSection($page, 10, 'qa_addsec_parent', $admin);
        $first = $this->createSection($other, 10, 'qa_addsec_child_first', $admin, StyleNames::STYLE_REF_CONTAINER);
        $second = $this->createSection($other, 20, 'qa_addsec_child_second', $admin, StyleNames::STYLE_REF_CONTAINER);

        $envelope = $this->jsonRequest('PUT', self::PAGES . '/' . $page . '/sections/' . $parent . '/sections', [
            'sections' => [
                ['sectionId' => $first, 'position' => 0],
                ['sectionId' => $second, 'position' => 10],
            ],
        ], $admin);
        $this->assertEnvelopeSuccess($envelope);

        $results = $envelope['data'] ?? null;
        self::assertIsArray($results);
        self::assertTrue(array_is_list($results), 'The answer is the array of results, not an object.');
        self::assertCount(2, $results, 'One result per input section, in the same order.');
        self::assertSame([0, 10], array_map(fn ($r): mixed => $this->asArray($r)['position'] ?? null, $results));
    }

    public function testMovingASectionBetweenParentsNamesTheOldParentInTheBatchItem(): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->createPage('qa_addsec_move_page', $admin);
        $oldParent = $this->createSection($page, 10, 'qa_addsec_old_parent', $admin);
        $newParent = $this->createSection($page, 20, 'qa_addsec_new_parent', $admin);
        $child = $this->createChild($page, $oldParent, 'qa_addsec_moving_child', $admin);

        $envelope = $this->jsonRequest('PUT', self::PAGES . '/' . $page . '/sections/' . $newParent . '/sections', [
            'sections' => [['sectionId' => $child, 'oldParentSectionId' => $oldParent, 'position' => 0]],
        ], $admin);
        $this->assertEnvelopeSuccess($envelope);
        self::assertCount(1, $this->asList($envelope['data'] ?? null));

        self::assertNotContains($child, $this->childIds($page, $oldParent, $admin), 'The old link is gone.');
        self::assertContains($child, $this->childIds($page, $newParent, $admin), 'The child sits under its new parent.');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedSectionBodies(): iterable
    {
        yield 'a single section by sectionId' => [['sectionId' => 1, 'position' => 0]];
        yield 'a single section by childSectionId (the removed shape)' => [['childSectionId' => 1, 'position' => 0]];
        yield 'a single section with the old parent' => [['childSectionId' => 1, 'oldParentSectionId' => 1]];
        yield 'an empty body' => [[]];
        yield 'an empty batch' => [['sections' => []]];
        yield 'an item with the old childSectionId spelling' => [['sections' => [['childSectionId' => 1]]]];
        yield 'an item without a section' => [['sections' => [['position' => 0]]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('refusedSectionBodies')]
    public function testAddingToASectionRefusesEveryOtherShapeWithBadRequest(array $body): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->createPage('qa_addsec_refused_section', $admin);
        $parent = $this->createSection($page, 10, 'qa_addsec_refused_parent', $admin);

        $this->assertEnvelope400($this->jsonRequest('PUT', self::PAGES . '/' . $page . '/sections/' . $parent . '/sections', $body, $admin));
    }

    public function testAddingToASectionRefusesMoreThanTwentySections(): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->createPage('qa_addsec_too_many_section', $admin);
        $parent = $this->createSection($page, 10, 'qa_addsec_too_many_parent', $admin);
        $sections = array_fill(0, 21, ['sectionId' => 1]);

        $this->assertEnvelope400($this->jsonRequest('PUT', self::PAGES . '/' . $page . '/sections/' . $parent . '/sections', ['sections' => $sections], $admin));
    }

    public function testAnUnknownSectionInABatchIsStillNotFound(): void
    {
        $admin = $this->loginAsQaAdmin();
        $page = $this->createPage('qa_addsec_missing_page', $admin);
        $parent = $this->createSection($page, 10, 'qa_addsec_missing_parent', $admin);

        $this->assertEnvelope404($this->jsonRequest('PUT', self::PAGES . '/' . $page . '/sections/' . $parent . '/sections', [
            'sections' => [['sectionId' => 2147483000]],
        ], $admin));
    }

    private function createPage(string $keyword, string $token): int
    {
        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', self::PAGES, [
                'keyword' => $keyword,
                'pageAccessTypeCode' => 'web',
                'url' => '/' . $keyword,
            ], $token),
            Response::HTTP_CREATED,
        );
        $pageId = self::asInt($created['id'] ?? null);
        self::assertGreaterThan(0, $pageId);

        return $pageId;
    }

    /**
     * Only a ref container (or a section inside one) may sit in a second place: the sections these tests add to
     * another page or section are ref containers.
     */
    private function createSection(int $pageId, int $position, string $name, string $token, string $style = 'container'): int
    {
        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', self::PAGES . '/' . $pageId . '/sections/create', [
                'styleId' => $this->styleId($style),
                'position' => $position,
                'name' => $name,
            ], $token),
            Response::HTTP_CREATED,
        );
        $id = self::asInt($created['id'] ?? null);
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function createChild(int $pageId, int $parentId, string $name, string $token): int
    {
        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', self::PAGES . '/' . $pageId . '/sections/' . $parentId . '/sections/create', [
                'styleId' => $this->styleId('text'),
                'position' => 0,
                'name' => $name,
            ], $token),
            Response::HTTP_CREATED,
        );
        $id = self::asInt($created['id'] ?? null);
        self::assertGreaterThan(0, $id);

        return $id;
    }

    /**
     * The ids of the children of one top-level section of a page, from the admin tree.
     *
     * @return list<int>
     */
    private function childIds(int $pageId, int $sectionId, string $token): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::PAGES . '/' . $pageId . '/sections', null, $token));
        foreach ($this->asList($data['sections'] ?? null) as $section) {
            $node = $this->asArray($section);
            if (self::asInt($node['id'] ?? null) !== $sectionId) {
                continue;
            }
            $ids = [];
            foreach ($this->asList($node['children'] ?? []) as $child) {
                $ids[] = self::asInt($this->asArray($child)['id'] ?? null);
            }

            return $ids;
        }
        self::fail(sprintf('Section %d is not in the page tree.', $sectionId));
    }

    private function styleId(string $name): int
    {
        $style = $this->service(EntityManagerInterface::class)->getRepository(Style::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Style::class, $style, sprintf('Seeded style "%s" must exist.', $name));

        return (int) $style->getId();
    }
}

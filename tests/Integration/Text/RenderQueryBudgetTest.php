<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Field;
use App\Entity\Language;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * The cost of rendering a page in `texts` queries (P2-A6, rules 11.1 and 11.2): a page with 50 sections, 10 selects of 20
 * options and a form list with 10 columns is rendered with the `texts` queries of a page with 5 sections, 2 selects of 3
 * options and a list of 3 columns. The number of queries does not follow the number of sections, of options or of
 * columns.
 *
 * A render is two requests of the visitor: the page and the state of its list. Each is measured three times, as rule 11.2
 * asks: the first request (cold: the page caches are dropped), the same again (warm) and one after a write (a label
 * changed). A page is served the published version, or its draft when it was never published (and to an editor who
 * previews it): both are measured.
 *
 * The measure is the `texts` statements the Symfony profiler records for the request (`FROM texts`, `JOIN texts`). The
 * profiler is the one the request-count tests use (`AdminUserTimelineQueryCountTest`); the first request of a kernel also
 * carries the queries of the setup that ran before it in the same process, so a throwaway request comes first.
 */
#[Group('integration')]
final class RenderQueryBudgetTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    /** @var array{sections: int, selects: int, options: int, columns: int} */
    private const SMALL = ['sections' => 5, 'selects' => 2, 'options' => 3, 'columns' => 3];
    /** @var array{sections: int, selects: int, options: int, columns: int} */
    private const LARGE = ['sections' => 50, 'selects' => 10, 'options' => 20, 'columns' => 10];

    /**
     * The `texts` queries one request of the render may need, whatever the size of the page (measured on 2026-12-09, cold: the
     * published page 1 and its list 0; the draft of a page 4 and its list 1).
     */
    private const TEXT_QUERY_BUDGET = 5;

    private const NEW_LABEL = 'Zweite Wahl, neu benannt';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testThePublishedRenderCostsTheTextQueriesOfAPageOfAFewSections(): void
    {
        $admin = $this->loginAsQaAdmin();
        $small = $this->world('qa_qb_small_pub', self::SMALL);
        $large = $this->world('qa_qb_large_pub', self::LARGE);
        foreach ([$small, $large] as $world) {
            $this->publish($world['page'], $admin);
        }
        $user = $this->loginAsQaUser();

        $this->assertEqualCost($small, $large, $user, 'published page');

        // A label changed and published again: the render shows it, at the same cost
        $this->assertEqualCostAfterAWrite($small, $large, $user, $admin, publish: true, what: 'published page');
    }

    public function testTheRenderOfADraftCostsTheTextQueriesOfAPageOfAFewSections(): void
    {
        $admin = $this->loginAsQaAdmin();
        $small = $this->world('qa_qb_small_draft', self::SMALL);
        $large = $this->world('qa_qb_large_draft', self::LARGE);
        $user = $this->loginAsQaUser();

        $this->assertEqualCost($small, $large, $user, 'page that was never published');

        // A label changed: the draft shows it at once, at the same cost
        $this->assertEqualCostAfterAWrite($small, $large, $user, $admin, publish: false, what: 'page that was never published');
    }

    // -- the measure -----------------------------------------------------------------------------------------------------

    /**
     * Cold and warm requests on both sizes cost the same `texts` queries, within the budget; the render carries what the
     * page holds (the last section, the last option, a record of the list).
     *
     * @param array{keyword: string, page: int, list: int, german: int, firstSelect: int} $small
     * @param array{keyword: string, page: int, list: int, german: int, firstSelect: int} $large
     */
    private function assertEqualCost(array $small, array $large, string $token, string $what): void
    {
        // A throwaway request: the first request of the kernel carries the queries of the setup
        $this->jsonRequest('GET', '/cms-api/v1/pages/by-keyword/home?language_id=' . $small['german'], null, $token);

        // Each page cold, then the same requests again at once: a cold request of another page drops the caches of this one
        $measured = [];
        foreach (['small' => $small, 'large' => $large] as $size => $world) {
            $measured[$size] = ['cold' => $this->measure($world, $token, cold: true), 'warm' => $this->measure($world, $token, cold: false)];
        }

        $page = json_encode($measured['large']['cold']['page']['envelope'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Text 50', $page, 'The large ' . $what . ' renders its 50th section.');
        self::assertStringContainsString('Option 20', $page, 'The large ' . $what . ' renders the 20th option of its selects.');
        self::assertStringContainsString('Zeile 3 Spalte 10', json_encode($measured['large']['cold']['list']['envelope'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'The list state of the ' . $what . ' carries its records.');

        foreach (['page', 'list'] as $request) {
            foreach (['cold', 'warm'] as $state) {
                $queries = $measured['large'][$state][$request]['texts'];
                self::assertSame(
                    $measured['small'][$state][$request]['texts'],
                    $queries,
                    sprintf('The %s request of the %s (%s) costs the same `texts` queries on a page of 5 sections and on one of 50.', $request, $what, $state),
                );
                self::assertLessThanOrEqual(
                    self::TEXT_QUERY_BUDGET,
                    $queries,
                    sprintf('The %s request of the %s (%s) ran %d `texts` queries.', $request, $what, $state, $queries),
                );
            }
            self::assertLessThanOrEqual(
                $measured['large']['cold'][$request]['texts'],
                $measured['large']['warm'][$request]['texts'],
                sprintf('The %s request of the %s again needs no more queries than the first.', $request, $what),
            );
        }
    }

    /**
     * The third request of rule 11.2: one after a write. Each page is rendered (its caches are filled), a label of one of its
     * selects is changed through the admin API (and the page published again, when it is a published page), and the render
     * is requested without dropping any cache: it shows the new label, so the write invalidated what depends on it, and it
     * costs the same `texts` queries on both sizes, within the budget.
     *
     * @param array{keyword: string, page: int, list: int, german: int, firstSelect: int} $small
     * @param array{keyword: string, page: int, list: int, german: int, firstSelect: int} $large
     */
    private function assertEqualCostAfterAWrite(array $small, array $large, string $token, string $adminToken, bool $publish, string $what): void
    {
        $after = [];
        foreach (['small' => $small, 'large' => $large] as $size => $world) {
            $this->measure($world, $token, cold: true);
            $this->renameOption($world, $adminToken);
            if ($publish) {
                $this->publish($world['page'], $adminToken);
            }
            $after[$size] = $this->measure($world, $token, cold: false);
            self::assertStringContainsString(
                self::NEW_LABEL,
                json_encode($after[$size]['page']['envelope'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                sprintf('The %s of %s sections shows the renamed option without a cache being dropped by hand.', $what, $size),
            );
        }

        foreach (['page', 'list'] as $request) {
            self::assertSame(
                $after['small'][$request]['texts'],
                $after['large'][$request]['texts'],
                sprintf('The %s request of the %s after a write costs the same `texts` queries on both sizes.', $request, $what),
            );
            self::assertLessThanOrEqual(
                self::TEXT_QUERY_BUDGET,
                $after['large'][$request]['texts'],
                sprintf('The %s request of the %s after a write ran %d `texts` queries.', $request, $what, $after['large'][$request]['texts']),
            );
        }
    }

    /**
     * The two requests of a render, with the `texts` queries each ran.
     *
     * @param array{keyword: string, page: int, list: int, german: int, firstSelect: int} $world
     * @return array{page: array{texts: int, envelope: array<string, mixed>}, list: array{texts: int, envelope: array<string, mixed>}}
     */
    private function measure(array $world, string $token, bool $cold): array
    {
        if ($cold) {
            $this->pages->invalidatePageScopedCaches();
        }

        return [
            'page' => $this->request(sprintf('/cms-api/v1/pages/by-keyword/%s?language_id=%d', $world['keyword'], $world['german']), $token),
            'list' => $this->request(sprintf('/cms-api/v1/lists/%d/state?page_id=%d&language_id=%d', $world['list'], $world['page'], $world['german']), $token),
        ];
    }

    /**
     * One request with the profiler on: the answer and the number of `texts` statements it ran.
     *
     * @return array{texts: int, envelope: array<string, mixed>}
     */
    private function request(string $uri, string $token): array
    {
        $this->client->enableProfiler();
        $envelope = $this->jsonRequest('GET', $uri, null, $token);
        $this->assertEnvelopeSuccess($envelope);

        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile, 'The profiler is not available');
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $texts = 0;
        foreach ($collector->getQueries() as $queries) {
            foreach (self::asList($queries) as $query) {
                if (preg_match('/\b(?:FROM|JOIN)\s+`?texts`?\b/i', self::coerceString(self::asArray($query)['sql'] ?? '')) === 1) {
                    ++$texts;
                }
            }
        }

        return ['texts' => $texts, 'envelope' => $envelope];
    }

    // -- the pages -------------------------------------------------------------------------------------------------------

    /**
     * An open page of text sections, selects with options in two languages, and a list with three records.
     *
     * @param array{sections: int, selects: int, options: int, columns: int} $size
     * @return array{keyword: string, page: int, list: int, german: int, firstSelect: int}
     */
    private function world(string $prefix, array $size): array
    {
        $german = $this->pages->lowestLanguageId();
        $english = $this->languageId('en-GB');
        $user = $this->userId('qa.user@selfhelp.test');

        $inputs = [];
        for ($column = 1; $column <= $size['columns']; ++$column) {
            $inputs['col_' . $column] = ['fields' => ['label' => 'Spalte ' . $column]];
        }
        [$page, $list, $tableId, , $keys] = $this->declaredList($prefix, $inputs, [], true);
        for ($row = 1; $row <= 3; ++$row) {
            $cells = [];
            foreach (array_values($keys) as $position => $key) {
                $cells[$key] = sprintf('Zeile %d Spalte %d', $row, $position + 1);
            }
            $this->grid->row($tableId, $user, $cells);
        }

        $position = 20;
        for ($i = 1; $i <= $size['sections']; ++$i) {
            $section = $this->pages->createSection($prefix . '_text_' . $i, 'text');
            $this->pages->linkSectionToPage($page, $section, $position);
            $this->pages->setSectionField($section, 'text', 'Text ' . $i, $german);
            $this->pages->setSectionField($section, 'text', 'Text EN ' . $i, $english);
            $position += 10;
        }
        $firstSelect = 0;
        for ($i = 1; $i <= $size['selects']; ++$i) {
            $select = $this->pages->createSection($prefix . '_select_' . $i, 'select');
            $firstSelect = $firstSelect === 0 ? (int) $select->getId() : $firstSelect;
            $this->pages->linkSectionToPage($page, $select, $position);
            $this->pages->setSectionField($select, 'name', $prefix . '_s' . $i);
            $this->pages->setSectionField($select, 'label', 'Auswahl ' . $i, $german);
            $this->pages->setSectionField($select, 'label', 'Select ' . $i, $english);
            foreach ([$german => 'Option', $english => 'Choice'] as $languageId => $word) {
                $options = [];
                for ($option = 1; $option <= $size['options']; ++$option) {
                    $options[] = ['value' => 'o' . $option, 'label' => $word . ' ' . $option];
                }
                $this->pages->setSectionField($select, 'options', json_encode($options, JSON_THROW_ON_ERROR), $languageId);
            }
            $position += 10;
        }

        return ['keyword' => $prefix, 'page' => (int) $page->getId(), 'list' => (int) $list->getId(), 'german' => $german, 'firstSelect' => $firstSelect];
    }

    /** Publish a page through the admin API, as an editor does. */
    private function publish(int $pageId, string $token): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/versions/publish', $pageId),
            ['version_name' => 'qa_qb_' . uniqid()],
            $token,
        ), 201);
    }

    /**
     * Change the German label of the second option of the first select, through the admin API (the text of an item).
     *
     * @param array{keyword: string, page: int, list: int, german: int, firstSelect: int} $world
     */
    private function renameOption(array $world, string $token): void
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => 'options']);
        self::assertInstanceOf(Field::class, $field);

        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $world['page'], $world['firstSelect']),
            [
                'contentFields' => [],
                'propertyFields' => [],
                'itemTexts' => [['fieldId' => (int) $field->getId(), 'itemId' => 'o2', 'languageId' => $world['german'], 'value' => self::NEW_LABEL]],
            ],
            $token,
        ));
    }

    private function languageId(string $locale): int
    {
        $language = $this->em->getRepository(Language::class)->findOneBy(['locale' => $locale]);
        self::assertInstanceOf(Language::class, $language);

        return (int) $language->getId();
    }
}

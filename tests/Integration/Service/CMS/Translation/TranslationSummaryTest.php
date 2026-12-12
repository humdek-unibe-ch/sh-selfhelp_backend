<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationReader;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The counts at the top of the Translations screen (contract C4): per real language except the default, per kind the
 * caller may read, how many texts there are and how many of them are missing in that language.
 *
 * Pinned behaviour: the counts are exact (a title only in the default language is missing in every other language; a text
 * held by two of three languages is missing in the third only); the default language is the source and is never listed;
 * a page marked deleted is not counted; and the summary says what the entries route lists.
 *
 * The test DB holds other texts, so every count is read as the gain a fixture brings, never as an absolute number.
 */
#[Group('integration')]
final class TranslationSummaryTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    private const MARK = 'qa-tf-sum';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useGermanAsSource();
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    private function reader(): TranslationReader
    {
        return $this->service(TranslationReader::class);
    }

    /** A third real language, next to German (the default) and English; it exists for this test only (rolled back). */
    private function addThirdLanguage(): int
    {
        $this->db()->executeStatement("INSERT INTO languages (locale, language, csv_separator) VALUES ('qa-TF', 'QA third language', ',')");
        // Raw INSERT bypasses LanguageService::clearLanguageCaches; live_language_ids must not stay stale (fix-3).
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_LANGUAGES)
            ->invalidateAllListsInCategory();

        return (int) $this->db()->lastInsertId();
    }

    /**
     * @param array<string, mixed> $summary
     * @return list<int>
     */
    private function listedLanguages(array $summary): array
    {
        $languages = $summary['languages'] ?? null;
        self::assertIsArray($languages);
        $ids = [];
        foreach ($languages as $language) {
            self::assertIsArray($language);
            self::assertIsInt($language['language_id'] ?? null);
            $ids[] = $language['language_id'];
        }

        return $ids;
    }

    /**
     * One figure of the summary: `total` or `missing` of one kind in one language (0 when the kind has no text).
     *
     * @param array<string, mixed> $summary
     */
    private function figure(array $summary, int $languageId, string $kind, string $key): int
    {
        $languages = $summary['languages'] ?? null;
        self::assertIsArray($languages);
        foreach ($languages as $language) {
            if (!is_array($language) || ($language['language_id'] ?? null) !== $languageId) {
                continue;
            }
            $kinds = $language['kinds'] ?? null;
            self::assertIsArray($kinds);
            foreach ($kinds as $row) {
                if (is_array($row) && ($row['kind'] ?? null) === $kind) {
                    $figure = $row[$key] ?? null;
                    self::assertIsInt($figure);

                    return $figure;
                }
            }
        }

        return 0;
    }

    /**
     * What a fixture added to one figure.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function gain(array $before, array $after, int $languageId, string $kind, string $key): int
    {
        return $this->figure($after, $languageId, $kind, $key) - $this->figure($before, $languageId, $kind, $key);
    }

    public function testTheCountsOfAPageWithATitleOnlyInTheDefaultAndATextInTwoOfThreeLanguagesAreExact(): void
    {
        $third = $this->addThirdLanguage();
        $before = $this->reader()->summary();

        // The title exists in German (the default) only. The section text exists in German and in English: two of the
        // three languages hold it.
        $world = $this->pageWorld('qa_tf_sum_exact', 'Titel ' . self::MARK, 'Hallo ' . self::MARK);
        $this->translationPages()->setSectionField($world['section'], 'text', 'Hello ' . self::MARK, self::TARGET);
        $after = $this->reader()->summary();

        self::assertSame(self::SOURCE, $after['default_language_id']);
        $listed = $this->listedLanguages($after);
        self::assertNotContains(self::SOURCE, $listed, 'The default language is the source of every text, not a target.');
        self::assertContains(self::TARGET, $listed);
        self::assertContains($third, $listed);

        // English: one page text (the title, missing) and one section text (held, not missing) more.
        self::assertSame(1, $this->gain($before, $after, self::TARGET, 'page', 'total'));
        self::assertSame(1, $this->gain($before, $after, self::TARGET, 'page', 'missing'));
        self::assertSame(1, $this->gain($before, $after, self::TARGET, 'section', 'total'));
        self::assertSame(0, $this->gain($before, $after, self::TARGET, 'section', 'missing'));
        // The third language: the same two texts, both missing.
        self::assertSame(1, $this->gain($before, $after, $third, 'page', 'total'));
        self::assertSame(1, $this->gain($before, $after, $third, 'page', 'missing'));
        self::assertSame(1, $this->gain($before, $after, $third, 'section', 'total'));
        self::assertSame(1, $this->gain($before, $after, $third, 'section', 'missing'));

        foreach (['action', 'navigation_item', 'record'] as $kind) {
            foreach ([self::TARGET, $third] as $languageId) {
                self::assertSame(0, $this->gain($before, $after, $languageId, $kind, 'total'), "A page adds no $kind text.");
                self::assertSame(0, $this->gain($before, $after, $languageId, $kind, 'missing'));
            }
        }
    }

    public function testAPageMarkedDeletedIsNotCounted(): void
    {
        $before = $this->reader()->summary();
        $world = $this->pageWorld('qa_tf_sum_gone', 'Titel ' . self::MARK, 'Hallo ' . self::MARK);
        $with = $this->reader()->summary();
        self::assertSame(1, $this->gain($before, $with, self::TARGET, 'page', 'total'), 'The live page is counted.');
        self::assertSame(1, $this->gain($before, $with, self::TARGET, 'section', 'total'), 'And the text of its section.');

        $this->db()->executeStatement('UPDATE pages SET deleted_at = UTC_TIMESTAMP() WHERE id = ?', [$world['pageId']]);
        $without = $this->reader()->summary();

        foreach (['page', 'section'] as $kind) {
            self::assertSame(0, $this->gain($before, $without, self::TARGET, $kind, 'total'), 'A page that is marked deleted has no text to translate (' . $kind . ').');
            self::assertSame(0, $this->gain($before, $without, self::TARGET, $kind, 'missing'));
        }
    }

    public function testTheSummaryCountsExactlyWhatTheEntriesList(): void
    {
        $before = $this->reader()->summary();
        $this->pageWorld('qa_tf_sum_all', 'Titel ' . self::MARK, 'Hallo ' . self::MARK);
        $this->menuWorld('Menue ' . self::MARK);
        $this->recordWorld('qa_tf_sum_all', 'Datensatz ' . self::MARK);
        $this->actionWorld('qa_tf_sum_all', 'qarblocksumall0001', 'qarjobsumall00001', 'Betreff ' . self::MARK, 'Text ' . self::MARK);
        $after = $this->reader()->summary();

        foreach ($this->listedLanguages($after) as $languageId) {
            self::assertNotSame(self::SOURCE, $languageId, 'The default language is the source, not a target.');
            foreach (['action', 'navigation_item', 'page', 'record', 'section'] as $kind) {
                self::assertSame(
                    $this->figure($after, $languageId, $kind, 'missing'),
                    $this->reader()->entries($languageId, $kind, 'missing', null, 1, 1)['total'],
                    "Missing in language $languageId, kind $kind: the summary equals the entries.",
                );
                self::assertSame(
                    $this->figure($after, $languageId, $kind, 'total'),
                    $this->reader()->entries($languageId, $kind, 'all', null, 1, 1)['total'],
                    "Total in language $languageId, kind $kind.",
                );
            }
        }

        foreach (['action' => 2, 'navigation_item' => 1, 'page' => 1, 'section' => 1, 'record' => 1] as $kind => $added) {
            self::assertSame($added, $this->gain($before, $after, self::TARGET, $kind, 'missing'), "The new $kind texts are missing in the target.");
            self::assertSame($added, $this->gain($before, $after, self::TARGET, $kind, 'total'), "…and counted in the total of $kind.");
        }
    }
}

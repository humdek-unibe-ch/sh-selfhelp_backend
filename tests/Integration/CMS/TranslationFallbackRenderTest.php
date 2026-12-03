<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\Field;
use App\Entity\Language;
use App\Entity\Page;
use App\Entity\PagesFieldsTranslation;
use App\Entity\Section;
use App\Repository\PageRepository;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Effective\EffectivePage;
use App\Service\CMS\Effective\EffectivePageResolver;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\SavesCmsDefaultLanguageAsAdmin;
use App\Util\TranslationContentHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\HttpFoundation\Response;

/**
 * One fallback rule for the text of a page (contract C1, `TranslationResolver`): the visitor's language, then the
 * effective default language (the CMS setting, else the lowest real language), and nothing else. An empty value counts as
 * missing. The chain is applied when the page is rendered, so the published copy keeps every language as it was written.
 *
 * - P1-A2: the draft and the published page show the effective default's text for a field the visitor's language does not
 *   have, with the CMS setting set and unset. Text of a language that is neither the visitor's nor the default is never shown.
 * - P1-A3: after `default_language_id` changes a published page shows the new default's text without being published again,
 *   and a cached draft is one miss and then hits, because the effective default is part of its cache key.
 * - P1-A4: `EffectivePage::fieldContent()` follows the same chain for a real language and reads the language-independent
 *   row only for the independent language.
 * - A copy published before the chain moved to render time, which carries the default's text baked into the section, still renders.
 * - The chain reads the translation rows of a page with a query that does not follow the number of sections.
 */
#[Group('integration')]
final class TranslationFallbackRenderTest extends QaWebTestCase
{
    use SavesCmsDefaultLanguageAsAdmin;

    private const KEYWORD = 'qa_tfr_page';
    private const SECTION_PREFIX = 'qa_tfr_';

    /** The real languages of the test CMS (id 1 is the language-independent row, never a language). */
    private const GERMAN = 2;
    private const ENGLISH = 3;

    private PageSectionFactory $pages;

    /** @var array<string, int> short section name => section id of the page `buildPage()` made */
    private array $sectionIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );

        self::assertSame(
            [self::GERMAN => 'de-CH', self::ENGLISH => 'en-GB'],
            $em->getConnection()->fetchAllKeyValue('SELECT id, locale FROM languages WHERE id IN (2, 3)'),
            'The test CMS has de-CH as language 2 and en-GB as language 3.',
        );
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    // -- P1-A2 --------------------------------------------------------------------------------------------------------

    /**
     * What a visitor of each language sees, for every combination of version (draft, published) and CMS setting (unset, set).
     * Text a field has in a language that is neither the visitor's nor the effective default's is never shown.
     */
    #[DataProvider('versionsAndSettings')]
    public function testAFieldMissingInTheVisitorsLanguageShowsTheEffectiveDefaultsText(bool $published, ?int $cmsDefault, int $effectiveDefault): void
    {
        $pageId = $this->buildPage();
        if ($published) {
            $this->publish($pageId);
        }
        $this->writeCmsDefaultLanguage($cmsDefault);

        foreach ([self::GERMAN, self::ENGLISH] as $requested) {
            $page = $this->pageOf(self::KEYWORD, $requested);
            $where = sprintf('%s page, default %d, visitor language %d', $published ? 'published' : 'draft', $effectiveDefault, $requested);

            $texts = $this->textsOf($page);
            foreach (self::expectedTexts($effectiveDefault, $requested) as $section => $expected) {
                $this->assertText($expected, $texts[$section] ?? '', sprintf('%s, section "%s"', $where, $section));
            }
            self::assertSame(self::expectedTitle($effectiveDefault, $requested), $page['title'] ?? null, $where . ', title');
            self::assertSame(self::expectedDescription($effectiveDefault, $requested), $page['description'] ?? null, $where . ', description');
        }
    }

    /**
     * @return iterable<string, array{bool, ?int, int}>
     */
    public static function versionsAndSettings(): iterable
    {
        yield 'draft, CMS setting unset' => [false, null, self::GERMAN];
        yield 'draft, CMS setting English' => [false, self::ENGLISH, self::ENGLISH];
        yield 'published, CMS setting unset' => [true, null, self::GERMAN];
        yield 'published, CMS setting English' => [true, self::ENGLISH, self::ENGLISH];
    }

    // -- P1-A3 --------------------------------------------------------------------------------------------------------

    /**
     * The copy of a published page holds every language. Changing the default language changes what visitors see at
     * once, without publishing again, because the chain is applied when the page is rendered.
     */
    public function testAPublishedPageShowsTheNewDefaultsTextAfterTheSettingChangesWithoutPublishingAgain(): void
    {
        $pageId = $this->buildPage();
        $admin = $this->loginAsQaAdmin();
        $this->saveCmsDefaultLanguageAsAdmin(null, $admin);
        $this->publish($pageId);
        $version = $this->publishedVersionOf($pageId);
        self::assertNotNull($version);

        // No setting: the lowest real language, German, is the default. The English-only text is not for a German visitor.
        $this->assertText('', $this->textsOf($this->pageOf(self::KEYWORD, self::GERMAN))['only_en'] ?? '', 'German is the default and has no text here');
        self::assertSame('Only DE', $this->textsOf($this->pageOf(self::KEYWORD, self::ENGLISH))['only_de'] ?? null, 'An English visitor reads the default (German) text');

        $this->saveCmsDefaultLanguageAsAdmin(self::ENGLISH, $admin);

        self::assertSame('Only EN', $this->textsOf($this->pageOf(self::KEYWORD, self::GERMAN))['only_en'] ?? null, 'English is the default now: a German visitor reads its text');
        $this->assertText('', $this->textsOf($this->pageOf(self::KEYWORD, self::ENGLISH))['only_de'] ?? '', 'English is the default and has no text here');
        self::assertSame($version, $this->publishedVersionOf($pageId), 'Nothing was published again.');
    }

    /**
     * A cached draft is one miss, then hits. The effective default is part of the key of what is cached, so a result that
     * was built for the old default is never served for the new one, even when it is still cached.
     */
    public function testADraftIsOneCacheMissThenHitsAndTheEffectiveDefaultIsPartOfItsKey(): void
    {
        $this->buildPage();
        $this->writeCmsDefaultLanguage(null);

        $cold = $this->measuredPage(self::KEYWORD, self::ENGLISH);
        $warm = $this->measuredPage(self::KEYWORD, self::ENGLISH);

        self::assertGreaterThan(0, $cold['sectionTranslationQueries'], 'The first read builds the page from the stored translations.');
        self::assertSame(0, $warm['sectionTranslationQueries'], 'The second read is a cache hit.');
        self::assertLessThan($cold['queries'], $warm['queries']);
        self::assertSame($cold['texts'], $warm['texts']);
        self::assertSame('Only DE', $cold['texts']['only_de'] ?? null, 'German is the default: English visitors read its text.');

        // English becomes the default. Only the preference cache is cleared: the page cached for the old default stays there.
        $this->writeCmsDefaultLanguage(self::ENGLISH, keepResults: true);

        $changed = $this->measuredPage(self::KEYWORD, self::ENGLISH);
        $this->assertText('', $changed['texts']['only_de'] ?? '', 'The result built for German as the default is not served.');
        self::assertGreaterThan(0, $changed['sectionTranslationQueries'], 'The new default is one miss.');

        $hit = $this->measuredPage(self::KEYWORD, self::ENGLISH);
        self::assertSame(0, $hit['sectionTranslationQueries'], 'Then it hits.');
        self::assertSame($changed['texts'], $hit['texts']);
        self::assertLessThan($changed['queries'], $hit['queries']);
    }

    // -- P1-A4 --------------------------------------------------------------------------------------------------------

    /**
     * The stored text of a field in one language, as the editor and the scanners read it. A real language follows the
     * chain (that language, then the effective default; an empty value is missing); the independent language reads the
     * language-independent row only. Another language's text is never read in place of a missing one.
     */
    #[DataProvider('draftAndPublished')]
    public function testFieldContentFollowsTheChainAndNeverReadsAnotherLanguage(bool $published): void
    {
        $pageId = $this->buildPage();
        if ($published) {
            $this->publish($pageId);
        }
        $both = $this->sectionIds['both'];
        $onlyGerman = $this->sectionIds['only_de'];
        $onlyEnglish = $this->sectionIds['only_en'];
        $blankEnglish = $this->sectionIds['blank_en'];

        // German is the default.
        $this->writeCmsDefaultLanguage(null);
        $effective = $this->effectivePage($pageId);
        self::assertSame($published, $effective->isPublished());

        self::assertSame('Both EN', $effective->fieldContent($both, 'text', self::ENGLISH));
        self::assertSame('Both DE', $effective->fieldContent($both, 'text', self::GERMAN));
        self::assertSame('Only DE', $effective->fieldContent($onlyGerman, 'text', self::ENGLISH), 'Missing in English: the default\'s (German) text.');
        self::assertSame('Only EN', $effective->fieldContent($onlyEnglish, 'text', self::ENGLISH));
        self::assertSame('', $effective->fieldContent($onlyEnglish, 'text', self::GERMAN), 'German is the default and has none: not the English text.');
        self::assertSame('Blank DE', $effective->fieldContent($blankEnglish, 'text', self::ENGLISH), 'An empty rich-text wrapper counts as missing.');

        // The independent language reads the independent row only; a translatable field has nothing there.
        self::assertSame('', $effective->fieldContent($both, 'text'), 'Not the first stored language.');
        self::assertSame('', $effective->fieldContent($onlyGerman, 'text', Language::INDEPENDENT_ID));
        self::assertSame('violet', $effective->fieldContent($both, 'color'), 'A property is stored in the independent row.');
        self::assertSame('violet', $effective->fieldContent($both, 'color', Language::INDEPENDENT_ID));
        self::assertSame('', $effective->fieldContent($both, 'no_such_field', self::ENGLISH));

        // English is the default now.
        $this->writeCmsDefaultLanguage(self::ENGLISH);
        $effective = $this->effectivePage($pageId);

        self::assertSame('Only EN', $effective->fieldContent($onlyEnglish, 'text', self::GERMAN), 'Missing in German: the default\'s (English) text.');
        self::assertSame('', $effective->fieldContent($onlyGerman, 'text', self::ENGLISH), 'English is the default and has none: not the German text.');
        self::assertSame('', $effective->fieldContent($blankEnglish, 'text', self::ENGLISH), 'The English value is empty and English is the default.');
        self::assertSame('Blank DE', $effective->fieldContent($blankEnglish, 'text', self::GERMAN));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function draftAndPublished(): iterable
    {
        yield 'draft' => [false];
        yield 'published' => [true];
    }

    // -- Copies published before the chain moved to render time -----------------------------------------------------------

    /**
     * A version published before the chain moved to render time holds the default language's text next to the
     * translations. Its baked text fills only a field without a value in the visitor's chain, so it never wins over a real
     * translation, and nothing has to be published again.
     */
    public function testACopyPublishedBeforeTheChainMovedToRenderTimeStillRenders(): void
    {
        $pageId = $this->buildPage();
        $this->publish($pageId);
        $this->writeCmsDefaultLanguage(null);
        $this->bakeIntoThePublishedCopy($pageId, [
            'both' => 'Baked both',
            'only_en' => 'Baked for a field without a German value',
        ]);

        $german = $this->textsOf($this->pageOf(self::KEYWORD, self::GERMAN));
        self::assertSame('Both DE', $german['both'] ?? null, 'A real translation wins over the baked text.');
        self::assertSame('Baked for a field without a German value', $german['only_en'] ?? null, 'The baked text fills a field with no value along the chain.');

        $english = $this->textsOf($this->pageOf(self::KEYWORD, self::ENGLISH));
        self::assertSame('Both EN', $english['both'] ?? null);
        self::assertSame('Only EN', $english['only_en'] ?? null, 'The visitor\'s own translation wins over the baked text.');
        self::assertSame('Only DE', $english['only_de'] ?? null, 'The default language\'s translation is read from the copy.');
    }

    // -- No N+1 -----------------------------------------------------------------------------------------------------------

    /**
     * The chain is read for all sections at once: a page with many sections reads the translation rows with the same
     * number of queries as a page with few, draft or published, in the visitor's language.
     */
    #[DataProvider('draftAndPublished')]
    public function testTheTranslationQueriesDoNotFollowTheNumberOfSections(bool $published): void
    {
        $pages = [
            'qa_tfr_warm' => $this->buildSectionsPage('qa_tfr_warm', 1),
            'qa_tfr_few' => $this->buildSectionsPage('qa_tfr_few', 3),
            'qa_tfr_many' => $this->buildSectionsPage('qa_tfr_many', 14),
        ];
        if ($published) {
            foreach ($pages as $pageId) {
                $this->publish($pageId);
            }
        }
        $this->writeCmsDefaultLanguage(null);

        // What every page of the style needs once (permissions, styles, languages) is read for a page of its own first.
        $this->measuredPage('qa_tfr_warm', self::ENGLISH);
        $withFew = $this->measuredPage('qa_tfr_few', self::ENGLISH);
        $withMany = $this->measuredPage('qa_tfr_many', self::ENGLISH);

        self::assertSame($withFew['sectionTranslationQueries'], $withMany['sectionTranslationQueries'], 'Reading more sections reads no more translation rows one by one.');
        self::assertLessThanOrEqual(2, $withMany['sectionTranslationQueries']);
        self::assertSame($withFew['queries'], $withMany['queries'], 'A page of 14 text sections costs the queries of a page of 3.');
        self::assertCount(14, $withMany['texts']);
        self::assertSame('Text 1 DE', $withMany['texts']['s1'] ?? null, 'A section with no English text reads the default\'s.');
        self::assertSame('Text 2 EN', $withMany['texts']['s2'] ?? null);
    }

    // -- helpers ------------------------------------------------------------------------------------------------------

    /**
     * What each section shows, by short name, for a visitor language and effective default.
     *
     * @return array<string, string>
     */
    private static function expectedTexts(int $effectiveDefault, int $requested): array
    {
        $germanDefault = $effectiveDefault === self::GERMAN;

        if ($requested === self::GERMAN) {
            return [
                'both' => 'Both DE',
                'only_de' => 'Only DE',
                'only_en' => $germanDefault ? '' : 'Only EN',
                'blank_en' => 'Blank DE',
            ];
        }

        return [
            'both' => 'Both EN',
            'only_de' => $germanDefault ? 'Only DE' : '',
            'only_en' => 'Only EN',
            // The English value is an empty rich-text wrapper: missing, so the default's text, when English is not the default.
            'blank_en' => $germanDefault ? 'Blank DE' : '',
        ];
    }

    private static function expectedTitle(int $effectiveDefault, int $requested): ?string
    {
        // Only German has a title.
        return $requested === self::GERMAN || $effectiveDefault === self::GERMAN ? 'Titel DE' : null;
    }

    private static function expectedDescription(int $effectiveDefault, int $requested): ?string
    {
        // Only English has a description.
        return $requested === self::ENGLISH || $effectiveDefault === self::ENGLISH ? 'Description EN' : null;
    }

    /**
     * An open page of four text sections and a title and description of its own, each with the texts of one language
     * missing or empty: both languages, German only, English only, and German plus an empty English value.
     *
     * @return int the page id
     */
    private function buildPage(): int
    {
        $page = $this->pages->createPage(self::KEYWORD, true);
        $both = $this->textSection($page, 'both', 10, [self::GERMAN => 'Both DE', self::ENGLISH => 'Both EN']);
        $this->pages->setSectionField($both, 'color', 'violet', Language::INDEPENDENT_ID);
        $this->textSection($page, 'only_de', 20, [self::GERMAN => 'Only DE']);
        $this->textSection($page, 'only_en', 30, [self::ENGLISH => 'Only EN']);
        $this->textSection($page, 'blank_en', 40, [self::GERMAN => 'Blank DE', self::ENGLISH => '<p></p>']);
        $this->pageText($page, 'title', self::GERMAN, 'Titel DE');
        $this->pageText($page, 'description', self::ENGLISH, 'Description EN');
        $this->pages->invalidatePageScopedCaches();

        // A request first: every later request boots a kernel of its own, so the query log of a request holds that request only.
        $this->loginAsQaAdmin();

        return (int) $page->getId();
    }

    /**
     * A page of `$count` text sections: the odd ones have a German text only, the even ones both languages.
     *
     * @return int the page id
     */
    private function buildSectionsPage(string $keyword, int $count): int
    {
        $page = $this->pages->createPage($keyword, true);
        for ($i = 1; $i <= $count; ++$i) {
            $texts = [self::GERMAN => sprintf('Text %d DE', $i)];
            if ($i % 2 === 0) {
                $texts[self::ENGLISH] = sprintf('Text %d EN', $i);
            }
            $this->textSection($page, 's' . $i, 10 * $i, $texts, $keyword . '_');
        }
        $this->pages->invalidatePageScopedCaches();
        $this->loginAsQaAdmin();

        return (int) $page->getId();
    }

    /**
     * @param array<int, string> $texts language id => text
     */
    private function textSection(Page $page, string $name, int $position, array $texts, string $prefix = self::SECTION_PREFIX): Section
    {
        $section = $this->pages->createSection($prefix . $name, 'text');
        $this->pages->linkSectionToPage($page, $section, $position);
        foreach ($texts as $languageId => $text) {
            $this->pages->setSectionField($section, 'text', $text, $languageId);
        }
        if ($prefix === self::SECTION_PREFIX) {
            $this->sectionIds[$name] = (int) $section->getId();
        }

        return $section;
    }

    /**
     * A translated page field (`title`, `description`) of the page itself.
     */
    private function pageText(Page $page, string $fieldName, int $languageId, string $content): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $field = $em->getRepository(Field::class)->findOneBy(['name' => $fieldName]);
        self::assertInstanceOf(Field::class, $field);
        self::assertTrue($field->isDisplay(), $fieldName . ' is a translatable page field.');

        $language = $em->find(Language::class, $languageId);
        self::assertInstanceOf(Language::class, $language);

        $row = new PagesFieldsTranslation();
        $row->setPage($page);
        $row->setField($field);
        $row->setLanguage($language);
        $row->setContent($content);
        $em->persist($row);
        $em->flush();
    }

    private function publish(int $pageId): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            sprintf('/cms-api/v1/admin/pages/%d/versions/publish', $pageId),
            ['version_name' => 'qa_tfr'],
            $this->loginAsQaAdmin(),
        ), Response::HTTP_CREATED);
    }

    private function publishedVersionOf(int $pageId): ?int
    {
        $version = $this->service(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT published_version FROM pages WHERE id = ?', [$pageId]);

        return is_numeric($version) ? (int) $version : null;
    }

    /**
     * Put the text the former builder baked into the sections of the published copy (it kept the default language's text
     * next to the translations): section short name => baked text.
     *
     * @param array<string, string> $baked
     */
    private function bakeIntoThePublishedCopy(int $pageId, array $baked): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $page = $em->getRepository(Page::class)->find($pageId);
        self::assertInstanceOf(Page::class, $page);
        $snapshot = $page->getPublishedSnapshot();
        self::assertNotNull($snapshot, 'The page is published.');

        $pageNode = self::asArray($snapshot['page'] ?? null);
        $nodes = [];
        foreach (self::asList($pageNode['sections'] ?? null) as $node) {
            $node = self::asArray($node);
            $name = is_string($node['section_name'] ?? null) ? $node['section_name'] : '';
            $short = str_starts_with($name, self::SECTION_PREFIX) ? substr($name, strlen(self::SECTION_PREFIX)) : $name;
            if (isset($baked[$short])) {
                $node['text'] = ['content' => $baked[$short], 'meta' => null];
            }
            $nodes[] = $node;
        }
        $pageNode['sections'] = $nodes;
        $snapshot['page'] = $pageNode;

        $page->setPublishedCopy(json_encode($snapshot, JSON_THROW_ON_ERROR), $page->getPublishedVersion());
        $em->flush();
        $this->pages->invalidatePageScopedCaches();
    }

    private function effectivePage(int $pageId): EffectivePage
    {
        $page = $this->service(PageRepository::class)->find($pageId);
        self::assertInstanceOf(Page::class, $page);
        $resolver = $this->service(EffectivePageResolver::class);
        $resolver->reset();

        return $resolver->forPage($page, false);
    }

    /**
     * The `page` of the page endpoint as a guest gets it.
     *
     * @return array<string, mixed>
     */
    private function pageOf(string $keyword, int $languageId): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/pages/by-keyword/%s?language_id=%d', $keyword, $languageId),
        ));

        return self::asArray($data['page'] ?? null);
    }

    /**
     * The text of every top-level text section of a page payload, by the short name of the section.
     *
     * @param array<string, mixed> $page
     *
     * @return array<string, string>
     */
    private function textsOf(array $page): array
    {
        $texts = [];
        foreach (self::asList($page['sections'] ?? null) as $section) {
            $section = self::asArray($section);
            $name = is_string($section['section_name'] ?? null) ? $section['section_name'] : '';
            $short = (string) preg_replace('/^qa_tfr_(?:warm_|few_|many_)?/', '', $name);
            $field = $section['text'] ?? null;
            $texts[$short] = is_array($field) && is_string($field['content'] ?? null) ? $field['content'] : '';
        }

        return $texts;
    }

    /**
     * One request of the page endpoint with what it cost: the queries it ran and how many of them read the translations of
     * sections.
     *
     * @return array{queries: int, sectionTranslationQueries: int, texts: array<string, string>}
     */
    private function measuredPage(string $keyword, int $languageId): array
    {
        $page = $this->pageOf($keyword, $languageId);
        $sql = $this->queriesOfTheLastRequest();

        return [
            'queries' => count($sql),
            'sectionTranslationQueries' => count(array_filter(
                $sql,
                static fn (string $query): bool => str_contains($query, 'sections_fields_translation'),
            )),
            'texts' => $this->textsOf($page),
        ];
    }

    /**
     * The SQL the application ran for the request that came last (the DBAL debug holder of its kernel records it).
     *
     * @return list<string>
     */
    private function queriesOfTheLastRequest(): array
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);

        $sql = [];
        foreach (self::asList($holder->getData()['default'] ?? []) as $query) {
            $sql[] = self::coerceString(self::asArray($query)['sql'] ?? '');
        }

        return $sql;
    }

    private function assertText(string $expected, string $actual, string $message): void
    {
        if ($expected === '') {
            self::assertTrue(TranslationContentHelper::isEffectivelyEmpty($actual), sprintf('%s: expected no text, got "%s"', $message, $actual));

            return;
        }

        self::assertSame($expected, $actual, $message);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Repository\LanguageRepository;
use App\Repository\PageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Frontend\PagePayloadBuilder;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Render parity of the text store (P1-A3): the QA golden pages and the seeded pages render the same trees as before the
 * change, in every real language, compared by language **locale** (the ids are renumbered).
 *
 * The baseline is `tests/fixtures/text-store/before/<locale>.json`, captured on the base commit before any production
 * or seed change by `app:text-store:capture-render` (the draft payload of every page and, when it has one, its published
 * payload, as the page payload builder serves them to a guest). The test renders the same pages the same way and
 * compares the two trees after normalizing ONLY these documented changes (listed in `contract.md` too):
 *
 * 1. language ids: a value under a `language_id` / `languageId` / `id_languages` key is a language and is compared as its
 *    locale. (The QA trees hold none today; the rule is here so a renumbering can never fail the compare.)
 * 2. select options and list columns carry `label`: the label of an item of `options`, `radio_options`, `segmented_options`
 *    or `list_columns` is a text of the item, read in the language of the render. Before, the label sat inside the stored
 *    JSON, or in the field `option_labels` for the languages that were not the default. The compare puts the label of the
 *    baseline into the item the same way (`option_labels[value][locale]`, else the label the item held).
 * 3. `option_labels` is gone: the field is dropped from the baseline and must be absent from the render.
 * 4. an empty setting is no row: a section whose `css` or `css_mobile` was the empty string before has no stored value now
 *    (rule 5.2a: an empty setting is not stored), which the payload shows as `null`; the baseline's `""` compares as `null`.
 * 5. (part 2) list controls and quick actions carry their texts as texts of the item: the `label` of a control and of a
 *    choice of a control, the `label` and `confirm` of a quick action are no longer inside the stored JSON, the render
 *    reads them in the language of the render and puts them back into the item. Like the items of 2, the items of
 *    `list_controls` and `quick_actions` are compared as data: the members of every item (and of every object inside
 *    it) in a fixed order, because the text is a member of the item wherever the encoder put it.
 * 6. (task `2026-12-15-contracts-and-record-styles`, F11 and F102) a section of the payload no longer carries its
 *    `condition` and `data_config`: the server has already applied both. They are dropped from the baseline and must be
 *    absent from the render (a render that carries one fails as "new in the render"). Exception: the sections inside a
 *    `data-view` are the raw template of one record here; `FormListPageStateService` empties them before a page is sent.
 * 7. (same task, D308, D310, D311) the list styles have new settings. A list that does not use them renders them with the
 *    default; a new setting is dropped from the render only with that default, so any other value is a difference.
 *
 * Nothing else is normalized: every other text, property, setting and structure of every section must be identical.
 * The settings page `tpfwb-mobile-config` is in the baseline as it renders after part 3: the page stays without fields (its
 * texts are system texts), so it renders no title, no description and no sections in every language.
 */
#[Group('text-store')]
final class RenderParityTest extends QaKernelTestCase
{
    /** The structured properties whose items carry a `label` (the four option catalogues and the list columns). */
    private const LABELLED = ['options', 'radio_options', 'segmented_options', 'list_columns'];

    /** The structured properties of part 2 whose items carry their texts (`label`, `confirm`) as texts of the item (normalization 5). */
    private const STRUCTURE_TEXTS = ['list_controls', 'quick_actions'];

    /** @var list<string> the settings whose empty string of the baseline is "no stored value" (null) now (normalization 4) */
    private const EMPTY_SETTINGS = ['css', 'css_mobile'];

    /** @var list<string> the section members the payload no longer carries (normalization 6) */
    private const REMOVED_MEMBERS = ['condition', 'data_config'];

    /** The new settings of the list styles with their default; null = a text, whose default depends on the language (normalization 7) */
    private const NEW_LIST_SETTINGS = [
        'view_mode' => 'list',
        'load_record_from' => 'record_id',
        'allow_export' => '0',
        'show_language_preview' => '0',
        'text_length' => '0',
        'label_not_found' => null,
        'label_export' => null,
    ];

    /** @var list<string> the cache categories the capture command drops before it renders */
    private const CACHE_CATEGORIES = [
        CacheService::CATEGORY_PAGES,
        CacheService::CATEGORY_SECTIONS,
        CacheService::CATEGORY_CMS_PREFERENCES,
        CacheService::CATEGORY_LANGUAGES,
        CacheService::CATEGORY_LOOKUPS,
        CacheService::CATEGORY_STYLES,
        CacheService::CATEGORY_DATA_TABLES,
        CacheService::CATEGORY_CONDITIONS,
        CacheService::CATEGORY_ASSETS,
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        $folder = self::baselineFolder();
        $files = glob($folder . '/*.json');
        $files = $files === false ? [] : $files;
        sort($files);
        foreach ($files as $file) {
            $locale = basename($file, '.json');
            yield $locale => [$locale];
        }
    }

    public function testTheBaselineHoldsOneFilePerSeededLanguage(): void
    {
        $seeded = $this->em->getConnection()->fetchFirstColumn('SELECT locale FROM languages ORDER BY id');
        $captured = [];
        foreach (self::locales() as [$locale]) {
            $captured[] = $locale;
        }

        self::assertSame($seeded, $captured, 'One baseline file per real seeded language, none for a language that no longer exists.');
    }

    #[DataProvider('locales')]
    public function testEveryPageRendersTheTreesItRenderedBeforeTheTextStore(string $locale): void
    {
        $baseline = json_decode((string) file_get_contents(self::baselineFolder() . '/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($baseline);
        self::assertSame($locale, $baseline['locale'] ?? null);
        $expectedPages = $baseline['pages'] ?? null;
        self::assertIsArray($expectedPages);
        self::assertNotSame([], $expectedPages);

        $languageId = $this->languageId($locale);
        $actualPages = $this->render($languageId);

        self::assertSame(array_keys($expectedPages), array_keys($actualPages), 'The same pages render in ' . $locale . '.');

        $differences = [];
        foreach ($expectedPages as $keyword => $expectedEntry) {
            $expected = self::asArray($expectedEntry);
            $actual = self::asArray($actualPages[$keyword]);
            foreach (['draft', 'published'] as $version) {
                $before = $expected[$version] ?? null;
                $after = $actual[$version] ?? null;
                if ($before === null || $after === null) {
                    self::assertSame($before === null, $after === null, sprintf('%s %s: published in only one of the two renders (%s).', $keyword, $version, $locale));

                    continue;
                }
                $differences = [...$differences, ...self::differences(
                    self::normalizeBaseline(self::asArray($before), $locale),
                    self::normalizeRender(self::asArray($after), $locale),
                    $locale . ' ' . $keyword . ' ' . $version,
                )];
            }
        }

        self::assertSame([], array_slice($differences, 0, 20), count($differences) . " differences from the baseline in {$locale} (first 20):\n" . implode("\n", array_slice($differences, 0, 20)));
    }

    public function testTheRenderNeverCarriesTheRetiredOptionLabelsField(): void
    {
        foreach (self::locales() as [$locale]) {
            $found = [];
            foreach ($this->render($this->languageId($locale)) as $keyword => $page) {
                $entry = self::asArray($page);
                foreach (['draft', 'published'] as $version) {
                    if (is_array($entry[$version] ?? null)) {
                        self::collectKeys($entry[$version], 'option_labels', $keyword . ' ' . $version, $found);
                    }
                }
            }
            self::assertSame([], $found, '`option_labels` is gone from every render in ' . $locale);
        }
    }

    // -- the render -----------------------------------------------------------------------------------------------

    /**
     * Every page rendered the way the capture command renders it.
     *
     * @return array<string, mixed> by page keyword: `draft` and `published` (null when the page was never published)
     */
    private function render(int $languageId): array
    {
        $cache = $this->service(CacheService::class);
        foreach (self::CACHE_CATEGORIES as $category) {
            $cache->withCategory($category)->invalidateCategory();
        }
        $payloads = $this->service(PagePayloadBuilder::class);

        $pages = [];
        foreach ($this->service(PageRepository::class)->findBy([], ['id' => 'ASC']) as $page) {
            $pageId = (int) $page->getId();
            $pages[(string) $page->getKeyword()] = [
                'draft' => $payloads->serveDraftVersion($pageId, $languageId, $page),
                'published' => $page->getPublishedSnapshot() !== null ? $payloads->servePublishedVersion($pageId, $languageId) : null,
            ];
        }

        // The same JSON round trip the baseline went through (a baseline file holds what json_encode wrote)
        $encoded = json_decode(json_encode($pages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true, 512, JSON_THROW_ON_ERROR);
        return self::asArray($encoded);
    }

    private function languageId(string $locale): int
    {
        foreach ($this->service(LanguageRepository::class)->findBy([], ['id' => 'ASC']) as $language) {
            if ($language->getLocale() === $locale) {
                return (int) $language->getId();
            }
        }
        self::fail('The language ' . $locale . ' is not seeded.');
    }

    private static function baselineFolder(): string
    {
        return dirname(__DIR__, 2) . '/fixtures/text-store/before';
    }

    // -- the documented normalization -------------------------------------------------------------------------------

    /**
     * The baseline as the new render is expected to look: normalization 2, 3, 4 and 6.
     *
     * @param array<string, mixed> $tree
     *
     * @return array<string, mixed>
     */
    private static function normalizeBaseline(array $tree, string $locale): array
    {
        return self::asArray(self::normalizeNode($tree, $locale, true));
    }

    /**
     * The new render, with the language ids replaced by their locale (normalization 1).
     *
     * @param array<string, mixed> $tree
     *
     * @return array<string, mixed>
     */
    private static function normalizeRender(array $tree, string $locale): array
    {
        return self::asArray(self::normalizeNode($tree, $locale, false));
    }

    /**
     * @param array<mixed> $node
     * @param bool $inTemplate the node is inside a `data-view`, whose sections are the raw template of one record
     *
     * @return array<mixed>
     */
    private static function normalizeNode(array $node, string $locale, bool $isBaseline, bool $inTemplate = false): array
    {
        if ($isBaseline && array_key_exists('option_labels', $node)) {
            $node = self::withLabelsInItems($node, $locale);
        }

        $style = $node['style_name'] ?? null;
        $isList = in_array($style, ['data-view', 'entry-form-list'], true);
        $out = [];
        foreach ($node as $key => $value) {
            if ($isBaseline && ($key === 'option_labels' || (!$inTemplate && in_array($key, self::REMOVED_MEMBERS, true)))) {
                continue;
            }
            if (!$isBaseline && $isList && is_string($key) && array_key_exists($key, self::NEW_LIST_SETTINGS)) {
                $default = self::NEW_LIST_SETTINGS[$key];
                if ($default === null || (is_array($value) && ($value['content'] ?? null) === $default)) {
                    continue;
                }
            }
            if ($isBaseline && is_string($key) && $value === '' && in_array($key, self::EMPTY_SETTINGS, true)) {
                $out[$key] = null;

                continue;
            }
            if (is_string($key) && in_array($key, ['language_id', 'languageId', 'id_languages'], true) && (is_int($value) || is_numeric($value))) {
                $out[$key] = $locale;

                continue;
            }
            if (is_string($key) && in_array($key, [...self::LABELLED, ...self::STRUCTURE_TEXTS], true) && is_array($value) && is_string($value['content'] ?? null)) {
                // The items of a catalogue are compared as data: `label` is a member of the item wherever it sits
                $value['content'] = self::itemsOf($value['content']);
            }
            $out[$key] = is_array($value) ? self::normalizeNode($value, $locale, $isBaseline, $inTemplate || ($style === 'data-view' && $key === 'children')) : $value;
        }

        return $out;
    }

    /**
     * The items of a stored catalogue as data, the members of each item (and of every object inside it) in a fixed order
     * (a label is a member of the item wherever the encoder put it); anything that is not a list is returned as it is.
     *
     * @return mixed
     */
    private static function itemsOf(string $json): mixed
    {
        $items = json_decode($json, true);
        if (!is_array($items) || !array_is_list($items)) {
            return $json;
        }

        return self::withSortedMembers($items);
    }

    /**
     * @return mixed the value with the members of every object in a fixed order; the order of a list stays
     */
    private static function withSortedMembers(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $sorted = array_map(self::withSortedMembers(...), $value);
        if (!array_is_list($sorted)) {
            ksort($sorted);
        }

        return $sorted;
    }

    /**
     * A node of the baseline that has `option_labels` (a section's fields): the label of the baseline goes into the item
     * of `options`, as the render puts it now. `option_labels` held `{value: {locale: label}}` for the non-default
     * languages; an item without an entry for the locale keeps the label it held.
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function withLabelsInItems(array $node, string $locale): array
    {
        $labelsJson = is_array($node['option_labels']) ? ($node['option_labels']['content'] ?? '') : '';
        $labels = is_string($labelsJson) && $labelsJson !== '' ? json_decode($labelsJson, true) : [];
        if (!is_array($labels) || $labels === []) {
            return $node;
        }
        foreach (self::LABELLED as $field) {
            $content = is_array($node[$field] ?? null) ? ($node[$field]['content'] ?? null) : null;
            $items = is_string($content) ? json_decode($content, true) : null;
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as &$item) {
                if (!is_array($item)) {
                    continue;
                }
                $value = is_string($item['value'] ?? null) ? $item['value'] : '';
                $byLocale = $labels[$value] ?? null;
                if (is_array($byLocale) && isset($byLocale[$locale]) && is_string($byLocale[$locale]) && $byLocale[$locale] !== '') {
                    $item['label'] = $byLocale[$locale];
                }
            }
            unset($item);
            $node[$field]['content'] = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return $node;
    }

    // -- the comparison ----------------------------------------------------------------------------------------------

    /**
     * @param mixed $expected
     * @param mixed $actual
     *
     * @return list<string> one line per difference, with the path to it
     */
    private static function differences(mixed $expected, mixed $actual, string $path): array
    {
        if (is_array($expected) && is_array($actual)) {
            $found = [];
            foreach ($expected as $key => $value) {
                if (!array_key_exists($key, $actual)) {
                    $found[] = $path . '.' . $key . ': missing from the render (the baseline has ' . self::short($value) . ')';

                    continue;
                }
                $found = [...$found, ...self::differences($value, $actual[$key], $path . '.' . $key)];
            }
            foreach ($actual as $key => $value) {
                if (!array_key_exists($key, $expected)) {
                    $found[] = $path . '.' . $key . ': new in the render (' . self::short($value) . ')';
                }
            }

            return $found;
        }

        if ($expected === $actual) {
            return [];
        }

        return [$path . ': expected ' . self::short($expected) . ', got ' . self::short($actual)];
    }

    private static function short(mixed $value): string
    {
        $text = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return mb_strimwidth((string) $text, 0, 160, '...');
    }

    /**
     * @param array<mixed> $node
     * @param list<string> $found
     */
    private static function collectKeys(array $node, string $wanted, string $path, array &$found): void
    {
        foreach ($node as $key => $value) {
            if ($key === $wanted) {
                $found[] = $path;
            }
            if (is_array($value)) {
                self::collectKeys($value, $wanted, $path, $found);
            }
        }
    }
}

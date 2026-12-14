<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Golden;

use App\Entity\Field;
use App\Repository\LookupCodeSql;
use App\Service\CMS\Admin\BundleEnvelope;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Component\HttpFoundation\Response;

/**
 * Golden workflow for the AI section-import contract, focused on LOCALES — the
 * exact concern behind the curated `generated-examples/*.json`:
 *
 *   admin creates a qa_ page -> imports a section tree through the real
 *   POST /admin/pages/{id}/sections/import endpoint -> a subject user renders
 *   the page through the PUBLIC frontend API in BOTH content languages.
 *
 * The seeded baseline has languages de-CH(1) / en-GB(2) with the CMS default
 * language = de-CH(1). This test pins the behaviour the examples depend on:
 *
 *   1. Properties (one value for everybody) render in every language, e.g.
 *      `card.radius`.
 *   2. A content field authored in BOTH en-GB and de-CH renders the matching
 *      language for each viewer (bilingual authoring works through nested slots
 *      card -> card-segment -> text).
 *   3. A content field authored ONLY in the default language (de-CH) falls back
 *      to that default for an en-GB viewer — proving the render-time
 *      default-language fallback (PageTextReader applies the translation chain of
 *      TranslationResolver: the viewer's language, then the effective default
 *      language; TextStore::resolved reads the texts of that chain).
 *
 * (1)+(2) are why the curated examples must carry content in the default content
 * language, not en-GB alone: with default = de-CH, an en-GB-only content field
 * is empty for the default (German) audience because the chain of a viewer of
 * the default language holds that language only. All data is qa_-prefixed
 * and rolled back by the DAMA transaction.
 *
 * Two more cases are the text store's (P1-A7):
 *
 *   4. A text of the bundle in a locale this install does not have is listed in `warnings` (`unknown_locale`) and
 *      skipped: nothing is stored for it.
 *   5. The header of a list column is a text of the list under the key `list_columns.<column>`. The bundle names
 *      the column by the name of its input, never by `section_<id>`, so the header comes back into a destination where
 *      the input has another id: the German header renders there, editing it changes the destination's own text, and a
 *      second export carries the same portable key.
 */
#[TestGroup('golden')]
final class SectionImportLocalizationWorkflowTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    private const KEYWORD = 'qa_section_import_localization';
    private const URL = '/qa-section-import-localization';

    private const LANG_DE = 1; // de-CH — the seeded CMS default language
    private const LANG_EN = 2; // en-GB

    protected function setUp(): void
    {
        parent::setUp();

        // Single kernel/cache pool for the whole test so the ACL-grant cache the
        // factory invalidates is the exact pool the render reads (the proven
        // SectionAuthoringRenderingWorkflowTest pattern).
        $this->client->disableReboot();
        $this->setUpFormLists();
    }

    public function testImportedSectionsRenderInBothLanguagesWithDefaultFallback(): void
    {
        $admin = $this->loginAsQaAdmin();

        // 1. Create the page through the admin API.
        $pageData = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
                'keyword' => self::KEYWORD,
                'pageAccessTypeCode' => 'web',
                'url' => self::URL,
            ], $admin),
            Response::HTTP_CREATED
        );
        self::assertIsInt($pageData['id'] ?? null, 'Created page must expose an integer id');
        $pageId = (int) $pageData['id'];

        // 2. Import a 3.0 section bundle that mirrors the curated examples' contract:
        //    - a `text` section with BILINGUAL content (en-GB + de-CH);
        //    - a `text` section with content in the DEFAULT language only (de-CH);
        //    - a nested card -> card-segment -> text with a property (radius: one value for everybody)
        //      and bilingual content.
        $importBody = [
            'format' => BundleEnvelope::FORMAT_SECTION,
            'version' => BundleEnvelope::VERSION,
            'position' => 0,
            'sections' => [
                [
                    'section_name' => 'qa_imp_bilingual',
                    'style_name' => 'text',
                    'texts' => [
                        'text' => ['en-GB' => 'Hello from the import', 'de-CH' => 'Hallo aus dem Import'],
                    ],
                ],
                [
                    'section_name' => 'qa_imp_default_only',
                    'style_name' => 'text',
                    // Authored ONLY in the default language (de-CH).
                    'texts' => ['text' => ['de-CH' => 'Nur auf Deutsch']],
                ],
                [
                    'section_name' => 'qa_imp_card',
                    'style_name' => 'card',
                    'properties' => ['radius' => 'md'],
                    'children' => [
                        [
                            'section_name' => 'qa_imp_card_segment',
                            'style_name' => 'card-segment',
                            'children' => [
                                [
                                    'section_name' => 'qa_imp_card_text',
                                    'style_name' => 'text',
                                    'texts' => [
                                        'text' => ['en-GB' => 'Nested card body', 'de-CH' => 'Verschachtelter Kartentext'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $imported = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', sprintf('/cms-api/v1/admin/pages/%d/sections/import', $pageId), $importBody, $admin)
        );
        // The endpoint returns a flat list of imported nodes (page + nested).
        $importedList = $this->asList($imported['imported_sections'] ?? $imported['sections'] ?? $imported);
        self::assertNotEmpty($importedList, 'Import must report the created sections.');

        // 3. Drop page-scoped caches so the public render observes THIS run's
        //    sections + ACL (DAMA reuses the deterministic keyword across runs).
        $this->pages->invalidatePageScopedCaches();
        $user = $this->loginAsQaUser();

        // 4a. Render in en-GB (id 2).
        $en = $this->renderPage(self::LANG_EN, $user);
        $enTop = $this->topLevelSections($en);

        self::assertSame('Hello from the import', $this->textOf($this->styleNamed($enTop, 'text', 0)), 'Bilingual section renders en-GB for an en-GB viewer.');
        self::assertSame('Nur auf Deutsch', $this->textOf($this->styleNamed($enTop, 'text', 1)), 'Default-only (de-CH) content falls back to the default for an en-GB viewer.');

        $enCard = $this->styleNamed($enTop, 'card', 0);
        self::assertSame('md', $this->fieldOf($enCard, 'radius'), 'A property renders in every language.');
        $enCardText = $this->childSections($this->childSections($enCard)[0])[0];
        self::assertSame('Nested card body', $this->textOf($enCardText), 'Nested bilingual content renders en-GB for an en-GB viewer.');

        // 4b. Render in de-CH (id 1, the default).
        $de = $this->renderPage(self::LANG_DE, $user);
        $deTop = $this->topLevelSections($de);

        self::assertSame('Hallo aus dem Import', $this->textOf($this->styleNamed($deTop, 'text', 0)), 'Bilingual section renders de-CH for a de-CH viewer.');
        self::assertSame('Nur auf Deutsch', $this->textOf($this->styleNamed($deTop, 'text', 1)), 'Default-language content renders directly for the default audience.');

        $deCard = $this->styleNamed($deTop, 'card', 0);
        self::assertSame('md', $this->fieldOf($deCard, 'radius'), 'A property is one value for every language.');
        $deCardText = $this->childSections($this->childSections($deCard)[0])[0];
        self::assertSame('Verschachtelter Kartentext', $this->textOf($deCardText), 'Nested bilingual content renders de-CH for a de-CH viewer.');
    }

    public function testATextInALocaleThisInstallDoesNotHaveIsListedAndSkipped(): void
    {
        $admin = $this->loginAsQaAdmin();
        $pageId = $this->createPage('qa_sil_locale', $admin);

        $answer = $this->importSections($pageId, [
            'format' => BundleEnvelope::FORMAT_SECTION,
            'version' => BundleEnvelope::VERSION,
            'sections' => [[
                'section_name' => 'qa_sil_locale_text',
                'style_name' => 'text',
                'texts' => ['text' => ['de-CH' => 'Hallo', 'xx-XX' => 'Salut']],
            ]],
        ], $admin);

        $warnings = $this->asList($answer['warnings'] ?? null);
        self::assertCount(1, $warnings, 'The locale this install does not have is listed.');
        self::assertSame('unknown_locale', $this->asArray($warnings[0])['code'] ?? null);
        self::assertStringContainsString('xx-XX', $this->asString($this->asArray($warnings[0])['path'] ?? null), 'The warning says where the text stood.');

        $stored = $this->db->fetchAllAssociative(
            "SELECT id_languages, content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = :id AND text_key = 'text'",
            ['id' => $this->importedId($answer, 'text')],
        );
        self::assertCount(1, $stored, 'Only the text in a language of this install is stored.');
        self::assertSame(self::LANG_DE, self::coerceInt($stored[0]['id_languages']));
        self::assertSame('Hallo', $stored[0]['content']);
    }

    public function testTheHeaderOfAListColumnSurvivesTheBundleRoundTripIntoAnInstallWhereTheInputHasAnotherId(): void
    {
        $admin = $this->loginAsQaAdmin();

        // The source: a list that is its own form, one input `title`, a header of its column in both languages
        [$sourcePage, $sourceList, , , $keys] = $this->declaredList('qa_sil_src', ['title' => []]);
        foreach ([self::LANG_DE => 'Titel', self::LANG_EN => 'Title'] as $languageId => $header) {
            $this->pages->setSectionField(
                $sourceList,
                'list_columns',
                json_encode([['field' => $keys['title'], 'label' => $header, 'sortable' => true]], JSON_THROW_ON_ERROR),
                $languageId,
            );
        }

        // 1. The export names the column by its input: the portable key is `list_columns.title`
        $first = $this->exportSection((int) $sourcePage->getId(), (int) $sourceList->getId(), $admin);
        $firstList = $this->asArray($this->asList($first['sections'] ?? null)[0] ?? null);
        $firstTexts = $this->asArray($firstList['texts'] ?? null);
        self::assertSame(['list_columns.title'], array_keys($firstTexts), 'The header travels under the name of its input, never under section_<id>.');
        self::assertEquals(['de-CH' => 'Titel', 'en-GB' => 'Title'], $this->asArray($firstTexts['list_columns.title']));
        self::assertDoesNotMatchRegularExpression('/section_\d+/', (string) json_encode($first), 'The bundle carries no key of this install.');

        // 2. The destination: the input there has another id, so another key
        $destination = $this->createPage('qa_sil_dst', $admin);
        $imported = $this->importSections($destination, $first, $admin);
        $listId = $this->importedId($imported, 'entry-form-list');
        $inputKey = 'section_' . $this->importedId($imported, 'text-input');
        self::assertNotSame($keys['title'], $inputKey, 'The destination input has another id.');
        self::assertSame($inputKey, $this->asString($this->asArray($this->asList(json_decode($this->storedProperty($listId, 'list_columns'), true))[0] ?? null)['field'] ?? null), 'The column names the new input.');

        // 3. The German header renders there, and the English one
        self::assertSame('Titel', $this->headerOf($destination, $listId, self::LANG_DE, $admin), 'The imported German header renders.');
        self::assertSame('Title', $this->headerOf($destination, $listId, self::LANG_EN, $admin));

        // 4. Editing the header there changes the text of the destination's list under the destination's key
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', sprintf('/cms-api/v1/admin/pages/%d/sections/%d', $destination, $listId), [
            'contentFields' => [],
            'propertyFields' => [],
            'itemTexts' => [['fieldId' => $this->fieldId('list_columns'), 'itemId' => $inputKey, 'languageId' => self::LANG_DE, 'value' => 'Neuer Titel']],
        ], $admin));
        self::assertSame('Neuer Titel', $this->headerOf($destination, $listId, self::LANG_DE, $admin));
        self::assertSame(
            'Neuer Titel',
            $this->db->fetchOne("SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = :id AND text_key = :key AND id_languages = :language", ['id' => $listId, 'key' => 'list_columns.' . $inputKey, 'language' => self::LANG_DE]),
            'The edit is the text of the destination list, under the key of the destination input.',
        );
        self::assertSame(
            'Titel',
            $this->db->fetchOne("SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = :id AND text_key = :key AND id_languages = :language", ['id' => (int) $sourceList->getId(), 'key' => 'list_columns.' . $keys['title'], 'language' => self::LANG_DE]),
            'The source list keeps its header.',
        );

        // 5. A second export carries the same portable key, with the edited text
        $second = $this->exportSection($destination, $listId, $admin);
        $secondTexts = $this->asArray($this->asArray($this->asList($second['sections'] ?? null)[0] ?? null)['texts'] ?? null);
        self::assertSame(array_keys($firstTexts), array_keys($secondTexts), 'The portable key is the same after the round trip.');
        self::assertEquals(['de-CH' => 'Neuer Titel', 'en-GB' => 'Title'], $this->asArray($secondTexts['list_columns.title']));
    }

    // -- helpers ------------------------------------------------------------

    private function createPage(string $keyword, string $token): int
    {
        $page = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => $keyword,
            'pageAccessTypeCode' => 'web',
            'url' => '/' . str_replace('_', '-', $keyword),
        ], $token), Response::HTTP_CREATED);

        return $this->asInt($page['id'] ?? null);
    }

    /**
     * The section bundle of one section of a page (the section and what is inside it).
     *
     * @return array<string, mixed>
     */
    private function exportSection(int $pageId, int $sectionId, string $token): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', sprintf('/cms-api/v1/admin/pages/%d/sections/%d/export', $pageId, $sectionId), null, $token));

        return $this->asArray($data['sectionsData'] ?? null);
    }

    /**
     * Import a section bundle onto a page.
     *
     * @param array<string, mixed> $bundle
     * @return array<string, mixed> the answer: the imported sections and the warnings
     */
    private function importSections(int $pageId, array $bundle, string $token): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest('POST', sprintf('/cms-api/v1/admin/pages/%d/sections/import', $pageId), $bundle, $token));
    }

    /**
     * The id of the first imported section of a style.
     *
     * @param array<string, mixed> $answer the answer of an import
     */
    private function importedId(array $answer, string $style): int
    {
        foreach ($this->asList($answer['imported_sections'] ?? $answer['importedSections'] ?? null) as $section) {
            $section = $this->asArray($section);
            if (($section['style_name'] ?? null) === $style) {
                return $this->asInt($section['id'] ?? null);
            }
        }
        self::fail(sprintf('The import created no "%s" section.', $style));
    }

    private function storedProperty(int $sectionId, string $field): string
    {
        return $this->asString($this->db->fetchOne(
            'SELECT sp.content FROM section_properties sp JOIN fields f ON f.id = sp.id_fields WHERE sp.id_sections = :section AND f.name = :field',
            ['section' => $sectionId, 'field' => $field],
        ));
    }

    private function fieldId(string $name): int
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field);

        return (int) $field->getId();
    }

    /** The header of the first column of a list, in a language. */
    private function headerOf(int $pageId, int $listId, int $languageId, string $token): string
    {
        $state = $this->assertEnvelopeSuccess($this->jsonRequest('GET', sprintf('/cms-api/v1/lists/%d/state?page_id=%d&language_id=%d', $listId, $pageId, $languageId), null, $token));
        $columns = $this->asList($state['columns'] ?? null);
        self::assertNotSame([], $columns, 'The list has a column.');

        return $this->asString($this->asArray($columns[0])['label'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function renderPage(int $languageId, string $token): array
    {
        return $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', sprintf('/cms-api/v1/pages/by-keyword/%s?language_id=%d', self::KEYWORD, $languageId), null, $token)
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function topLevelSections(array $data): array
    {
        $page = $this->asArray($data['page'] ?? null);
        $sections = [];
        foreach ($this->asList($page['sections'] ?? null) as $section) {
            $sections[] = $this->asArray($section);
        }

        return $sections;
    }

    /**
     * The nth section with the given style_name (in document order).
     *
     * @param list<array<string, mixed>> $sections
     * @return array<string, mixed>
     */
    private function styleNamed(array $sections, string $styleName, int $nth): array
    {
        $matches = array_values(array_filter(
            $sections,
            fn(array $s): bool => ($s['style_name'] ?? null) === $styleName
        ));
        self::assertArrayHasKey($nth, $matches, sprintf('Expected at least %d "%s" section(s).', $nth + 1, $styleName));

        return $matches[$nth];
    }

    /**
     * @param array<string, mixed> $section
     * @return list<array<string, mixed>>
     */
    private function childSections(array $section): array
    {
        $children = [];
        foreach ($this->asList($section['children'] ?? null) as $child) {
            $children[] = $this->asArray($child);
        }

        return $children;
    }

    /**
     * @param array<string, mixed> $section
     */
    private function textOf(array $section): string
    {
        return $this->fieldOf($section, 'text');
    }

    /**
     * Read a rendered field's resolved content (`section[field]['content']`).
     *
     * @param array<string, mixed> $section
     */
    private function fieldOf(array $section, string $field): string
    {
        return $this->asString($this->asArray($section[$field] ?? null)['content'] ?? null);
    }
}

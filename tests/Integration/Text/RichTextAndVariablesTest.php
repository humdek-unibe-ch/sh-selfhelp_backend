<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use Doctrine\ORM\EntityManagerInterface;
use App\Entity\Field;
use App\Entity\Page;
use App\Entity\Section;
use App\Repository\LookupCodeSql;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\Frontend\PagePayloadBuilder;
use App\Service\CMS\GlobalVariableService;
use App\Service\CMS\Translation\Exchange\TranslationExchangeLine;
use App\Service\CMS\Translation\Exchange\TranslationExportService;
use App\Service\CMS\Translation\Exchange\TranslationImportService;
use App\Service\CMS\Translation\Exchange\XliffTranslationReader;
use App\Service\CMS\Translation\Exchange\XliffTranslationWriter;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\Text\FieldValueStore;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Rich text and variables in the text store (P1-A13). The store keeps a text exactly as the editor wrote it; the
 * variables are replaced after the language is picked, by the one interpolation of the page payload.
 *
 * The case of the brief: a rich-text section field holding a link, bold text and `{{globals.site_name}}`, written in
 * English (the default language) and translated to German.
 *
 *  - the stored value is byte-identical to what the editor saved (tags, entities, the variable);
 *  - the German page renders the HTML with the variable replaced and escaped by the rule (a value is escaped unless the
 *    server built it), and the stored value still holds the variable;
 *  - an XLIFF round trip keeps the tags and the variable;
 *  - a German translation that drops the variable, or a tag, is refused on import (`variables_mismatch`, `tags_mismatch`)
 *    and nothing is written.
 *
 * The last test pins which fields the render interpolates, the list `contract.md` records under "Interpolated fields".
 */
#[Group('text-store')]
final class RichTextAndVariablesTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    private const GERMAN = 1;
    private const ENGLISH = 2;

    private const ENGLISH_HTML = '<p>Read our <a href="https://example.org/guide?a=1&amp;b=2" target="_blank" rel="noopener">guide</a>&nbsp;and visit <strong>{{globals.site_name}}</strong>.</p>';
    private const GERMAN_HTML = '<p>Lesen Sie unseren <a href="https://example.org/guide?a=1&amp;b=2" target="_blank" rel="noopener">Leitfaden</a>&nbsp;und besuchen Sie <strong>{{globals.site_name}}</strong>.</p>';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->writeCmsDefaultLanguage(self::ENGLISH);
        $this->storeGlobalValues([
            self::ENGLISH => ['site_name' => 'Clinic <North> & South', 'css_class' => 'north'],
            self::GERMAN => ['site_name' => 'Praxis <Nord> & Süd', 'css_class' => 'nord'],
        ]);
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testTheStoredValueIsByteIdenticalToWhatTheEditorSaved(): void
    {
        $world = $this->world('qa_rtv_stored');

        self::assertSame(self::ENGLISH_HTML, $this->stored($world['sectionId'], self::ENGLISH));
        self::assertSame(self::GERMAN_HTML, $this->stored($world['sectionId'], self::GERMAN));

        // Reading and rendering never rewrites it
        $this->render($world['page'], self::GERMAN);
        $this->render($world['page'], self::ENGLISH);
        self::assertSame(self::GERMAN_HTML, $this->stored($world['sectionId'], self::GERMAN), 'The render does not store the replaced variable.');
        self::assertSame(self::ENGLISH_HTML, $this->stored($world['sectionId'], self::ENGLISH));
    }

    public function testTheGermanPageRendersTheHtmlWithTheVariableReplacedAndEscaped(): void
    {
        $world = $this->world('qa_rtv_render');

        $german = $this->textFieldOf($this->render($world['page'], self::GERMAN));
        self::assertSame(
            '<p>Lesen Sie unseren <a href="https://example.org/guide?a=1&amp;b=2" target="_blank" rel="noopener">Leitfaden</a>&nbsp;und besuchen Sie <strong>Praxis &lt;Nord&gt; &amp; Süd</strong>.</p>',
            $german,
            'The tags and entities are the editor\'s bytes; the value of the variable is escaped, so it can not add markup.',
        );

        $english = $this->textFieldOf($this->render($world['page'], self::ENGLISH));
        self::assertSame(
            '<p>Read our <a href="https://example.org/guide?a=1&amp;b=2" target="_blank" rel="noopener">guide</a>&nbsp;and visit <strong>Clinic &lt;North&gt; &amp; South</strong>.</p>',
            $english,
        );
    }

    public function testAnXliffRoundTripKeepsTheTagsAndTheVariable(): void
    {
        $world = $this->world('qa_rtv_xliff');
        $unitId = TranslationUnitId::text(TranslationKind::SECTION, $world['sectionId'], 'text');

        $export = $this->service(TranslationExportService::class)->export(self::GERMAN, TranslationExportService::FORMAT_XLIFF, TranslationKind::SECTION, TranslationReader::STATUS_ALL);
        $parsed = (new XliffTranslationReader())->read($export['content']);
        $line = $this->lineOf($parsed['lines'], $unitId);
        self::assertStringContainsString('<g id="2">guide</g>', (string) $line->source, 'A tag of the source is a `g` placeholder.');
        self::assertStringContainsString('<ph id="v1">{{globals.site_name}}</ph>', (string) $line->source, 'The variable is a `ph` placeholder the translator must keep.');
        self::assertStringContainsString('<g id="2">Leitfaden</g>', (string) $line->target, 'The German text carries the same tags.');
        self::assertStringContainsString('<ph id="v1">{{globals.site_name}}</ph>', (string) $line->target, 'And the same variable.');
        self::assertStringNotContainsString('<strong>', $export['content'], 'The tags of the stored HTML are not markup of the file.');
        self::assertStringNotContainsString('href=', $export['content'], 'The attributes of a tag stay out of the file: the translator can not change them.');

        // The file comes back unchanged: nothing to apply
        $preview = $this->service(TranslationImportService::class)->preview($this->upload($export['content'], 'unchanged.xlf'));
        self::assertSame('unchanged', $this->previewLine($preview, $unitId)['status'] ?? null);

        // The translator improves the words and keeps the tags and the variable
        $improved = '<p>Lesen Sie bitte unseren <a href="https://example.org/guide?a=1&amp;b=2" target="_blank" rel="noopener">Leitfaden</a>&nbsp;und besuchen Sie <strong>{{globals.site_name}}</strong>!</p>';
        $returned = $this->returnedFile($unitId, $improved);
        $applied = $this->service(TranslationImportService::class)->apply($this->upload($returned, 'improved.xlf'), [], null);

        self::assertSame(1, $applied['saved']);
        self::assertSame($improved, $this->stored($world['sectionId'], self::GERMAN), 'The tags and the variable come back as the editor\'s own bytes.');
        self::assertSame(self::ENGLISH_HTML, $this->stored($world['sectionId'], self::ENGLISH), 'The source is untouched.');
    }

    public function testAGermanTranslationThatDropsTheVariableIsRefusedOnImportAndNothingIsWritten(): void
    {
        $world = $this->world('qa_rtv_variable');
        $unitId = TranslationUnitId::text(TranslationKind::SECTION, $world['sectionId'], 'text');
        $dropped = '<p>Lesen Sie unseren <a href="https://example.org/guide?a=1&amp;b=2" target="_blank" rel="noopener">Leitfaden</a>&nbsp;und besuchen Sie <strong>uns</strong>.</p>';
        $returned = $this->returnedFile($unitId, $dropped);
        $importer = $this->service(TranslationImportService::class);

        $line = $this->previewLine($importer->preview($this->upload($returned, 'dropped.xlf')), $unitId);
        self::assertSame('refused', $line['status'] ?? null);
        self::assertSame(TranslationRefusal::VARIABLES_MISMATCH, $line['reason'] ?? null, 'The preview warns about the dropped variable.');

        $applied = $importer->apply($this->upload($returned, 'dropped.xlf'), [], null);
        self::assertSame(0, $applied['saved']);
        self::assertGreaterThanOrEqual(1, $applied['refused']);
        self::assertSame(self::GERMAN_HTML, $this->stored($world['sectionId'], self::GERMAN), 'The German text was not changed.');
    }

    public function testAGermanTranslationThatDropsATagIsRefusedOnImport(): void
    {
        $world = $this->world('qa_rtv_tag');
        $unitId = TranslationUnitId::text(TranslationKind::SECTION, $world['sectionId'], 'text');
        $dropped = '<p>Lesen Sie unseren Leitfaden&nbsp;und besuchen Sie <strong>{{globals.site_name}}</strong>.</p>';
        $returned = $this->returnedFile($unitId, $dropped);
        $importer = $this->service(TranslationImportService::class);

        $line = $this->previewLine($importer->preview($this->upload($returned, 'tag.xlf')), $unitId);
        self::assertSame('refused', $line['status'] ?? null);
        self::assertSame(TranslationRefusal::TAGS_MISMATCH, $line['reason'] ?? null);

        $importer->apply($this->upload($returned, 'tag.xlf'), [], null);
        self::assertSame(self::GERMAN_HTML, $this->stored($world['sectionId'], self::GERMAN));
    }

    public function testTheRenderInterpolatesTheFieldsTheContractListsAndNoOthers(): void
    {
        $page = $this->translationPages()->createPage('qa_rtv_list', true);
        $values = $this->service(FieldValueStore::class);
        $pages = $this->translationPages();
        $pages->setPageField($page, 'title', 'Titel {{globals.site_name}}', self::GERMAN);
        $pages->setPageField($page, 'description', 'Beschreibung {{globals.site_name}}', self::GERMAN);

        $select = $pages->createSection('qa_rtv_list_select', 'select');
        $pages->linkSectionToPage($page, $select, 10);
        $selectId = (int) $select->getId();
        // a text field, a plain property, a setting and the label of an option
        $pages->setSectionField($select, 'label', 'Wahl {{globals.site_name}}', self::GERMAN);
        $pages->setSectionField($select, 'name', 'name_{{globals.css_class}}');
        $pages->setSectionField($select, 'css', 'qa-{{globals.css_class}}');
        $pages->setSectionField($select, 'options', '[{"value":"a"}]', self::GERMAN);
        $values->writeSectionItemText($selectId, 'options', 'a', null, self::GERMAN, 'Alpha {{globals.css_class}}');

        $payload = $this->render($page, self::GERMAN);
        $section = $this->sectionsOf($payload)[0];

        self::assertSame('Wahl Praxis &lt;Nord&gt; &amp; Süd', self::asArray($section['label'] ?? null)['content'] ?? null, 'A text field is interpolated.');
        self::assertSame('name_nord', self::asArray($section['name'] ?? null)['content'] ?? null, 'A plain property (a string field) is interpolated.');
        self::assertSame('qa-nord', $section['css'] ?? null, 'The setting css is interpolated.');
        $options = json_decode(self::asString(self::asArray($section['options'] ?? null)['content'] ?? null), true);
        self::assertSame([['value' => 'a', 'label' => 'Alpha nord']], $options, 'The label of an option is part of the filled property and is interpolated with it, as the labels were before.');

        $pagePayload = $payload['page'] ?? null;
        self::assertIsArray($pagePayload);
        self::assertSame('Titel {{globals.site_name}}', $pagePayload['title'] ?? null, 'A page field is not interpolated.');
        self::assertSame('Beschreibung {{globals.site_name}}', $pagePayload['description'] ?? null);
    }

    // -- helpers ----------------------------------------------------------------------------------------------------

    /**
     * A page with one text section, written the way the editor saves it: English (the default language) and German.
     *
     * @return array{page: Page, section: Section, pageId: int, sectionId: int}
     */
    private function world(string $keyword): array
    {
        $page = $this->translationPages()->createPage($keyword, true);
        $section = $this->translationPages()->createSection($keyword . '_text', 'text');
        $this->translationPages()->linkSectionToPage($page, $section, 10);

        $textField = $this->field('text');
        foreach ([self::ENGLISH => self::ENGLISH_HTML, self::GERMAN => self::GERMAN_HTML] as $languageId => $html) {
            $this->service(AdminSectionService::class)->updateSection(
                (int) $page->getId(),
                (int) $section->getId(),
                null,
                [['fieldId' => $textField->getId(), 'languageId' => $languageId, 'value' => $html]],
                [],
            );
        }

        return ['page' => $page, 'section' => $section, 'pageId' => (int) $page->getId(), 'sectionId' => (int) $section->getId()];
    }

    /** @return array<string, mixed> the draft of the page the way a visitor's client gets it, in one language */
    private function render(Page $page, int $languageId): array
    {
        $cache = $this->service(CacheService::class);
        foreach ([CacheService::CATEGORY_PAGES, CacheService::CATEGORY_SECTIONS] as $category) {
            $cache->withCategory($category)->invalidateCategory();
        }
        $this->service(GlobalVariableService::class)->reset();
        $payload = $this->service(PagePayloadBuilder::class)->serveDraftVersion((int) $page->getId(), $languageId, $page);
        return self::asArray(json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<array<string, mixed>>
     */
    private function sectionsOf(array $payload): array
    {
        $page = self::asArray($payload['page'] ?? null);

        return array_map(
            static fn (mixed $section): array => self::asArray($section),
            self::asList($page['sections'] ?? null),
        );
    }

    /** @param array<string, mixed> $payload */
    private function textFieldOf(array $payload): string
    {
        $section = $this->sectionsOf($payload)[0] ?? null;
        self::assertIsArray($section);
        $field = $section['text'] ?? null;
        self::assertIsArray($field);
        self::assertIsString($field['content'] ?? null);

        return $field['content'];
    }

    private function stored(int $sectionId, int $languageId): ?string
    {
        $content = $this->em->getConnection()->fetchOne(
            "SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = ? AND text_key = 'text' AND id_languages = ?",
            [$sectionId, $languageId],
        );

        return is_string($content) ? $content : null;
    }

    /**
     * An XLIFF file as a translator returns it: the line of one unit with the German text as given, the rest as exported.
     */
    private function returnedFile(string $unitId, string $german): string
    {
        $export = $this->service(TranslationExportService::class)->export(self::GERMAN, TranslationExportService::FORMAT_XLIFF, TranslationKind::SECTION, TranslationReader::STATUS_ALL);
        $parsed = (new XliffTranslationReader())->read($export['content']);
        $line = $this->lineOf($parsed['lines'], $unitId);

        // The writer takes the stored values (HTML) and writes the placeholders itself
        return (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], [new TranslationExchangeLine(
            $line->unitId,
            $line->kind,
            $line->itemLabel,
            $line->context,
            $line->format,
            self::ENGLISH_HTML,
            $german,
            $line->sourceHash,
            $line->targetHash,
            $line->fieldType,
        )]);
    }

    /**
     * @param list<TranslationExchangeLine> $lines
     */
    private function lineOf(array $lines, string $unitId): TranslationExchangeLine
    {
        foreach ($lines as $line) {
            if ($line->unitId === $unitId) {
                return $line;
            }
        }
        self::fail('The export has no line for ' . $unitId);
    }

    /**
     * @param array<string, mixed> $preview
     *
     * @return array<string, mixed>
     */
    private function previewLine(array $preview, string $unitId): array
    {
        foreach (self::asList($preview['lines'] ?? null) as $line) {
            $line = self::asArray($line);
            if (($line['unit_id'] ?? null) === $unitId) {
                return $line;
            }
        }
        self::fail('The preview has no line for ' . $unitId);
    }

    private function upload(string $contents, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'qa_rtv_');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field);

        return $field;
    }

    /**
     * Stores the global values (owner `global` of the text store) through their service: every earlier value goes,
     * then each variable is written in each language.
     *
     * @param array<int, array<string, string>> $valuesByLanguage language id => variable => value
     */
    private function storeGlobalValues(array $valuesByLanguage): void
    {
        $globals = $this->service(GlobalVariableService::class);
        $entries = [];
        $languageIds = array_map(static fn (mixed $id): int => self::coerceInt($id), $this->service(EntityManagerInterface::class)->getConnection()->fetchFirstColumn('SELECT id FROM languages'));
        foreach ($globals->names() as $name) {
            foreach ($languageIds as $languageId) {
                $entries[] = ['key' => $name, 'language_id' => $languageId, 'content' => null];
            }
        }
        foreach ($valuesByLanguage as $languageId => $values) {
            foreach ($values as $name => $value) {
                $entries[] = ['key' => $name, 'language_id' => $languageId, 'content' => $value];
            }
        }
        if ($entries !== []) {
            $globals->writeEntries($entries);
        }
        $this->markCmsDefaultLanguageChanged();
    }
}

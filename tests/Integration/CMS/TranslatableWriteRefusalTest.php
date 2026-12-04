<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\Field;
use App\Entity\Language;
use App\Exception\ServiceException;
use App\Service\CMS\Admin\AdminNavigationService;
use App\Service\CMS\Admin\NavigationExportImportService;
use App\Service\CMS\Admin\PageExportImportService;
use App\Service\CMS\Admin\PageFieldService;
use App\Service\CMS\Admin\SectionExportImportService;
use App\Service\CMS\Admin\SectionFieldService;
use App\Service\CMS\DataService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\Translation\TranslatableWriteGuard;
use App\Service\Core\LookupService;
use App\Service\Revision\RevisionJournal;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Contract C10: translatable text is never stored under the language-independent row (language id 1, locale `all`).
 * Every write path of such text refuses it, with `400 language_independent_not_translatable`, before it writes, so a
 * refusal changes nothing; the same paths still store a property (`display = 0`) and a plain record value under id 1.
 *
 * One test per write path: a menu item (builder and Translations screen), an action text, a page field, a section field,
 * a cell of a translatable column, and the three bundle imports (sections, pages, navigation).
 */
#[Group('integration')]
final class TranslatableWriteRefusalTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    private const REAL_LOCALE_DE = 'de-CH';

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

    // -- the write paths -------------------------------------------------------------------------------------------

    public function testAMenuItemTakesNoTextUnderTheLanguageIndependentRow(): void
    {
        $navigation = $this->service(AdminNavigationService::class);
        $journal = $this->service(RevisionJournal::class);
        $itemsBefore = $this->rowsIn('navigation_menu_items');

        // The builder: a new item whose label is under id 1 is not stored at all.
        $refused = $this->assertRefused(fn () => $navigation->createMenuItem(LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER, [
            'item_type' => 'group',
            'translations' => [['language_id' => Language::INDEPENDENT_ID, 'label' => 'QA independent']],
        ]));
        self::assertSame(TranslatableWriteGuard::CODE, $refused->getData()['code'] ?? null);
        self::assertSame($itemsBefore, $this->rowsIn('navigation_menu_items'), 'A refused create stores no item.');

        // The builder: a save with one text under id 1 changes none of the item's texts and records no revision.
        $itemId = $this->menuWorld('QA Rechtliches')['itemId'];
        $textsBefore = $this->menuTexts($itemId);
        $versionBefore = $journal->currentVersion('navigation_item', $itemId);
        $this->assertRefused(fn () => $navigation->updateMenuItem($itemId, ['translations' => [
            ['language_id' => self::SOURCE, 'label' => 'QA Rechtliches'],
            ['language_id' => Language::INDEPENDENT_ID, 'label' => 'QA independent'],
        ]]));
        self::assertSame($textsBefore, $this->menuTexts($itemId));
        self::assertSame($versionBefore, $journal->currentVersion('navigation_item', $itemId));

        // The Translations screen's own write of one text.
        foreach (['label', 'description', 'aria_label'] as $field) {
            $this->assertRefused(fn () => $navigation->writeMenuItemTexts($itemId, Language::INDEPENDENT_ID, [$field => 'QA independent']));
        }
        self::assertSame($textsBefore, $this->menuTexts($itemId));
        self::assertSame($versionBefore, $journal->currentVersion('navigation_item', $itemId));

        // An empty text under id 1 only clears: it is allowed, and there is nothing to clear here.
        $navigation->writeMenuItemTexts($itemId, Language::INDEPENDENT_ID, ['label' => '']);
        self::assertSame($textsBefore, $this->menuTexts($itemId));

        // A real language still saves.
        $navigation->writeMenuItemTexts($itemId, self::TARGET, ['label' => 'QA Legal']);
        self::assertSame('QA Legal', $this->menuTexts($itemId)[self::TARGET] ?? null);
    }

    public function testAnActionTextTakesNoTextUnderTheLanguageIndependentRow(): void
    {
        $world = $this->actionWorld('qa_li_action', 'qa_li_block', 'qa_li_job');
        $key = $this->textKeyOf($world['subject']);
        $journal = $this->service(RevisionJournal::class);
        $versionBefore = $journal->currentVersion('action', $world['actionId']);
        $textsBefore = $this->actionTexts($world['actionId']);

        $this->assertRefused(fn () => $this->asAdmin()->updateAction($world['actionId'], [
            'translations' => [['id_languages' => Language::INDEPENDENT_ID, 'translation_key' => $key, 'content' => 'QA independent']],
        ]));
        self::assertSame($textsBefore, $this->actionTexts($world['actionId']), 'A refused save changes no text.');
        self::assertSame($versionBefore, $journal->currentVersion('action', $world['actionId']), 'A refused save is no new version.');

        // A real language still saves.
        $this->asAdmin()->updateAction($world['actionId'], [
            'translations' => [['id_languages' => self::TARGET, 'translation_key' => $key, 'content' => 'Subject']],
        ]);
        self::assertSame('Subject', $this->actionTexts($world['actionId'])[self::TARGET . '|' . $key] ?? null);
    }

    public function testAPageFieldTakesNoTextUnderTheLanguageIndependentRowButStoresAProperty(): void
    {
        $world = $this->pageWorld('qa_li_page');
        $service = $this->service(PageFieldService::class);
        $title = $this->fieldId('title');
        self::assertTrue($this->field('title')->isDisplay(), 'The title of a page is translatable text.');

        $this->assertRefused(fn () => $service->updatePageFields($world['page'], [
            ['fieldId' => $title, 'languageId' => Language::INDEPENDENT_ID, 'content' => 'QA independent'],
        ]));
        self::assertNull($this->pageFieldContent($world['pageId'], $title, Language::INDEPENDENT_ID), 'No text row under id 1.');
        self::assertSame('Titel', $this->pageFieldContent($world['pageId'], $title, self::SOURCE), 'The German title is as it was.');

        // A real language still saves.
        $service->updatePageFields($world['page'], [['fieldId' => $title, 'languageId' => self::TARGET, 'content' => 'Title']]);
        self::assertSame('Title', $this->pageFieldContent($world['pageId'], $title, self::TARGET));

        // A property (`display = 0`) on the content page type lives under id 1 and still saves.
        $openInModal = $this->fieldId('open_in_modal');
        self::assertFalse($this->field('open_in_modal')->isDisplay());
        $service->updatePageFields($world['page'], [['fieldId' => $openInModal, 'languageId' => Language::INDEPENDENT_ID, 'content' => '1']]);
        self::assertSame('1', $this->pageFieldContent($world['pageId'], $openInModal, Language::INDEPENDENT_ID), 'A property under id 1 still saves.');
    }

    public function testASectionFieldTakesNoTextUnderTheLanguageIndependentRowButStoresAProperty(): void
    {
        $world = $this->pageWorld('qa_li_section');
        $service = $this->service(SectionFieldService::class);
        $text = $this->fieldId('text');
        $align = $this->fieldId('text_align');
        self::assertTrue($this->field('text')->isDisplay());
        self::assertFalse($this->field('text_align')->isDisplay());

        // The content list.
        $this->assertRefused(fn () => $service->updateSectionFields($world['section'], [
            ['fieldId' => $text, 'languageId' => Language::INDEPENDENT_ID, 'value' => 'QA independent'],
        ], []));
        // The property list writes under id 1 by definition: a translatable field that arrives there is refused too.
        $this->assertRefused(fn () => $service->updateSectionFields($world['section'], [], [
            ['fieldId' => $text, 'value' => 'QA independent'],
        ]));
        self::assertNull($this->sectionFieldContent($world['sectionId'], $text, Language::INDEPENDENT_ID), 'No text row under id 1.');
        self::assertSame('Hallo Welt', $this->sectionFieldContent($world['sectionId'], $text, self::SOURCE), 'The German text is as it was.');

        // A real language still saves.
        $service->updateSectionFields($world['section'], [['fieldId' => $text, 'languageId' => self::TARGET, 'value' => 'Hello world']], []);
        self::assertSame('Hello world', $this->sectionFieldContent($world['sectionId'], $text, self::TARGET));

        // A property still saves under id 1.
        $service->updateSectionFields($world['section'], [], [['fieldId' => $align, 'value' => 'center']]);
        self::assertSame('center', $this->sectionFieldContent($world['sectionId'], $align, Language::INDEPENDENT_ID), 'A property under id 1 still saves.');
    }

    public function testACellOfATranslatableColumnTakesNoTextUnderTheLanguageIndependentRow(): void
    {
        $world = $this->recordWorld('qa_li_record');
        $data = $this->service(DataService::class);
        $column = $world['columnKey'];
        $rowsBefore = $this->rowsIn('data_rows', 'id_data_tables = ' . $world['tableId']);
        $version = $this->recordVersion($world['rowId']);

        // A change of the record.
        $this->assertRefused(fn () => $data->saveData(
            $world['tableName'],
            [$column => [['language_id' => Language::INDEPENDENT_ID, 'value' => 'QA independent']]],
            LookupService::TRANSACTION_BY_BY_USER,
            ['record_id' => $world['rowId']],
            false,
            null,
            RecordWriteContext::translation($version),
        ));
        self::assertNull($this->cell($world['rowId'], $column, Language::INDEPENDENT_ID), 'No cell under id 1.');
        self::assertSame($version, $this->recordVersion($world['rowId']), 'A refused save is no new version.');

        // A new record.
        $this->assertRefused(fn () => $data->saveData(
            $world['tableName'],
            [$column => [['language_id' => Language::INDEPENDENT_ID, 'value' => 'QA independent']]],
            LookupService::TRANSACTION_BY_BY_USER,
            null,
            false,
        ));
        self::assertSame($rowsBefore, $this->rowsIn('data_rows', 'id_data_tables = ' . $world['tableId']), 'A refused create stores no record.');

        // A real language still saves.
        $data->saveData(
            $world['tableName'],
            [$column => [['language_id' => self::TARGET, 'value' => 'Hello record']]],
            LookupService::TRANSACTION_BY_BY_USER,
            ['record_id' => $world['rowId']],
            false,
            null,
            RecordWriteContext::translation($version),
        );
        self::assertSame('Hello record', $this->cell($world['rowId'], $column, self::TARGET));
        self::assertSame($version + 1, $this->recordVersion($world['rowId']), 'A real language is a new version of the record.');
    }

    public function testAPlainRecordValueStillStoresUnderTheLanguageIndependentRow(): void
    {
        $tableName = 'qa_li_plain';
        $world = $this->recordWorld($tableName);
        $data = $this->service(DataService::class);

        $data->saveData(
            $tableName,
            ['qa_plain' => 'abc'],
            LookupService::TRANSACTION_BY_BY_USER,
            ['record_id' => $world['rowId']],
            false,
            null,
            RecordWriteContext::translation($this->recordVersion($world['rowId'])),
        );

        self::assertSame('abc', $this->cell($world['rowId'], 'qa_plain', Language::INDEPENDENT_ID), 'A plain value is language-independent and keeps its place.');
    }

    // -- the bundle imports ----------------------------------------------------------------------------------------

    public function testASectionBundleWithTextUnderTheLanguageIndependentLocaleIsRefusedWhole(): void
    {
        $world = $this->pageWorld('qa_li_section_bundle');
        $import = $this->service(SectionExportImportService::class);
        $sectionsBefore = $this->rowsIn('rel_pages_sections', 'id_pages = ' . $world['pageId']);

        $refused = $this->assertRefused(fn () => $import->importSectionsToPage($world['pageId'], [[
            'style_name' => 'text',
            'fields' => [
                'text' => [Language::INDEPENDENT_LOCALE => ['content' => 'QA independent']],
                'text_align' => [Language::INDEPENDENT_LOCALE => ['content' => 'center']],
            ],
        ]]));
        $errors = $refused->getData()['errors'] ?? null;
        self::assertIsArray($errors);
        $types = [];
        foreach ($errors as $error) {
            $types[] = self::asString(self::asArray($error)['type'] ?? null);
        }
        self::assertSame([TranslatableWriteGuard::CODE], array_values(array_unique($types)), 'The import names the text, not the property.');
        self::assertSame($sectionsBefore, $this->rowsIn('rel_pages_sections', 'id_pages = ' . $world['pageId']), 'A refused import adds no section.');

        // The same bundle with the text in a real language, and the property under `all`, imports.
        $import->importSectionsToPage($world['pageId'], [[
            'style_name' => 'text',
            'fields' => [
                'text' => [self::REAL_LOCALE_DE => ['content' => 'Hallo']],
                'text_align' => [Language::INDEPENDENT_LOCALE => ['content' => 'center']],
            ],
        ]]);
        self::assertSame($sectionsBefore + 1, $this->rowsIn('rel_pages_sections', 'id_pages = ' . $world['pageId']));
    }

    public function testAPageBundleWithTextUnderTheLanguageIndependentLocaleIsRefusedWhole(): void
    {
        $world = $this->pageWorld('qa_li_page_bundle');
        $import = $this->service(PageExportImportService::class);
        $bundle = $import->exportBundle([$world['pageId']]);

        $good = $this->pageBundleCopy($bundle, 'qa_li_page_bundle_good');
        self::assertSame(true, $import->validateImport($good)['valid'], 'The bundle with a real language is valid.');

        $bad = $this->pageBundleCopy($bundle, 'qa_li_page_bundle_bad', Language::INDEPENDENT_LOCALE);
        $validation = $import->validateImport($bad);
        self::assertFalse($validation['valid']);
        $codes = array_column($validation['issues'], 'code');
        self::assertContains(TranslatableWriteGuard::CODE, $codes, 'The validation names the text under the language-independent locale.');

        $refused = $this->assertRefused(fn () => $import->importBundle($bad));
        $issues = $refused->getData()['issues'] ?? null;
        self::assertIsArray($issues);
        self::assertNotEmpty($issues);
        self::assertSame(0, $this->rowsIn('pages', "keyword = 'qa_li_page_bundle_bad'"), 'A refused import creates no page.');

        // The good copy imports.
        $import->importBundle($good);
        self::assertSame(1, $this->rowsIn('pages', "keyword = 'qa_li_page_bundle_good'"));
    }

    public function testANavigationBundleWithTextUnderTheLanguageIndependentLocaleIsRefusedWhole(): void
    {
        $import = $this->service(NavigationExportImportService::class);
        $options = ['menu_policies' => [LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER => NavigationExportImportService::POLICY_APPEND]];
        $itemsBefore = $this->rowsIn('navigation_menu_items');

        $bad = $this->navigationBundle(Language::INDEPENDENT_LOCALE);
        $validation = $import->validateImport($bad, $options);
        self::assertFalse($validation['valid']);
        self::assertContains(TranslatableWriteGuard::CODE, array_column($validation['issues'], 'code'));

        $refused = $this->assertRefused(fn () => $import->importBundle($bad, $options));
        self::assertNotEmpty($refused->getData()['issues'] ?? null, 'The refusal lists the items.');
        self::assertSame($itemsBefore, $this->rowsIn('navigation_menu_items'), 'A refused import creates no item.');

        // With a real language the same bundle imports.
        $good = $this->navigationBundle(self::REAL_LOCALE_DE);
        $validation = $import->validateImport($good, $options);
        self::assertTrue($validation['valid'], json_encode($validation['issues'], JSON_THROW_ON_ERROR));
        $import->importBundle($good, $options);
        self::assertSame($itemsBefore + 1, $this->rowsIn('navigation_menu_items'));
    }

    // -- helpers ---------------------------------------------------------------------------------------------------

    /**
     * @return ServiceException the refusal, after the checks every refusal of C10 shares
     */
    private function assertRefused(callable $write): ServiceException
    {
        try {
            $write();
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
            self::assertSame(TranslatableWriteGuard::CODE, $e->getMessage());
            self::assertSame(TranslatableWriteGuard::CODE, $e->getData()['code'] ?? null);

            return $e;
        }
        self::fail('The write was not refused: translatable text under the language-independent row.');
    }

    private function rowsIn(string $table, string $where = '1 = 1'): int
    {
        return self::coerceInt($this->db()->fetchOne("SELECT COUNT(*) FROM {$table} WHERE {$where}"));
    }

    /**
     * @return array<int, string|null> label by language
     */
    private function menuTexts(int $itemId): array
    {
        $texts = [];
        foreach ($this->db()->fetchAllAssociative(
            'SELECT id_languages, label FROM navigation_menu_item_translations WHERE id_navigation_menu_items = ? ORDER BY id_languages',
            [$itemId],
        ) as $row) {
            $texts[self::coerceInt($row['id_languages'])] = $row['label'] === null ? null : self::coerceString($row['label']);
        }

        return $texts;
    }

    /**
     * @return array<string, string> content by `language|translation key`
     */
    private function actionTexts(int $actionId): array
    {
        $texts = [];
        foreach ($this->db()->fetchAllAssociative(
            'SELECT id_languages, translation_key, content FROM action_translations WHERE id_actions = ?',
            [$actionId],
        ) as $row) {
            $texts[self::coerceInt($row['id_languages']) . '|' . self::coerceString($row['translation_key'])] = self::coerceString($row['content']);
        }
        ksort($texts);

        return $texts;
    }

    private function textKeyOf(string $unitId): string
    {
        return substr($unitId, (int) strrpos($unitId, ':') + 1);
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field, "The field {$name} exists.");

        return $field;
    }

    private function fieldId(string $name): int
    {
        return (int) $this->field($name)->getId();
    }

    private function pageFieldContent(int $pageId, int $fieldId, int $languageId): ?string
    {
        $value = $this->db()->fetchOne(
            'SELECT content FROM pages_fields_translation WHERE id_pages = ? AND id_fields = ? AND id_languages = ?',
            [$pageId, $fieldId, $languageId],
        );

        return $value === false ? null : self::coerceString($value);
    }

    private function sectionFieldContent(int $sectionId, int $fieldId, int $languageId): ?string
    {
        $value = $this->db()->fetchOne(
            'SELECT content FROM sections_fields_translation WHERE id_sections = ? AND id_fields = ? AND id_languages = ?',
            [$sectionId, $fieldId, $languageId],
        );

        return $value === false ? null : self::coerceString($value);
    }

    /** The version a person sees on the record: the counter of the row, the one a save has to name. */
    private function recordVersion(int $rowId): int
    {
        return self::coerceInt($this->db()->fetchOne('SELECT version FROM data_rows WHERE id = ?', [$rowId]));
    }

    private function cell(int $rowId, string $columnKey, int $languageId): ?string
    {
        $value = $this->db()->fetchOne(
            'SELECT cell.`value` FROM data_cells cell INNER JOIN data_cols col ON col.id = cell.id_data_cols'
            . ' WHERE cell.id_data_rows = ? AND col.field_key = ? AND cell.id_languages = ?',
            [$rowId, $columnKey, $languageId],
        );

        return $value === false ? null : self::coerceString($value);
    }

    /**
     * An exported page bundle, renamed to a new page keyword, with the text of the page's translatable fields in the
     * given locale (the locale it was exported with when null).
     *
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private function pageBundleCopy(array $bundle, string $keyword, ?string $textLocale = null): array
    {
        $pages = is_array($bundle['pages'] ?? null) ? $bundle['pages'] : [];
        $page = is_array($pages[0] ?? null) ? $pages[0] : [];
        // The url and the routes of a page are its keyword with hyphens.
        $oldPath = str_replace('_', '-', self::coerceString($page['keyword'] ?? ''));
        $newPath = str_replace('_', '-', $keyword);
        $page['keyword'] = $keyword;
        if (is_string($page['url'] ?? null)) {
            $page['url'] = str_replace($oldPath, $newPath, $page['url']);
        }
        $routes = $page['routes'] ?? null;
        if (is_array($routes)) {
            foreach ($routes as $index => $route) {
                if (is_array($route) && is_string($route['path_pattern'] ?? null)) {
                    $route['path_pattern'] = str_replace($oldPath, $newPath, $route['path_pattern']);
                    $routes[$index] = $route;
                }
            }
            $page['routes'] = $routes;
        }
        $fields = $page['fields'] ?? null;
        if ($textLocale !== null && is_array($fields)) {
            foreach ($fields as $fieldIndex => $field) {
                $translations = is_array($field) ? ($field['translations'] ?? null) : null;
                if (!is_array($field) || ($field['display'] ?? false) !== true || !is_array($translations)) {
                    continue;
                }
                foreach ($translations as $translationIndex => $translation) {
                    if (is_array($translation)) {
                        $translation['language_code'] = $textLocale;
                        $translations[$translationIndex] = $translation;
                    }
                }
                $field['translations'] = $translations;
                $fields[$fieldIndex] = $field;
            }
            $page['fields'] = $fields;
        }
        $bundle['pages'] = [$page];

        return $bundle;
    }

    /**
     * @return array<string, mixed>
     */
    private function navigationBundle(string $locale): array
    {
        return [
            'format' => NavigationExportImportService::BUNDLE_FORMAT,
            'version' => NavigationExportImportService::BUNDLE_VERSION,
            'menus' => [
                LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER => [
                    'items' => [[
                        'ref' => 'qa-li-group',
                        'parent_ref' => null,
                        'item_type' => 'group',
                        'position' => 10,
                        'is_active' => true,
                        'translations' => [['locale' => $locale, 'label' => 'QA Gruppe']],
                    ]],
                ],
            ],
        ];
    }
}

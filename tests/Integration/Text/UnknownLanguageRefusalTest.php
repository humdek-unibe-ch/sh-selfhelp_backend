<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Field;
use App\Entity\Page;
use App\Exception\ServiceException;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\Admin\PageFieldService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Text\TextStore;
use App\Tests\Support\Factories\DataGridFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A text is written in a language that exists, or not at all (the text store has no language-independent row any more,
 * so a text without a language would belong to nobody): a section text, a page text and a per-language value of a
 * record cell that name no language answer `400 language_unknown` before anything is written, and a text or a property
 * sent in the wrong list of a section save is refused (`400 field_is_property`, `400 field_is_text`). The CMS default
 * language is a language of the install too: a value that is no language is refused (`400`).
 */
#[Group('text-store')]
final class UnknownLanguageRefusalTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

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

    // -- section ----------------------------------------------------------------------------------------------------

    public function testASectionTextNamesALanguageThatExists(): void
    {
        $world = $this->pageWorld('qa_ul_section');
        $text = $this->field('text');

        foreach ([0, 99999] as $languageId) {
            try {
                $this->service(AdminSectionService::class)->updateSection(
                    $world['pageId'],
                    $world['sectionId'],
                    null,
                    [['fieldId' => $text->getId(), 'languageId' => $languageId, 'value' => 'Ghost']],
                    [],
                );
                self::fail('A section text was saved for the language ' . $languageId . '.');
            } catch (ServiceException $e) {
                self::assertSame(400, $e->getCode(), 'language ' . $languageId);
                self::assertSame('language_unknown', $e->getData()['code'] ?? null, 'language ' . $languageId);
                self::assertSame($languageId, $e->getData()['language_id'] ?? null, 'language ' . $languageId);
            }
        }

        self::assertSame(
            ['text' => [self::SOURCE => 'Hallo Welt']],
            $this->service(TextStore::class)->all(TextStore::OWNER_SECTION, [$world['sectionId']])[$world['sectionId']] ?? [],
            'The refused saves wrote nothing: one German text, no other language.',
        );
    }

    public function testATextGoesInTheContentFieldsAndAPropertyInThePropertyFields(): void
    {
        $world = $this->pageWorld('qa_ul_lists');
        $text = $this->field('text');
        $css = $this->field('css');

        try {
            $this->service(AdminSectionService::class)->updateSection(
                $world['pageId'],
                $world['sectionId'],
                null,
                [['fieldId' => $css->getId(), 'languageId' => self::SOURCE, 'value' => 'px-4']],
                [],
            );
            self::fail('A property was saved as a text.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('field_is_property', $e->getData()['code'] ?? null);
            self::assertSame('css', $e->getData()['field'] ?? null);
        }

        try {
            $this->service(AdminSectionService::class)->updateSection(
                $world['pageId'],
                $world['sectionId'],
                null,
                [],
                [['fieldId' => $text->getId(), 'value' => 'Ghost']],
            );
            self::fail('A text was saved as a property.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('field_is_text', $e->getData()['code'] ?? null);
            self::assertSame('text', $e->getData()['field'] ?? null);
        }

        self::assertSame(
            ['text' => [self::SOURCE => 'Hallo Welt']],
            $this->service(TextStore::class)->all(TextStore::OWNER_SECTION, [$world['sectionId']])[$world['sectionId']] ?? [],
        );
        self::assertSame(
            0,
            self::coerceInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM section_properties WHERE id_sections = ?', [$world['sectionId']])),
            'The refused saves stored no property.',
        );
    }

    // -- page -------------------------------------------------------------------------------------------------------

    public function testAPageTextNeedsALanguageThatExists(): void
    {
        $world = $this->pageWorld('qa_ul_page');
        $title = $this->field('title');

        foreach ([['label' => 'no language', 'language' => null, 'echoed' => 0], ['label' => 'unknown language', 'language' => 99999, 'echoed' => 99999]] as $case) {
            $entry = ['fieldId' => $title->getId(), 'content' => 'Ghost'];
            if ($case['language'] !== null) {
                $entry['languageId'] = $case['language'];
            }
            try {
                $this->service(PageFieldService::class)->updatePageFields($world['page'], [$entry]);
                self::fail('A page title was saved with ' . $case['label'] . '.');
            } catch (ServiceException $e) {
                self::assertSame(400, $e->getCode(), $case['label']);
                self::assertSame('language_unknown', $e->getData()['code'] ?? null, $case['label']);
                self::assertSame($case['echoed'], $e->getData()['language_id'] ?? null, $case['label']);
            }
        }

        self::assertSame(
            ['title' => [self::SOURCE => 'Titel']],
            $this->service(TextStore::class)->all(TextStore::OWNER_PAGE, [$world['pageId']])[$world['pageId']] ?? [],
            'The refused saves wrote nothing: the German title stands alone.',
        );
    }

    // -- the CMS default language -------------------------------------------------------------------------------------

    public function testTheCmsDefaultLanguageNamesALanguageThatExists(): void
    {
        $page = $this->em->getRepository(Page::class)->findOneBy(['keyword' => CmsPreferenceService::SH_CMS_PREFERENCES_KEYWORD]);
        self::assertInstanceOf(Page::class, $page);
        $field = $this->field('default_language_id');

        try {
            $this->service(PageFieldService::class)->updatePageFields($page, [['fieldId' => $field->getId(), 'content' => '99999']]);
            self::fail('A language that does not exist became the CMS default language.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('invalid_default_language', $e->getMessage());
            self::assertStringContainsString('default language', $e->displayText());
        }

        self::assertSame(
            self::SOURCE,
            $this->service(CmsPreferenceService::class)->getEffectiveDefaultLanguageId(),
            'The refused save changed nothing: the default language is still German.',
        );
    }

    // -- record cells -----------------------------------------------------------------------------------------------

    public function testARecordWriteNamesLanguagesThatExistWhenItCreatesOrUpdatesARecord(): void
    {
        $db = $this->em->getConnection();
        $tableId = (new DataGridFactory($db))->table('qa_ul_records', ['title' => 'text']);
        $data = $this->service(DataService::class);

        try {
            $this->save($data, [['language_id' => 99999, 'value' => 'Ghost']]);
            self::fail('A record was created with a value in an unknown language.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('language_unknown', $e->getData()['code'] ?? null);
            self::assertSame(99999, $e->getData()['language_id'] ?? null);
        }
        self::assertSame(0, $this->rowsOf('data_rows', 'id_data_tables', $tableId), 'The refused create left no record.');

        $recordId = $this->save($data, [['language_id' => self::SOURCE, 'value' => 'Apfel']]);
        self::assertSame(1, $this->rowsOf('data_cells', 'id_data_rows', $recordId), 'A value in a language that exists is stored as that language\'s cell.');

        try {
            $this->save($data, [['language_id' => 99999, 'value' => 'Ghost']], $recordId);
            self::fail('A record was updated with a value in an unknown language.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('language_unknown', $e->getData()['code'] ?? null);
        }
        self::assertSame(1, $this->rowsOf('data_cells', 'id_data_rows', $recordId), 'The refused update changed nothing.');
        self::assertSame(
            'Apfel',
            $db->fetchOne('SELECT `value` FROM data_cells WHERE id_data_rows = ?', [$recordId]),
            'The German cell keeps its value.',
        );
    }

    // -- helpers ----------------------------------------------------------------------------------------------------

    /**
     * @param list<array{language_id: int, value: string}> $title the per-language form of the column
     */
    private function save(DataService $data, array $title, ?int $recordId = null): int
    {
        $result = $data->saveData(
            'qa_ul_records',
            ['title' => $title, 'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            LookupService::TRANSACTION_BY_BY_USER,
            $recordId !== null ? ['record_id' => $recordId] : null,
            false,
        );
        self::assertIsInt($result);

        return $result;
    }

    private function rowsOf(string $table, string $column, int $value): int
    {
        return self::coerceInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE ' . $column . ' = ?', [$value]));
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field);

        return $field;
    }
}

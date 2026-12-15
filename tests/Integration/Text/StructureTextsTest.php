<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Field;
use App\Entity\Section;
use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\Translation\Exchange\TranslationExchangeLine;
use App\Service\CMS\Translation\Exchange\TranslationExportService;
use App\Service\CMS\Translation\Exchange\TranslationImportService;
use App\Service\CMS\Translation\Exchange\XliffTranslationReader;
use App\Service\CMS\Translation\Exchange\XliffTranslationWriter;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationSaveService;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\Text\FieldValueStore;
use App\Service\Text\StructureTexts;
use App\Service\Text\TextKey;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The texts inside a structured property, the identity rules of the text store (P1-A6): an option `value` names one
 * answer for as long as it exists, its label is a text under `options.<value>`, and the server never guesses a rename.
 *
 * Proven here: reorder; delete, then add a different value with the same visible label; delete, then re-add the same
 * value (and an exchange line exported before the delete applies to it); an exchange line for a value that no longer
 * exists; `options.A` and `options.a` side by side on MySQL; a key over 191 bytes refuses the save; a text member
 * inside the stored property is refused. The key encoder cases of `tests/fixtures/text-store/key-encoding.json` run in
 * {@see \App\Tests\Unit\Text\TextKeyTest} (PHP) and in `@tpfwb/shared` (`src/texts`).
 */
#[Group('text-store')]
final class StructureTextsTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useGermanAsSource();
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

    // -- identity ---------------------------------------------------------------------------------------------------

    public function testReorderingTheOptionsKeepsEveryTextWithItsOption(): void
    {
        $world = $this->selectWorld('qa_st_reorder', [['a', 'Alpha'], ['b', 'Beta'], ['c', 'Gamma']]);
        $this->label($world['sectionId'], 'c', self::TARGET, 'Gamma EN');

        $this->saveOptions($world['sectionId'], ['c', 'a', 'b']);

        self::assertSame(
            ['options.a' => 'Alpha', 'options.b' => 'Beta', 'options.c' => 'Gamma'],
            $this->sectionTexts($world['sectionId'], self::SOURCE),
            'The German labels stayed with their options.',
        );
        self::assertSame(['options.c' => 'Gamma EN'], $this->sectionTexts($world['sectionId'], self::TARGET));
        self::assertSame(['c', 'a', 'b'], $this->values($world['sectionId']), 'The list holds the new order.');
    }

    public function testADeletedOptionTakesItsTextsAndADifferentValueWithTheSameLabelStartsUntranslated(): void
    {
        $world = $this->selectWorld('qa_st_other', [['a', 'Alpha'], ['b', 'Beta']]);
        $this->label($world['sectionId'], 'b', self::TARGET, 'Beta EN');

        $this->saveOptions($world['sectionId'], ['a']);
        self::assertSame(['options.a' => 'Alpha'], $this->sectionTexts($world['sectionId'], self::SOURCE), 'The texts of the deleted option are gone.');
        self::assertSame([], $this->sectionTexts($world['sectionId'], self::TARGET));

        // A genuinely different answer: a new value that happens to show the same words
        $this->saveOptions($world['sectionId'], ['a', 'x']);
        $this->label($world['sectionId'], 'x', self::SOURCE, 'Beta');

        self::assertSame('Beta', $this->sectionTexts($world['sectionId'], self::SOURCE)['options.x'] ?? null);
        self::assertArrayNotHasKey('options.x', $this->sectionTexts($world['sectionId'], self::TARGET), 'The new option starts untranslated: the old English label did not move to it.');
        $entry = $this->entry(TranslationUnitId::text(TranslationKind::SECTION, $world['sectionId'], 'options.x'));
        self::assertIsArray($entry);
        self::assertTrue($entry['missing'], 'The screen shows the new option as missing in English.');
    }

    public function testReAddingTheSameValueStartsUntranslatedAndALineExportedBeforeTheDeleteAppliesToIt(): void
    {
        $world = $this->selectWorld('qa_st_readd', [['a', 'Alpha'], ['b', 'Beta']]);
        $unitId = TranslationUnitId::text(TranslationKind::SECTION, $world['sectionId'], TextKey::item('options', 'b'));

        // The translator gets the file while English is empty and returns it with the English label
        $returned = $this->returnedFile($unitId, 'Beta EN');

        // Meanwhile the option is deleted and the same value added again with the same German words
        $this->saveOptions($world['sectionId'], ['a']);
        $this->saveOptions($world['sectionId'], ['a', 'b']);
        $this->label($world['sectionId'], 'b', self::SOURCE, 'Beta');
        self::assertSame([], $this->sectionTexts($world['sectionId'], self::TARGET), 'The re-added option starts untranslated.');

        $importer = $this->service(TranslationImportService::class);
        $preview = $importer->preview($this->upload($returned, 'readd.xlf'));
        $line = $this->lineOf($preview, $unitId);
        self::assertContains($line['status'] ?? null, ['new', 'changed'], 'The old line applies normally: it is the same answer.');

        $applied = $importer->apply($this->upload($returned, 'readd.xlf'), [], null);
        self::assertSame(1, $applied['saved']);
        self::assertSame(['options.b' => 'Beta EN'], $this->sectionTexts($world['sectionId'], self::TARGET));
    }

    public function testAnXliffLineForAValueThatNoLongerExistsIsRefusedNotFoundAndNothingElseChanges(): void
    {
        $world = $this->selectWorld('qa_st_gone', [['a', 'Alpha'], ['b', 'Beta']]);
        $unitId = TranslationUnitId::text(TranslationKind::SECTION, $world['sectionId'], TextKey::item('options', 'b'));
        $returned = $this->returnedFile($unitId, 'Beta EN');

        $this->saveOptions($world['sectionId'], ['a']);
        $before = $this->allTexts();

        $importer = $this->service(TranslationImportService::class);
        $preview = $importer->preview($this->upload($returned, 'gone.xlf'));
        $line = $this->lineOf($preview, $unitId);
        self::assertSame('refused', $line['status'] ?? null);
        self::assertSame('not_found', $line['reason'] ?? null, 'The unit does not exist any more (the code of a missing unit).');

        $applied = $importer->apply($this->upload($returned, 'gone.xlf'), [], null);
        self::assertSame(0, $applied['saved']);
        self::assertGreaterThanOrEqual(1, $applied['refused']);
        self::assertSame($before, $this->allTexts(), 'Nothing else changed: no text was written, none was removed.');
    }

    public function testAChangedValueIsANewOptionAndTheOldOnesTextsGo(): void
    {
        $world = $this->selectWorld('qa_st_rename', [['a', 'Alpha'], ['b', 'Beta']]);
        $this->label($world['sectionId'], 'b', self::TARGET, 'Beta EN');

        // The editor shows the value read-only after the first save; a request that changes it is a delete and an add
        $this->saveOptions($world['sectionId'], ['a', 'b2']);

        self::assertSame(['options.a' => 'Alpha'], $this->sectionTexts($world['sectionId'], self::SOURCE), 'The server never guesses a rename: the old texts are not moved to b2.');
        self::assertSame([], $this->sectionTexts($world['sectionId'], self::TARGET));
    }

    // -- keys -------------------------------------------------------------------------------------------------------

    public function testOptionsWhoseValuesDifferOnlyInCaseAreTwoOptionsWithTheirOwnTexts(): void
    {
        $world = $this->selectWorld('qa_st_case', [['A', 'Gross'], ['a', 'klein']]);

        self::assertSame(['options.A' => 'Gross', 'options.a' => 'klein'], $this->sectionTexts($world['sectionId'], self::SOURCE));

        $this->saveOptions($world['sectionId'], ['A']);
        self::assertSame(['options.A' => 'Gross'], $this->sectionTexts($world['sectionId'], self::SOURCE), 'Deleting a removed only the text of a.');
    }

    public function testAValueWithADotOrAPercentSignIsOneItemOfItsOwn(): void
    {
        $world = $this->selectWorld('qa_st_dot', [['a.b', 'Dot'], ['a%2Eb', 'Percent'], ['a', 'Plain']]);

        self::assertSame(
            ['options.a' => 'Plain', 'options.a%252Eb' => 'Percent', 'options.a%2Eb' => 'Dot'],
            $this->sectionTexts($world['sectionId'], self::SOURCE),
        );
        $parsed = TextKey::parseItem('options.a%252Eb');
        self::assertSame('a%2Eb', $parsed['itemId'] ?? null);
    }

    public function testAnOptionValueWhoseKeyIsOver191BytesRefusesTheSave(): void
    {
        $world = $this->selectWorld('qa_st_long', [['a', 'Alpha']]);
        $fits = str_repeat('x', TextKey::MAX_BYTES - strlen('options.'));
        $this->saveOptionsJson($world['sectionId'], json_encode([['value' => 'a'], ['value' => $fits]], JSON_THROW_ON_ERROR));

        $tooLong = $fits . 'x';
        try {
            $this->saveOptionsJson($world['sectionId'], json_encode([['value' => 'a'], ['value' => $tooLong]], JSON_THROW_ON_ERROR));
            self::fail('A value whose key is 192 bytes was saved.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame(TextKey::TOO_LONG, $e->getData()['code'] ?? null);
        }
        self::assertSame(['a', $fits], $this->values($world['sectionId']), 'The refused save changed nothing.');
    }

    // -- the stored property ----------------------------------------------------------------------------------------

    public function testATextMemberInsideTheStoredPropertyIsRefused(): void
    {
        $world = $this->selectWorld('qa_st_inline', [['a', 'Alpha']]);

        try {
            $this->saveOptionsJson($world['sectionId'], '[{"value":"a","label":"Inline"}]');
            self::fail('A label inside the stored property was accepted.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame(StructureTexts::TEXT_IN_STRUCTURE, $e->getData()['code'] ?? null);
            self::assertSame('label', $e->getData()['member'] ?? null);
        }
        self::assertSame(['options.a' => 'Alpha'], $this->sectionTexts($world['sectionId'], self::SOURCE));
    }

    public function testAStructureThatIsNotAListOfItemsWithDistinctIdsIsRefused(): void
    {
        $world = $this->selectWorld('qa_st_shape', [['a', 'Alpha']]);

        foreach ([
            StructureTexts::INVALID_STRUCTURE => '"not a list"',
            StructureTexts::ITEM_ID_MISSING => '[{"value":""}]',
            StructureTexts::ITEM_ID_DUPLICATE => '[{"value":"a"},{"value":"a"}]',
        ] as $code => $json) {
            try {
                $this->saveOptionsJson($world['sectionId'], $json);
                self::fail('The structure ' . $json . ' was accepted.');
            } catch (ServiceException $e) {
                self::assertSame(400, $e->getCode(), $json);
                self::assertSame($code, $e->getData()['code'] ?? null, $json);
            }
        }
        self::assertSame(['a'], $this->values($world['sectionId']));
    }

    public function testTheFourOptionCataloguesAndTheListColumnsDeclareTheirTexts(): void
    {
        $declarations = $this->service(StructureTexts::class)->declarations();

        foreach (['options' => 'value', 'radio_options' => 'value', 'combobox_options' => 'value', 'segmented_control_data' => 'value', 'list_columns' => 'field'] as $field => $id) {
            self::assertSame([['items' => '[*]', 'id' => $id, 'texts' => ['label'], 'named' => false, 'children' => []]], $declarations[$field] ?? null, $field);
        }
    }

    public function testTheRenderFillsTheLabelOfEveryItemFromTheTextsAlongTheChain(): void
    {
        $structures = $this->service(StructureTexts::class);
        $node = [
            'options' => ['content' => '[{"value":"a"},{"value":"b"},{"value":"c.d"}]'],
            'list_columns' => ['content' => '[{"field":"section_9","sortable":true}]'],
        ];

        $structures->fill($node, [
            'options.a' => 'Alpha',
            'options.c%2Ed' => 'Dotted',
            'list_columns.section_9' => 'Name',
        ]);

        self::assertSame(
            [['value' => 'a', 'label' => 'Alpha'], ['value' => 'b'], ['value' => 'c.d', 'label' => 'Dotted']],
            json_decode(self::asString(self::asArray($node['options'])['content'] ?? null), true),
            'An item with no text has no label: the client draws the value.',
        );
        self::assertSame([['field' => 'section_9', 'sortable' => true, 'label' => 'Name']], json_decode(self::asString(self::asArray($node['list_columns'])['content'] ?? null), true));
    }

    // -- the structures of part 2 (P2-A1) ----------------------------------------------------------------------------

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}> field, stored JSON with a text inside, the member
     */
    public static function textsInsideTheStructuresOfPart2(): iterable
    {
        yield 'fields_map' => ['fields_map', '[{"field":"section_1","label":"Name"}]', 'label'];
        yield 'list_controls' => ['list_controls', '[{"id":"status","type":"select","field":"f","label":"Status"}]', 'label'];
        yield 'list_controls choice' => ['list_controls', '[{"id":"status","type":"select","field":"f","options":[{"value":"open","label":"Open"}]}]', 'label'];
        yield 'quick_actions' => ['quick_actions', '[{"id":"done","confirm":"Sure?","set":{"f":"done"}}]', 'confirm'];
        yield 'slider_marks_values' => ['slider_marks_values', '[{"value":10,"label":"Low"}]', 'label'];
        yield 'range_slider_marks_values' => ['range_slider_marks_values', '[{"value":90,"label":"High"}]', 'label'];
        yield 'data_config' => ['data_config', '[{"scope":"rec","table":"qa","fields":[{"field_holder":"a","not_found_text":"Missing"}]}]', 'not_found_text'];
    }

    #[DataProvider('textsInsideTheStructuresOfPart2')]
    public function testATextInsideTheStoredPropertyAnswersTextInStructure(string $field, string $json, string $member): void
    {
        $world = $this->selectWorld('qa_st_p2_' . substr(md5($field . $json), 0, 8), [['a', 'Alpha']]);

        try {
            $this->service(FieldValueStore::class)->writeSectionField($world['sectionId'], $this->field($field), null, $json);
            self::fail('A text inside the stored ' . $field . ' was accepted.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame(StructureTexts::TEXT_IN_STRUCTURE, $e->getData()['code'] ?? null);
            self::assertSame($member, $e->getData()['member'] ?? null);
        }
        self::assertSame([], $this->service(\App\Service\Text\PropertyStore::class)->ofSections([$world['sectionId']], [$field])[$world['sectionId']] ?? [], 'Nothing is stored.');
    }

    public function testTheHeaderOfAnEntryTableColumnIsServedBesideItsPlainKey(): void
    {
        $node = ['fields_map' => ['content' => '["section_1","section_2"]']];
        $this->service(StructureTexts::class)->fill($node, ['fields_map.section_1' => 'Name']);

        self::assertSame(['fields_map' => ['section_1' => 'Name']], $node[StructureTexts::LABELS_MEMBER] ?? null, 'A key without a text gets no header.');
        self::assertSame('["section_1","section_2"]', self::asArray($node['fields_map'])['content'] ?? null, 'The keys stay as they are.');
    }

    public function testAListControlAndItsChoicesAreServedWithTheirLabels(): void
    {
        $node = ['list_controls' => ['content' => '[{"id":"status","type":"select","field":"f","options":[{"value":"open"},{"value":"a.b"}]}]']];
        $this->service(StructureTexts::class)->fill($node, [
            'list_controls.status' => 'Status',
            'list_controls.status.option.open' => 'Offen',
            'list_controls.status.option.a%2Eb' => 'Punkt',
        ]);

        self::assertSame(
            [['id' => 'status', 'type' => 'select', 'field' => 'f', 'options' => [['value' => 'open', 'label' => 'Offen'], ['value' => 'a.b', 'label' => 'Punkt']], 'label' => 'Status']],
            json_decode(self::asString(self::asArray($node['list_controls'])['content'] ?? null), true),
        );
    }

    public function testAQuickActionIsServedWithItsLabelAndConfirmText(): void
    {
        $node = ['quick_actions' => ['content' => '[{"id":"done","set":{"f":"done"}}]']];
        $this->service(StructureTexts::class)->fill($node, ['quick_actions.done' => 'Erledigt', 'quick_actions.done.confirm' => 'Sicher?']);

        self::assertSame(
            [['id' => 'done', 'set' => ['f' => 'done'], 'label' => 'Erledigt', 'confirm' => 'Sicher?']],
            json_decode(self::asString(self::asArray($node['quick_actions'])['content'] ?? null), true),
        );
    }

    public function testTheMarksOfBothSlidersAreServedWithTheirLabels(): void
    {
        foreach (['slider_marks_values', 'range_slider_marks_values'] as $field) {
            $node = [$field => ['content' => '[{"value":10},{"value":90}]']];
            $this->service(StructureTexts::class)->fill($node, [$field . '.10' => 'Wenig']);

            self::assertSame([['value' => 10, 'label' => 'Wenig'], ['value' => 90]], json_decode(self::asString(self::asArray($node[$field])['content'] ?? null), true), $field);
            self::assertFalse($this->field($field)->isTranslatable(), $field . ' is a property.');
        }
    }

    public function testTheNotFoundTextsOfADataSourceAreServedPerFieldWhileTheRecordKeysStayTheSame(): void
    {
        // One scope, two fields that may be missing, one message each; the record keys (scope, field holders, data
        // aliases) are the same in every language, only the messages change
        $stored = '[{"scope":"rec","table":"qa_table","map_fields":[{"field_name":"a","field_new_name":"first"}],"fields":[{"field_holder":"first"},{"field_holder":"second"}]}]';
        $structures = $this->service(StructureTexts::class);
        $german = ['data_config' => $stored];
        $structures->fill($german, ['data_config.rec.fields.first.not_found_text' => 'Kein Vorname', 'data_config.rec.fields.second.not_found_text' => 'Kein Zweitname']);
        $english = ['data_config' => $stored];
        $structures->fill($english, ['data_config.rec.fields.first.not_found_text' => 'No first name', 'data_config.rec.fields.second.not_found_text' => 'No second name']);

        $de = self::asList(json_decode(self::asString($german['data_config']), true));
        $en = self::asList(json_decode(self::asString($english['data_config']), true));
        self::assertSame(['Kein Vorname', 'Kein Zweitname'], array_column(self::asList(self::asArray($de[0])['fields'] ?? null), 'not_found_text'));
        self::assertSame(['No first name', 'No second name'], array_column(self::asList(self::asArray($en[0])['fields'] ?? null), 'not_found_text'));
        $withoutTexts = static function (array $entries): array {
            foreach ($entries as &$entry) {
                $entry = self::asArray($entry);
                $entry['fields'] = array_map(static fn (mixed $field): array => array_diff_key(self::asArray($field), ['not_found_text' => true]), self::asList($entry['fields'] ?? null));
            }

            return $entries;
        };
        self::assertSame($withoutTexts($de), $withoutTexts($en), 'The same record keys in German and English.');
        self::assertSame(['data_config.rec.fields.first.not_found_text', 'data_config.rec.fields.second.not_found_text'], array_column($structures->slots('data_config', $stored) ?? [], 'key'));
    }

    public function testOneSaveThroughTheAdminServiceStoresTheOptionsAndTheirLabelsAndPrunesTheRest(): void
    {
        $world = $this->selectWorld('qa_st_admin', [['a', 'Alpha'], ['b', 'Beta']]);
        $optionsField = $this->field('options');

        $this->service(AdminSectionService::class)->updateSection(
            $world['pageId'],
            $world['sectionId'],
            null,
            [],
            [['fieldId' => $optionsField->getId(), 'value' => '[{"value":"a"},{"value":"d"}]']],
            [['fieldId' => $optionsField->getId(), 'itemId' => 'd', 'languageId' => self::SOURCE, 'value' => 'Delta']],
        );

        self::assertSame(['options.a' => 'Alpha', 'options.d' => 'Delta'], $this->sectionTexts($world['sectionId'], self::SOURCE));
        self::assertSame(['a', 'd'], $this->values($world['sectionId']));
    }

    public function testALoopKeepsItsTextsWithItsRows(): void
    {
        $page = $this->translationPages()->createPage('qa_st_loop', true);
        $loop = $this->translationPages()->createSection('qa_st_loop_holder', 'loop');
        $this->translationPages()->linkSectionToPage($page, $loop, 10);
        $sectionId = (int) $loop->getId();

        $columns = [
            ['key' => 'name', 'type' => 'plain'],
            ['key' => 'role', 'type' => 'text'],
        ];
        $this->saveLoop($sectionId, $columns, [
            ['id' => 'r1', 'values' => ['name' => 'Ada'], 'cells' => [['column' => 'role']]],
            ['id' => 'r2', 'values' => ['name' => 'Bea'], 'cells' => [['column' => 'role']]],
        ]);
        $this->service(FieldValueStore::class)->writeSectionItemText($sectionId, 'loop', 'r1', null, self::SOURCE, 'Lead', 'role');
        $this->service(FieldValueStore::class)->writeSectionItemText($sectionId, 'loop', 'r2', null, self::SOURCE, 'Member', 'role');

        $slots = $this->service(StructureTexts::class)->slots('loop', $this->loopJson($sectionId));
        self::assertSame(
            ['loop.r1.cell.role', 'loop.r2.cell.role'],
            array_column($slots ?? [], 'key'),
        );

        // Swap the rows: texts stay with their row ids.
        $this->saveLoop($sectionId, $columns, [
            ['id' => 'r2', 'values' => ['name' => 'Bea'], 'cells' => [['column' => 'role']]],
            ['id' => 'r1', 'values' => ['name' => 'Ada'], 'cells' => [['column' => 'role']]],
        ]);
        self::assertSame(
            ['loop.r1.cell.role' => 'Lead', 'loop.r2.cell.role' => 'Member'],
            $this->sectionTexts($sectionId, self::SOURCE),
        );

        // Drop the first row: its texts are gone.
        $this->saveLoop($sectionId, $columns, [
            ['id' => 'r2', 'values' => ['name' => 'Bea'], 'cells' => [['column' => 'role']]],
        ]);
        self::assertSame(['loop.r2.cell.role' => 'Member'], $this->sectionTexts($sectionId, self::SOURCE));

        try {
            $this->saveLoop($sectionId, $columns, [
                ['id' => 'r2', 'values' => ['name' => 'Bea'], 'cells' => [['column' => 'role']]],
                ['id' => 'r2', 'values' => ['name' => 'Dup'], 'cells' => [['column' => 'role']]],
            ]);
            self::fail('Two rows with the same id were accepted.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame(StructureTexts::ITEM_ID_DUPLICATE, $e->getData()['code'] ?? null);
        }
    }

    public function testALabelOfAnItemThatIsNotInTheStoredPropertyIsRefused(): void
    {
        $world = $this->selectWorld('qa_st_unknown_item', [['a', 'Alpha']]);

        try {
            $this->service(FieldValueStore::class)->writeSectionItemText($world['sectionId'], 'options', 'zzz', null, self::SOURCE, 'Ghost');
            self::fail('A label of an option that does not exist was stored.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('text_item_unknown', $e->getData()['code'] ?? null);
        }
        self::assertSame(['options.a' => 'Alpha'], $this->sectionTexts($world['sectionId'], self::SOURCE));
    }

    // -- the texts of child items on the Translations screen (P2-A4) -------------------------------------------------

    /**
     * @return iterable<string, array{0: string, 1: array{property: string, itemId: string, childId: string|null, part: string|null}|null}>
     */
    public static function structureKeys(): iterable
    {
        yield 'an option' => ['options.a', ['property' => 'options', 'itemId' => 'a', 'childId' => null, 'part' => null]];
        yield 'an option whose value holds a dot' => ['options.a%2Eb', ['property' => 'options', 'itemId' => 'a.b', 'childId' => null, 'part' => null]];
        yield 'the confirm text of a quick action' => ['quick_actions.approve.confirm', ['property' => 'quick_actions', 'itemId' => 'approve', 'childId' => null, 'part' => 'confirm']];
        yield 'the label of a control' => ['list_controls.status', ['property' => 'list_controls', 'itemId' => 'status', 'childId' => null, 'part' => null]];
        yield 'the label of a choice of a control' => ['list_controls.status.option.open', ['property' => 'list_controls', 'itemId' => 'status', 'childId' => 'open', 'part' => null]];
        yield 'a choice whose value holds a dot' => ['list_controls.status.option.a%2Eb', ['property' => 'list_controls', 'itemId' => 'status', 'childId' => 'a.b', 'part' => null]];
        yield 'the not found text of a field of a data source' => ['data_config.rec.fields.first.not_found_text', ['property' => 'data_config', 'itemId' => 'rec', 'childId' => 'first', 'part' => 'not_found_text']];
        yield 'a plain field' => ['label', null];
        yield 'a property nobody declared' => ['nothing.a', null];
        yield 'another segment than the choices' => ['list_controls.status.choice.open', null];
        yield 'a member the choice has not' => ['list_controls.status.option.open.hint', null];
        yield 'a segment without a child id' => ['list_controls.status.option', null];
        yield 'a data source field without its member' => ['data_config.rec.fields.first', null];
        yield 'a first member that carries its name' => ['quick_actions.approve.label', null];
        yield 'an id that is not encoded the way the encoder writes it' => ['options.a%2eb', null];
        yield 'a key with an empty segment' => ['list_controls..option.open', null];
        yield 'a key that is too deep' => ['list_controls.status.option.open.hint.more', null];
    }

    /**
     * @param array{property: string, itemId: string, childId: string|null, part: string|null}|null $expected
     */
    #[DataProvider('structureKeys')]
    public function testTheKeyOfAStructureTextIsReadBackWithTheDeclarations(string $key, ?array $expected): void
    {
        self::assertSame($expected, $this->service(StructureTexts::class)->parseKey($key), $key);
    }

    public function testTheChoicesOfAControlAndTheFieldsOfADataSourceAreUnitsOfTheTranslationsScreenThatSave(): void
    {
        $world = $this->childTextsWorld('qa_st_child');
        $choice = TranslationUnitId::text(TranslationKind::SECTION, $world['listId'], 'list_controls.status.option.open');
        $dotted = TranslationUnitId::text(TranslationKind::SECTION, $world['listId'], 'list_controls.status.option.a%2Eb');
        $notFound = TranslationUnitId::text(TranslationKind::SECTION, $world['textId'], 'data_config.rec.fields.first.not_found_text');

        foreach ([$choice => 'Offen', $dotted => 'Punkt', $notFound => 'Kein Vorname'] as $unitId => $german) {
            $entry = $this->entry($unitId);
            self::assertIsArray($entry, $unitId . ' is on the screen.');
            self::assertSame($german, $entry['source']);
            self::assertTrue($entry['missing'], $unitId . ' is missing in English.');
        }

        $answer = $this->saveUnits([$choice => 'Open', $dotted => 'Dot', $notFound => 'No first name']);

        self::assertSame(3, $answer['saved'], (string) json_encode($answer));
        self::assertSame(
            ['list_controls.status.option.a%2Eb' => 'Dot', 'list_controls.status.option.open' => 'Open'],
            $this->sectionTexts($world['listId'], self::TARGET),
        );
        self::assertSame(['data_config.rec.fields.first.not_found_text' => 'No first name'], $this->sectionTexts($world['textId'], self::TARGET));
        self::assertSame(
            ['list_controls.status' => 'Status', 'list_controls.status.option.a%2Eb' => 'Punkt', 'list_controls.status.option.open' => 'Offen'],
            $this->sectionTexts($world['listId'], self::SOURCE),
            'The German texts did not change.',
        );
    }

    public function testAnXliffLineOfAChoiceOfAControlAppliesAndANotFoundTextOfAnItemThatIsGoneIsRefused(): void
    {
        $world = $this->childTextsWorld('qa_st_child_xliff');
        $choice = TranslationUnitId::text(TranslationKind::SECTION, $world['listId'], 'list_controls.status.option.open');
        $returned = $this->returnedFile($choice, 'Open (file)');

        $importer = $this->service(TranslationImportService::class);
        $applied = $importer->apply($this->upload($returned, 'choice.xlf'), [], null);
        self::assertSame(1, $applied['saved']);
        self::assertSame(['list_controls.status.option.open' => 'Open (file)'], $this->sectionTexts($world['listId'], self::TARGET));

        // The control loses the choice: its texts go, and a line that comes back for it is refused
        $this->service(FieldValueStore::class)->writeSectionField(
            $world['listId'],
            $this->field('list_controls'),
            null,
            '[{"id":"status","type":"select","field":"f","options":[{"value":"a.b"}]}]',
        );
        self::assertSame([], $this->sectionTexts($world['listId'], self::TARGET), 'The text of the removed choice is gone.');
        $line = $this->lineOf($importer->preview($this->upload($returned, 'choice.xlf')), $choice);
        self::assertSame('refused', $line['status'] ?? null);
        self::assertSame('not_found', $line['reason'] ?? null);
    }

    // -- helpers ----------------------------------------------------------------------------------------------------

    /**
     * A page with an entry list whose select control `status` has the choices `open` and `a.b`, and a text section whose
     * data source entry `rec` reads the field `first`; each has its German text.
     *
     * @return array{pageId: int, listId: int, textId: int}
     */
    private function childTextsWorld(string $keyword): array
    {
        $pages = $this->translationPages();
        $page = $pages->createPage($keyword, true);
        $list = $pages->createSection($keyword . '_list', 'entry-form-list');
        $pages->linkSectionToPage($page, $list, 10);
        $text = $pages->createSection($keyword . '_text', 'text');
        $pages->linkSectionToPage($page, $text, 20);
        $pages->setSectionField($list, 'list_controls', '[{"id":"status","type":"select","field":"f","options":[{"value":"open"},{"value":"a.b"}]}]');
        $pages->setSectionField($text, 'data_config', '[{"scope":"rec","table":"qa","retrieve":"first","fields":[{"table_name":"qa","field_name":"x","field_holder":"first"}]}]');

        $store = $this->service(FieldValueStore::class);
        $listId = (int) $list->getId();
        $textId = (int) $text->getId();
        $store->writeSectionItemText($listId, 'list_controls', 'status', null, self::SOURCE, 'Status');
        $store->writeSectionItemText($listId, 'list_controls', 'status', null, self::SOURCE, 'Offen', 'open');
        $store->writeSectionItemText($listId, 'list_controls', 'status', null, self::SOURCE, 'Punkt', 'a.b');
        $store->writeSectionItemText($textId, 'data_config', 'rec', null, self::SOURCE, 'Kein Vorname', 'first');

        return ['pageId' => (int) $page->getId(), 'listId' => $listId, 'textId' => $textId];
    }

    /**
     * Saves English texts the way the Translations screen does: every unit with the hashes of what the person saw.
     *
     * @param array<string, string> $values unit id => English text
     *
     * @return array{saved: int, unchanged: int, refused: int, results: list<array{unit_id: string, status: string, reason?: string}>, actions_with_queued_jobs: list<array{action_id: int, name: string, queued: int}>}
     */
    private function saveUnits(array $values): array
    {
        $reader = $this->service(TranslationReader::class);
        $requests = [];
        foreach ($reader->readableUnits(TranslationKind::SECTION) as $unit) {
            if (!array_key_exists($unit->unitId, $values)) {
                continue;
            }
            $entry = $reader->entryOf($unit, self::SOURCE, self::TARGET);
            $requests[] = [
                'unit_id' => $unit->unitId,
                'value' => $values[$unit->unitId],
                'source_hash' => $entry['source_hash'],
                'seen_target_hash' => $entry['target_hash'],
                'expected_version' => $entry['expected_version'],
            ];
        }
        self::assertCount(count($values), $requests, 'Every unit is one the caller reads.');

        return $this->service(TranslationSaveService::class)->save(self::TARGET, null, $requests);
    }

    /**
     * @param list<array{key: string, type: string}> $columns
     * @param list<array{id: string, values: array<string, string>, cells: list<array<string, string>>}> $rows
     */
    private function saveLoop(int $sectionId, array $columns, array $rows): void
    {
        $this->service(FieldValueStore::class)->writeSectionField(
            $sectionId,
            $this->field('loop'),
            null,
            json_encode(['columns' => $columns, 'rows' => $rows], JSON_THROW_ON_ERROR),
        );
    }

    private function loopJson(int $sectionId): string
    {
        return $this->service(\App\Service\Text\PropertyStore::class)->ofSections([$sectionId], ['loop'])[$sectionId]['loop'] ?? '';
    }

    /**
     * A page with a select input whose options and German labels are given.
     *
     * @param list<array{0: string, 1: string}> $options value, German label
     *
     * @return array{page: \App\Entity\Page, section: Section, pageId: int, sectionId: int}
     */
    private function selectWorld(string $keyword, array $options): array
    {
        $page = $this->translationPages()->createPage($keyword, true);
        $select = $this->translationPages()->createSection($keyword . '_select', 'select');
        $this->translationPages()->linkSectionToPage($page, $select, 10);
        $items = array_map(static fn (array $option): array => ['value' => $option[0], 'label' => $option[1]], $options);
        $this->translationPages()->setSectionField($select, 'options', json_encode($items, JSON_THROW_ON_ERROR), self::SOURCE);

        return ['page' => $page, 'section' => $select, 'pageId' => (int) $page->getId(), 'sectionId' => (int) $select->getId()];
    }

    /**
     * Save the list of options with the given values, in that order, the way the editor saves it (no label inside).
     *
     * @param list<string> $values
     */
    private function saveOptions(int $sectionId, array $values): void
    {
        $this->saveOptionsJson($sectionId, json_encode(array_map(static fn (string $value): array => ['value' => $value], $values), JSON_THROW_ON_ERROR));
    }

    private function saveOptionsJson(int $sectionId, string $json): void
    {
        $this->service(FieldValueStore::class)->writeSectionField($sectionId, $this->field('options'), null, $json);
    }

    private function label(int $sectionId, string $value, int $languageId, string $label): void
    {
        $this->service(FieldValueStore::class)->writeSectionItemText($sectionId, 'options', $value, null, $languageId, $label);
    }

    /** @return list<string> the values of the stored options, in order */
    private function values(int $sectionId): array
    {
        $json = $this->service(\App\Service\Text\PropertyStore::class)->ofSections([$sectionId], ['options'])[$sectionId]['options'] ?? '[]';
        $values = [];
        foreach (self::asList(json_decode($json, true)) as $item) {
            $values[] = self::coerceString(self::asArray($item)['value'] ?? null);
        }

        return $values;
    }

    /** @return array<string, string> key => text of the section in one language */
    private function sectionTexts(int $sectionId, int $languageId): array
    {
        $texts = [];
        foreach ($this->service(TextStore::class)->all(TextStore::OWNER_SECTION, [$sectionId], [$languageId])[$sectionId] ?? [] as $key => $byLanguage) {
            $texts[$key] = $byLanguage[$languageId];
        }
        ksort($texts);

        return $texts;
    }


    /** @return list<array<string, mixed>> every row of the store (to prove that nothing changed) */
    private function allTexts(): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT ' . LookupCodeSql::textOwnerKindCode('id_text_owner_kinds') . ' AS owner_kind, owner_id, text_key, id_languages, content FROM texts ORDER BY owner_kind, owner_id, text_key, id_languages',
        );
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field);

        return $field;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function entry(string $unitId): ?array
    {
        $reader = $this->service(TranslationReader::class);
        foreach ($reader->readableUnits(TranslationKind::SECTION) as $unit) {
            if ($unit->unitId === $unitId) {
                return $reader->entryOf($unit, self::SOURCE, self::TARGET);
            }
        }

        return null;
    }

    /**
     * An XLIFF file as a translator returns it: the line of one unit with the English text, everything as exported.
     */
    private function returnedFile(string $unitId, string $english): string
    {
        $export = $this->service(TranslationExportService::class)->export(self::TARGET, TranslationExportService::FORMAT_XLIFF, TranslationKind::SECTION, TranslationReader::STATUS_ALL);
        $parsed = (new XliffTranslationReader())->read($export['content']);
        $lines = [];
        foreach ($parsed['lines'] as $line) {
            if ($line->unitId !== $unitId) {
                continue;
            }
            $lines[] = new TranslationExchangeLine(
                $line->unitId,
                $line->kind,
                $line->itemLabel,
                $line->context,
                $line->format,
                $line->source,
                $english,
                $line->sourceHash,
                $line->targetHash,
                $line->fieldType,
            );
        }
        self::assertCount(1, $lines, 'The unit ' . $unitId . ' is in the export.');

        return (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], $lines);
    }

    /**
     * @param array<string, mixed> $preview
     *
     * @return array<string, mixed>
     */
    private function lineOf(array $preview, string $unitId): array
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
        $path = tempnam(sys_get_temp_dir(), 'qa_st_');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Field;
use App\Repository\LookupCodeSql;
use App\Service\CMS\Admin\SectionExportImportService;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\Text\FieldValueStore;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A duplicate of a section keeps every text (P1-A7). The editor duplicates a section by exporting it as a section
 * bundle and importing the bundle next to the original; every text of every language and every property goes with it,
 * a section inside the section too, and the copy is a section of its own: a change to one never touches the other.
 *
 * The section is a select with a label, a placeholder, two options with their labels in German and English (texts under
 * `options.<value>`), the setting `css` and the properties `name` and `radius`; a container with a text section inside
 * stands for the nested case.
 */
#[Group('text-store')]
final class SectionTextCopyTest extends QaKernelTestCase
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

    public function testDuplicateKeepsEveryTextOfEveryLanguageAndEveryPropertyOfTheSection(): void
    {
        $world = $this->world('qa_stc_all');

        $copyId = $this->duplicate($world['pageId'], $world['selectId']);

        self::assertNotSame($world['selectId'], $copyId, 'The copy is a section of its own.');
        $original = $this->snapshot($world['selectId']);
        $copy = $this->snapshot($copyId);

        self::assertSame(
            [
                'label' => [self::SOURCE => 'Wahl', self::TARGET => 'Choice'],
                'options.a' => [self::SOURCE => 'Alpha', self::TARGET => 'Alpha EN'],
                'options.b' => [self::SOURCE => 'Beta'],
                'placeholder' => [self::SOURCE => 'Bitte waehlen'],
            ],
            $original['texts'],
            'The fixture holds the texts the copy has to keep.',
        );
        self::assertSame($original['texts'], $copy['texts'], 'Every text of every language is in the copy.');
        self::assertSame($original['properties'], $copy['properties'], 'Every property and setting is in the copy.');
        self::assertSame('px-4', $copy['properties']['css'] ?? null, 'The setting css is a property of the copy.');
    }

    public function testTheCopyIsASectionOfItsOwnAndAChangeToOneNeverTouchesTheOther(): void
    {
        $world = $this->world('qa_stc_own');
        $copyId = $this->duplicate($world['pageId'], $world['selectId']);
        $values = $this->service(FieldValueStore::class);

        $values->writeSectionItemText($copyId, 'options', 'a', null, self::SOURCE, 'Alpha neu');
        $values->writeSectionField($world['selectId'], $this->field('options'), null, '[{"value":"b"}]');

        $original = $this->snapshot($world['selectId']);
        $copy = $this->snapshot($copyId);
        self::assertArrayNotHasKey('options.a', $original['texts'], 'Deleting an option removes the texts of that option from the original only.');
        self::assertSame('Beta', $original['texts']['options.b'][self::SOURCE] ?? null);
        self::assertSame([self::SOURCE => 'Alpha neu', self::TARGET => 'Alpha EN'], $copy['texts']['options.a'] ?? null, 'The copy kept the option and shows the edit made to it.');
        self::assertSame([self::SOURCE => 'Beta'], $copy['texts']['options.b'] ?? null);
    }

    public function testDuplicateOfAContainerKeepsTheTextsOfTheSectionsInsideIt(): void
    {
        $world = $this->world('qa_stc_nested');

        $copyId = $this->duplicate($world['pageId'], $world['containerId']);

        $children = $this->childrenOf($copyId);
        self::assertCount(1, $children, 'The text section inside the container was copied with it.');
        self::assertNotSame($world['textId'], $children[0]);
        self::assertSame(
            ['text' => [self::SOURCE => 'Hallo <strong>Welt</strong> {{globals.site_name}}', self::TARGET => 'Hello <strong>world</strong> {{globals.site_name}}']],
            $this->snapshot($children[0])['texts'],
            'The text is byte for byte the original in both languages, markup and variable included.',
        );
        self::assertSame($this->snapshot($world['textId']), $this->snapshot($children[0]));
    }

    public function testTheTranslationsScreenListsOneUnitForEveryTextOfTheCopy(): void
    {
        $world = $this->world('qa_stc_units');
        $copyId = $this->duplicate($world['pageId'], $world['selectId']);

        $reader = $this->service(TranslationReader::class);
        $units = [];
        foreach ($reader->readableUnits(TranslationKind::SECTION) as $unit) {
            $units[$unit->unitId] = true;
        }

        foreach (['label', 'placeholder', 'options.a', 'options.b'] as $key) {
            self::assertArrayHasKey(TranslationUnitId::text(TranslationKind::SECTION, $copyId, $key), $units, 'The copy has a unit for ' . $key);
            self::assertArrayHasKey(TranslationUnitId::text(TranslationKind::SECTION, $world['selectId'], $key), $units, 'The original still has its unit for ' . $key);
        }
    }

    // -- helpers ----------------------------------------------------------------------------------------------------

    /**
     * A page with a select (label, placeholder, two options with labels, css, name, radius) and a container with a text.
     *
     * @return array{pageId: int, selectId: int, containerId: int, textId: int}
     */
    private function world(string $keyword): array
    {
        $pages = $this->translationPages();
        $values = $this->service(FieldValueStore::class);
        $page = $pages->createPage($keyword, true);

        $select = $pages->createSection($keyword . '_select', 'select');
        $pages->linkSectionToPage($page, $select, 10);
        $pages->setSectionField($select, 'options', '[{"value":"a"},{"value":"b"}]', self::SOURCE);
        $selectId = (int) $select->getId();
        $values->writeSectionItemText($selectId, 'options', 'a', null, self::SOURCE, 'Alpha');
        $values->writeSectionItemText($selectId, 'options', 'a', null, self::TARGET, 'Alpha EN');
        $values->writeSectionItemText($selectId, 'options', 'b', null, self::SOURCE, 'Beta');
        $pages->setSectionField($select, 'label', 'Wahl', self::SOURCE);
        $pages->setSectionField($select, 'label', 'Choice', self::TARGET);
        $pages->setSectionField($select, 'placeholder', 'Bitte waehlen', self::SOURCE);
        $pages->setSectionField($select, 'css', 'px-4');
        $pages->setSectionField($select, 'name', 'choice');
        $pages->setSectionField($select, 'radius', 'md');

        $container = $pages->createSection($keyword . '_box', 'container');
        $pages->linkSectionToPage($page, $container, 20);
        $text = $pages->createSection($keyword . '_text', 'text');
        $pages->linkSectionToParent($container, $text, 10);
        $pages->setSectionField($text, 'text', 'Hallo <strong>Welt</strong> {{globals.site_name}}', self::SOURCE);
        $pages->setSectionField($text, 'text', 'Hello <strong>world</strong> {{globals.site_name}}', self::TARGET);

        return ['pageId' => (int) $page->getId(), 'selectId' => $selectId, 'containerId' => (int) $container->getId(), 'textId' => (int) $text->getId()];
    }

    /** The duplicate the editor makes: the section as a section bundle, imported next to the original. */
    private function duplicate(int $pageId, int $sectionId): int
    {
        $service = $this->service(SectionExportImportService::class);
        $bundle = $service->exportSectionBundle($pageId, $sectionId);
        $nodes = array_map(
            static fn (mixed $node): array => self::asArray($node),
            self::asList($bundle['sections'] ?? null),
        );

        $warnings = [];
        $imported = $service->importSectionsToPage($pageId, $nodes, null, $warnings);

        self::assertSame([], $warnings, 'A duplicate has nothing to skip.');
        self::assertNotEmpty($imported);
        $id = $imported[0]['id'] ?? null;
        self::assertIsInt($id);

        return $id;
    }

    /**
     * Every text (key => language id => content) and every property (field name => content) the store holds for a
     * section, read straight from the tables. A JSON property is compared as data, not as the bytes it was written in.
     *
     * @return array{texts: array<string, array<int, string>>, properties: array<string, mixed>}
     */
    private function snapshot(int $sectionId): array
    {
        $db = $this->em->getConnection();
        $texts = [];
        foreach ($db->fetchAllAssociative(
            "SELECT text_key, id_languages, content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = ? ORDER BY text_key, id_languages",
            [$sectionId],
        ) as $row) {
            $texts[self::coerceString($row['text_key'])][self::coerceInt($row['id_languages'])] = self::coerceString($row['content']);
        }

        $properties = [];
        foreach ($db->fetchAllAssociative(
            'SELECT f.name, sp.content FROM section_properties sp INNER JOIN fields f ON f.id = sp.id_fields WHERE sp.id_sections = ? ORDER BY f.name',
            [$sectionId],
        ) as $row) {
            $content = self::coerceString($row['content']);
            $decoded = ($content !== '' && ($content[0] === '[' || $content[0] === '{')) ? json_decode($content, true) : null;
            $properties[self::coerceString($row['name'])] = $decoded ?? $content;
        }

        return ['texts' => $texts, 'properties' => $properties];
    }

    /** @return list<int> the ids of the sections inside a section, in order */
    private function childrenOf(int $sectionId): array
    {
        return array_map(static fn (mixed $id): int => self::coerceInt($id), $this->em->getConnection()->fetchFirstColumn(
            'SELECT id_child_section FROM rel_sections_hierarchy WHERE id_parent_section = ? ORDER BY position, id_child_section',
            [$sectionId],
        ));
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field);

        return $field;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Field;
use App\Exception\ServiceException;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\LookupService;
use App\Service\Text\FieldValueStore;
use App\Service\Text\PropertyStore;
use App\Service\Text\TextKey;
use App\Service\Text\TextStore;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use PHPUnit\Framework\Attributes\Group;

/**
 * The text store and the property store on a fresh install (P1-A1, P1-A2): the schema of 3.2, the one chain of
 * languages a read follows, the keys a text may have, and the writes that only {@see TextStore} makes.
 */
#[Group('text-store')]
final class TextStoreTest extends QaKernelTestCase
{
    private const GERMAN = 1;
    private const ENGLISH = 2;

    private TextStore $texts;
    private PropertyStore $properties;
    private FieldValueStore $fieldValues;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->texts = $this->service(TextStore::class);
        $this->properties = $this->service(PropertyStore::class);
        $this->fieldValues = $this->service(FieldValueStore::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    // -- the schema of a fresh install -----------------------------------------------------------------------------

    public function testAFreshInstallHasTheThreeTablesAndNoFieldTranslationTable(): void
    {
        $db = $this->em->getConnection();

        $present = $db->fetchFirstColumn(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('texts', 'section_properties', 'page_properties') ORDER BY table_name",
        );
        self::assertSame(['page_properties', 'section_properties', 'texts'], $present);
        self::assertSame([], $db->fetchFirstColumn("SHOW TABLES LIKE '%fields_translation'"), 'The two field translation tables are gone.');
    }

    public function testTheLanguagesStartAtOneAndTheLanguageAllIsGone(): void
    {
        $db = $this->em->getConnection();

        self::assertSame(1, self::coerceInt($db->fetchOne('SELECT MIN(id) FROM languages')), 'The first real language has id 1.');
        self::assertSame(0, self::coerceInt($db->fetchOne("SELECT COUNT(*) FROM languages WHERE locale = 'all'")), 'No language "all" exists.');
        self::assertSame(['de-CH', 'en-GB'], $db->fetchFirstColumn('SELECT locale FROM languages ORDER BY id LIMIT 2'));
    }

    public function testATextKeyIsComparedByteForByteAsAscii(): void
    {
        $columns = $this->em->getConnection()->fetchAllAssociative(
            "SELECT column_name AS name, collation_name AS collation, character_maximum_length AS max FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'texts' AND column_name IN ('text_key', 'owner_kind')",
        );
        $byName = [];
        foreach ($columns as $column) {
            $byName[self::coerceString($column['name'])] = $column;
        }

        self::assertSame('ascii_bin', $byName['text_key']['collation'] ?? null);
        self::assertSame(TextKey::MAX_BYTES, self::coerceInt($byName['text_key']['max'] ?? 0));
        self::assertSame('ascii_bin', $byName['owner_kind']['collation'] ?? null);
    }

    // -- writing and reading ---------------------------------------------------------------------------------------

    public function testATextIsStoredPerOwnerKeyAndLanguageAndAWriteReplacesTheSameOne(): void
    {
        $id = $this->sectionId('qa_ts_write');

        $this->texts->write(TextStore::OWNER_SECTION, $id, 'text', self::GERMAN, 'Hallo');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'text', self::ENGLISH, 'Hello');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'label', self::GERMAN, 'Etikett');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'text', self::GERMAN, 'Hallo Welt');

        self::assertSame(
            [
                'label' => [self::GERMAN => 'Etikett'],
                'text' => [self::GERMAN => 'Hallo Welt', self::ENGLISH => 'Hello'],
            ],
            $this->sorted($this->texts->all(TextStore::OWNER_SECTION, [$id])[$id] ?? []),
        );
        self::assertSame(3, self::coerceInt($this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM texts WHERE owner_kind = 'section' AND owner_id = ?", [$id])));
    }

    public function testASectionAndAPageWithTheSameNumberHaveTheirOwnTexts(): void
    {
        $this->texts->write(TextStore::OWNER_SECTION, 7_000_001, 'title', self::GERMAN, 'Abschnitt');
        $this->texts->write(TextStore::OWNER_PAGE, 7_000_001, 'title', self::GERMAN, 'Seite');

        self::assertSame('Abschnitt', $this->texts->all(TextStore::OWNER_SECTION, [7_000_001])[7_000_001]['title'][self::GERMAN] ?? null);
        self::assertSame('Seite', $this->texts->all(TextStore::OWNER_PAGE, [7_000_001])[7_000_001]['title'][self::GERMAN] ?? null);
    }

    public function testATextBelongsToARealLanguageOnly(): void
    {
        foreach ([0, -1] as $languageId) {
            try {
                $this->texts->write(TextStore::OWNER_SECTION, 7_000_002, 'text', $languageId, 'x');
                self::fail('A text in language ' . $languageId . ' was stored.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('real language', $e->getMessage());
            }
        }

        $this->expectException(ForeignKeyConstraintViolationException::class);
        $this->texts->write(TextStore::OWNER_SECTION, 7_000_002, 'text', 99_999, 'x');
    }

    public function testTheChainReadsTheRequestedLanguageThenTheDefaultAndALackOfTextStaysALack(): void
    {
        $id = 7_000_003;
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'both', self::GERMAN, 'Beide');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'both', self::ENGLISH, 'Both');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'only_german', self::GERMAN, 'Nur Deutsch');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'blank_english', self::GERMAN, 'Leer');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'blank_english', self::ENGLISH, '<p><br></p>');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'only_english', self::ENGLISH, 'Only English');

        $english = $this->texts->resolved(TextStore::OWNER_SECTION, [$id], TranslationResolver::chainFor(self::ENGLISH, self::GERMAN));
        self::assertSame(
            ['blank_english' => 'Leer', 'both' => 'Both', 'only_english' => 'Only English', 'only_german' => 'Nur Deutsch'],
            $this->sorted($english[$id] ?? []),
            'The requested language first; a missing or effectively empty text reads the default.',
        );

        $german = $this->texts->resolved(TextStore::OWNER_SECTION, [$id], TranslationResolver::chainFor(self::GERMAN, self::GERMAN));
        self::assertSame(['blank_english', 'both', 'only_german'], array_keys($this->sorted($german[$id] ?? [])), 'A German reader does not see a text that only English has.');
        self::assertSame([], $this->texts->resolved(TextStore::OWNER_SECTION, [$id], []), 'No language, no text.');
    }

    public function testAnEmptyTextIsKeptAsAnEmptyRowAndReadsAsMissing(): void
    {
        $id = 7_000_004;
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'text', self::ENGLISH, '');

        self::assertSame('', $this->texts->all(TextStore::OWNER_SECTION, [$id])[$id]['text'][self::ENGLISH] ?? null, 'The row is there: a screen tells it from no row.');
        self::assertTrue(TextStore::isMissing(''));
        self::assertTrue(TextStore::isMissing('<p></p>'));
        self::assertFalse(TextStore::isMissing('0'));
        self::assertSame([], $this->texts->resolved(TextStore::OWNER_SECTION, [$id], [self::ENGLISH]), 'It does not count as a text for a reader.');
    }

    public function testTheKeysOfTwoValuesThatDifferOnlyInCaseAreTwoRowsOnMySql(): void
    {
        $id = 7_000_005;
        $this->texts->write(TextStore::OWNER_SECTION, $id, TextKey::item('options', 'A'), self::GERMAN, 'Gross');
        $this->texts->write(TextStore::OWNER_SECTION, $id, TextKey::item('options', 'a'), self::GERMAN, 'klein');

        $stored = $this->texts->all(TextStore::OWNER_SECTION, [$id])[$id] ?? [];
        self::assertSame(['options.A', 'options.a'], array_keys($this->sorted($stored)));
        self::assertSame('Gross', $stored['options.A'][self::GERMAN]);
        self::assertSame('klein', $stored['options.a'][self::GERMAN]);
    }

    public function testAKeyOverTheColumnWidthIsRefusedAndNothingIsWritten(): void
    {
        $id = 7_000_006;
        $fits = 'options.' . str_repeat('a', TextKey::MAX_BYTES - strlen('options.'));
        $this->texts->write(TextStore::OWNER_SECTION, $id, $fits, self::GERMAN, 'passt');
        self::assertSame(TextKey::MAX_BYTES, strlen($fits));

        try {
            $this->texts->write(TextStore::OWNER_SECTION, $id, $fits . 'a', self::GERMAN, 'zu lang');
            self::fail('A key of 192 bytes was stored.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame(TextKey::TOO_LONG, $e->getData()['code'] ?? null);
        }

        self::assertSame([$fits], array_keys($this->texts->all(TextStore::OWNER_SECTION, [$id])[$id] ?? []));
    }

    public function testAKeyOrAnOwnerKindOfAnotherShapeIsAProgrammingError(): void
    {
        foreach (['', 'has space', 'ä', 'a/b'] as $key) {
            try {
                $this->texts->write(TextStore::OWNER_SECTION, 7_000_007, $key, self::GERMAN, 'x');
                self::fail('The key "' . $key . '" was accepted.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->texts->write('Not A Kind', 7_000_007, 'text', self::GERMAN, 'x');
    }

    // -- delete, prune, copy ---------------------------------------------------------------------------------------

    public function testDeleteRemovesOneLanguageOfAKeyOrEveryLanguage(): void
    {
        $id = 7_000_008;
        foreach ([self::GERMAN, self::ENGLISH] as $languageId) {
            $this->texts->write(TextStore::OWNER_SECTION, $id, 'text', $languageId, 'x' . $languageId);
            $this->texts->write(TextStore::OWNER_SECTION, $id, 'label', $languageId, 'y' . $languageId);
        }

        $this->texts->delete(TextStore::OWNER_SECTION, $id, 'text', self::ENGLISH);
        self::assertSame([self::GERMAN], array_keys($this->texts->all(TextStore::OWNER_SECTION, [$id])[$id]['text'] ?? []));

        $this->texts->delete(TextStore::OWNER_SECTION, $id, 'text');
        self::assertSame(['label'], array_keys($this->texts->all(TextStore::OWNER_SECTION, [$id])[$id] ?? []));
    }

    public function testPruneRemovesTheKeysOfThePrefixThatAreNotKeptAndNothingElse(): void
    {
        $id = 7_000_009;
        foreach (['options.a', 'options.b', 'options.c', 'options', 'radio_options.a', 'label'] as $key) {
            $this->texts->write(TextStore::OWNER_SECTION, $id, $key, self::GERMAN, $key);
        }

        $removed = $this->texts->pruneKeys(TextStore::OWNER_SECTION, $id, 'options.', ['options.a', 'options.c']);

        self::assertSame(1, $removed);
        self::assertSame(
            ['label', 'options', 'options.a', 'options.c', 'radio_options.a'],
            array_keys($this->sorted($this->texts->all(TextStore::OWNER_SECTION, [$id])[$id] ?? [])),
            'Only options.b went: the field itself, another property and a plain text stay.',
        );
    }

    public function testCopyOwnerGivesTheTargetEveryTextAndReplacesItsOwn(): void
    {
        $from = 7_000_010;
        $to = 7_000_011;
        $this->texts->write(TextStore::OWNER_SECTION, $from, 'text', self::GERMAN, 'Hallo');
        $this->texts->write(TextStore::OWNER_SECTION, $from, 'text', self::ENGLISH, 'Hello');
        $this->texts->write(TextStore::OWNER_SECTION, $to, 'stale', self::GERMAN, 'wird ersetzt');

        $this->texts->copyOwner(TextStore::OWNER_SECTION, $from, $to);

        self::assertSame(
            $this->texts->all(TextStore::OWNER_SECTION, [$from])[$from] ?? [],
            $this->texts->all(TextStore::OWNER_SECTION, [$to])[$to] ?? [],
            'The target holds exactly the texts of the source: its own are replaced.',
        );
        self::assertSame(['text'], array_keys($this->texts->all(TextStore::OWNER_SECTION, [$from])[$from] ?? []), 'The source is untouched.');
    }

    public function testDeleteOwnerRemovesTheTextsOfThatOwnerOnly(): void
    {
        $this->texts->write(TextStore::OWNER_SECTION, 7_000_012, 'text', self::GERMAN, 'weg');
        $this->texts->write(TextStore::OWNER_SECTION, 7_000_013, 'text', self::GERMAN, 'bleibt');
        $this->texts->write(TextStore::OWNER_PAGE, 7_000_012, 'title', self::GERMAN, 'bleibt auch');

        $this->texts->deleteOwner(TextStore::OWNER_SECTION, 7_000_012);

        self::assertSame([], $this->texts->all(TextStore::OWNER_SECTION, [7_000_012]));
        self::assertSame('bleibt', $this->texts->all(TextStore::OWNER_SECTION, [7_000_013])[7_000_013]['text'][self::GERMAN] ?? null);
        self::assertSame('bleibt auch', $this->texts->all(TextStore::OWNER_PAGE, [7_000_012])[7_000_012]['title'][self::GERMAN] ?? null);
    }

    public function testKeysOfListsEveryKeyWithItsLanguages(): void
    {
        $id = 7_000_014;
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'text', self::GERMAN, 'a');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'text', self::ENGLISH, 'b');
        $this->texts->write(TextStore::OWNER_SECTION, $id, 'label', self::ENGLISH, 'c');

        self::assertSame(['label' => [self::ENGLISH], 'text' => [self::GERMAN, self::ENGLISH]], $this->sorted($this->texts->keysOf(TextStore::OWNER_SECTION, $id)));
    }

    // -- properties ------------------------------------------------------------------------------------------------

    public function testAPropertyIsOneValueForEverybodyAndNotAText(): void
    {
        $section = $this->pages->createSection('qa_ts_property', 'text');
        $sectionId = (int) $section->getId();
        $size = $this->field('size');

        $this->fieldValues->writeSectionField($sectionId, $size, null, 'xl');
        $this->fieldValues->writeSectionField($sectionId, $size, self::ENGLISH, 'lg');

        self::assertSame('lg', $this->properties->ofSections([$sectionId])[$sectionId]['size'] ?? null, 'A language given for a property is ignored: one value, the last written.');
        self::assertSame([], $this->texts->all(TextStore::OWNER_SECTION, [$sectionId]), 'A property is no text.');

        $this->fieldValues->deleteSectionField($sectionId, $size);
        self::assertArrayNotHasKey('size', $this->properties->ofSections([$sectionId])[$sectionId] ?? []);
    }

    public function testATranslatableFieldIsATextAndAnyOtherFieldIsAProperty(): void
    {
        $section = $this->pages->createSection('qa_ts_kinds', 'text');
        $sectionId = (int) $section->getId();
        $text = $this->field('text');
        $size = $this->field('size');
        self::assertTrue($text->isTranslatable());
        self::assertFalse($size->isTranslatable());

        $this->fieldValues->writeSectionField($sectionId, $text, self::GERMAN, 'Hallo');
        $this->fieldValues->writeSectionField($sectionId, $size, null, 'md');

        self::assertSame('Hallo', $this->texts->all(TextStore::OWNER_SECTION, [$sectionId])[$sectionId]['text'][self::GERMAN] ?? null);
        self::assertSame('md', $this->properties->ofSections([$sectionId])[$sectionId]['size'] ?? null);
        self::assertSame(
            ['size' => [PropertyStore::NO_LANGUAGE => 'md'], 'text' => [self::GERMAN => 'Hallo']],
            $this->sorted($this->fieldValues->rawOfSection($sectionId)),
            'The readers of the configuration see a property under language key 0 and a text under its language.',
        );
    }

    public function testACopyOfASectionHasEveryTextAndPropertyAndADeleteTakesThemAll(): void
    {
        $from = (int) $this->pages->createSection('qa_ts_copy_from', 'text')->getId();
        $to = (int) $this->pages->createSection('qa_ts_copy_to', 'text')->getId();
        $this->fieldValues->writeSectionField($from, $this->field('text'), self::GERMAN, 'Hallo');
        $this->fieldValues->writeSectionField($from, $this->field('text'), self::ENGLISH, 'Hello');
        $this->fieldValues->writeSectionField($from, $this->field('size'), null, 'xs');

        $this->fieldValues->copySection($from, $to);

        self::assertSame($this->fieldValues->rawOfSection($from), $this->fieldValues->rawOfSection($to));
        self::assertNotSame([], $this->fieldValues->rawOfSection($to));

        $this->fieldValues->deleteSection($to);
        self::assertSame([], $this->fieldValues->rawOfSection($to));
        self::assertNotSame([], $this->fieldValues->rawOfSection($from), 'The source keeps its values.');
    }

    // -- helpers ---------------------------------------------------------------------------------------------------

    private function sectionId(string $name): int
    {
        return (int) $this->pages->createSection($name, 'text')->getId();
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field, 'The seeded field ' . $name . ' is missing.');

        return $field;
    }

    /**
     * @param array<array-key, mixed> $map
     * @return array<array-key, mixed> the same map, by key
     */
    private function sorted(array $map): array
    {
        ksort($map);

        return $map;
    }
}

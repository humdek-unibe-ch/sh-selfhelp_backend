<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\DataCell;
use App\Entity\DataCol;
use App\Entity\DataRow;
use App\Entity\Language;
use App\Service\CMS\DataQuery\DataFilter;
use App\Service\CMS\DataQuery\DataFilterGroup;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataQuery\DataSort;
use App\Tests\Support\Factories\DataGridFactory;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\Group;

/**
 * The cells of the generic data store with and without a language (P1-A4). A cell has no language when it is the same
 * for everybody (`id_languages` NULL, `language_key` 0) and a language when a person reads it in that language; both
 * may exist for the same row and column. They are created, reloaded and updated through Doctrine, and the filters and
 * sorts of {@see DataQueryEngine} read both by the one order of every read: the requested language, the cell without a
 * language, then the effective default language.
 *
 * | record | cell without a language | German cell | reads in German | reads in English | reads without a language |
 * | --- | --- | --- | --- | --- | --- |
 * | r1 | Zebra | Apfel | Apfel | Zebra | Zebra |
 * | r2 | Mango | | Mango | Mango | Mango |
 * | r3 | | Birne | Birne | Birne (the default language) | Birne (the default language) |
 */
#[Group('text-store')]
final class NoLanguageCellTest extends QaKernelTestCase
{
    use InteractsWithCmsDefaultLanguage;

    private const GERMAN = 1;
    private const ENGLISH = 2;

    private DataQueryEngine $engine;
    private DataGridFactory $grid;
    private int $tableId = 0;
    private int $columnId = 0;
    /** @var array<string, int> */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->writeCmsDefaultLanguage(self::GERMAN);
        $this->engine = $this->service(DataQueryEngine::class);
        $this->grid = new DataGridFactory($this->em->getConnection());

        $this->tableId = $this->grid->table('qa_nl_cells', ['title' => 'text']);
        $this->columnId = self::coerceInt($this->em->getConnection()->fetchOne('SELECT id FROM data_cols WHERE id_data_tables = ? AND field_key = ?', [$this->tableId, 'title']));
        foreach (['r1', 'r2', 'r3'] as $name) {
            $this->rows[$name] = $this->grid->row($this->tableId, null, []);
        }

        $this->persistCell('r1', null, 'Zebra');
        $this->persistCell('r1', self::GERMAN, 'Apfel');
        $this->persistCell('r2', null, 'Mango');
        $this->persistCell('r3', self::GERMAN, 'Birne');
        $this->em->flush();
        $this->em->clear();
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    // -- Doctrine: create, reload, update ---------------------------------------------------------------------------

    public function testCreateACellWithoutALanguageAndATranslatedCellOfTheSameRowAndColumn(): void
    {
        $db = $this->em->getConnection();

        $cells = $db->fetchAllAssociative(
            'SELECT id_languages, language_key, `value` FROM data_cells WHERE id_data_rows = ? AND id_data_cols = ? ORDER BY language_key',
            [$this->rows['r1'], $this->columnId],
        );

        self::assertCount(2, $cells, 'One row and column holds two cells: the one without a language and the German one.');
        self::assertNull($cells[0]['id_languages']);
        self::assertSame(DataCell::NO_LANGUAGE_KEY, self::coerceInt($cells[0]['language_key']));
        self::assertSame('Zebra', $cells[0]['value']);
        self::assertSame(self::GERMAN, self::coerceInt($cells[1]['id_languages']));
        self::assertSame(self::GERMAN, self::coerceInt($cells[1]['language_key']));
        self::assertSame('Apfel', $cells[1]['value']);
    }

    public function testCreateRefusesASecondCellWithoutALanguageAndASecondCellOfTheSameLanguage(): void
    {
        $db = $this->em->getConnection();
        foreach ([null, self::GERMAN] as $languageId) {
            try {
                $db->executeStatement(
                    'INSERT INTO data_cells (id_data_rows, id_data_cols, id_languages, `value`) VALUES (?, ?, ?, ?)',
                    [$this->rows['r1'], $this->columnId, $languageId, 'duplicate'],
                    [ParameterType::INTEGER, ParameterType::INTEGER, $languageId === null ? ParameterType::NULL : ParameterType::INTEGER, ParameterType::STRING],
                );
                self::fail('A second cell for the same row, column and language was created.');
            } catch (UniqueConstraintViolationException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(2, self::coerceInt($db->fetchOne(
            'SELECT COUNT(*) FROM data_cells WHERE id_data_rows = ? AND id_data_cols = ?',
            [$this->rows['r1'], $this->columnId],
        )));
    }

    public function testReloadBothCellsThroughDoctrineAfterTheEntityManagerWasCleared(): void
    {
        $cells = $this->em->getRepository(DataCell::class)->findBy(
            ['dataRow' => $this->rows['r1'], 'dataCol' => $this->columnId],
            ['languageKey' => 'ASC'],
        );

        self::assertCount(2, $cells);
        self::assertNull($cells[0]->getLanguage());
        self::assertSame(0, $cells[0]->getLanguageKey());
        self::assertSame('Zebra', $cells[0]->getValue());
        self::assertInstanceOf(Language::class, $cells[1]->getLanguage());
        self::assertSame(self::GERMAN, $cells[1]->getLanguage()->getId());
        self::assertSame(self::GERMAN, $cells[1]->getLanguageKey());
        self::assertSame('Apfel', $cells[1]->getValue());
    }

    public function testUpdateOneOfTheTwoCellsLeavesTheOtherUntouched(): void
    {
        $repository = $this->em->getRepository(DataCell::class);
        $cells = $repository->findBy(['dataRow' => $this->rows['r1'], 'dataCol' => $this->columnId], ['languageKey' => 'ASC']);
        $cells[0]->setValue('Zebra neu');
        $this->em->flush();
        $this->em->clear();

        $reloaded = $repository->findBy(['dataRow' => $this->rows['r1'], 'dataCol' => $this->columnId], ['languageKey' => 'ASC']);
        self::assertSame(['Zebra neu', 'Apfel'], [$reloaded[0]->getValue(), $reloaded[1]->getValue()]);

        $reloaded[1]->setValue('Apfel neu');
        $this->em->flush();
        $this->em->clear();

        $again = $repository->findBy(['dataRow' => $this->rows['r1'], 'dataCol' => $this->columnId], ['languageKey' => 'ASC']);
        self::assertSame(['Zebra neu', 'Apfel neu'], [$again[0]->getValue(), $again[1]->getValue()]);
        self::assertSame([0, self::GERMAN], [$again[0]->getLanguageKey(), $again[1]->getLanguageKey()], 'The language key follows the language, it is never written.');
    }

    // -- the engine: filter and sort read both ------------------------------------------------------------------------

    public function testFilterReadsTheCellOfTheRequestedLanguageThenTheCellWithoutALanguage(): void
    {
        self::assertSame(['r1'], $this->recordsWhere('Apfel', self::GERMAN), 'The German cell wins in German.');
        self::assertSame([], $this->recordsWhere('Apfel', self::ENGLISH), 'There is no English cell: the German text is not what an English reader sees.');
        self::assertSame(['r1'], $this->recordsWhere('Zebra', self::ENGLISH), 'English has no cell of its own: the cell without a language answers.');
        self::assertSame([], $this->recordsWhere('Zebra', self::GERMAN), 'The German cell hides the cell without a language.');
        self::assertSame(['r1'], $this->recordsWhere('Zebra', DataQuery::NO_LANGUAGE), 'A read without a language starts at the cell without a language.');
        self::assertSame(['r2'], $this->recordsWhere('Mango', self::GERMAN), 'A record that has only the cell without a language is the same in every language.');
        self::assertSame(['r2'], $this->recordsWhere('Mango', self::ENGLISH));
    }

    public function testFilterFallsBackToTheDefaultLanguageWhenNeitherChainLinkHoldsText(): void
    {
        self::assertSame(['r3'], $this->recordsWhere('Birne', self::ENGLISH), 'English has no cell and there is none without a language: the default language answers.');
        self::assertSame(['r3'], $this->recordsWhere('Birne', DataQuery::NO_LANGUAGE));
        self::assertSame(['r3'], $this->recordsWhere('Birne', self::GERMAN));
    }

    public function testSortOrdersByTheValueTheFilterAndTheRowReadInThatLanguage(): void
    {
        self::assertSame(['r1', 'r3', 'r2'], $this->recordsSorted(self::GERMAN), 'German: Apfel, Birne, Mango.');
        self::assertSame(['r3', 'r2', 'r1'], $this->recordsSorted(self::ENGLISH), 'English: Birne (default), Mango, Zebra.');
        self::assertSame(['r3', 'r2', 'r1'], $this->recordsSorted(DataQuery::NO_LANGUAGE), 'Without a language: Birne (default), Mango, Zebra.');

        $descending = $this->engine->run(new DataQuery(
            tableId: $this->tableId,
            sorts: [new DataSort('title', DataSort::DESC)],
            limit: null,
            languageId: self::GERMAN,
        ));
        self::assertSame(['r2', 'r3', 'r1'], array_map(fn (array $row): string => $this->nameOf($row), $descending->rows));
    }

    public function testTheRowsCarryTheValueTheFilterAndTheSortRead(): void
    {
        $rows = $this->engine->run(new DataQuery(tableId: $this->tableId, limit: null, languageId: self::ENGLISH))->rows;

        $byRecord = [];
        foreach ($rows as $row) {
            $byRecord[$this->nameOf($row)] = $row['title'] ?? null;
        }
        self::assertSame(['r1' => 'Zebra', 'r2' => 'Mango', 'r3' => 'Birne'], $byRecord);
    }

    public function testAReadOfAllLanguagesListsTheCellsWithoutALanguageAsARowOfTheirOwn(): void
    {
        $rows = $this->engine->run(new DataQuery(tableId: $this->tableId, limit: null, allLanguages: true))->rows;

        $byRecord = [];
        foreach ($rows as $row) {
            $byRecord[$this->nameOf($row)][] = [array_key_exists('id_languages', $row) ? $row['id_languages'] : 'missing', $row['title'] ?? null];
        }
        self::assertSame([[null, 'Zebra'], [self::GERMAN, 'Apfel']], $byRecord['r1'], 'The cell without a language has no language id and no locale.');
        self::assertSame([[null, 'Mango']], $byRecord['r2']);
        self::assertSame([[self::GERMAN, 'Birne']], $byRecord['r3']);
    }

    // -- helpers ----------------------------------------------------------------------------------------------------

    private function persistCell(string $record, ?int $languageId, string $value): void
    {
        $cell = new DataCell();
        $cell->setDataRow($this->em->getReference(DataRow::class, $this->rows[$record]));
        $cell->setDataCol($this->em->getReference(DataCol::class, $this->columnId));
        $cell->setLanguage($languageId === null ? null : $this->em->getReference(Language::class, $languageId));
        $cell->setValue($value);
        $this->em->persist($cell);
    }

    /** @return list<string> the names (r1..r3) of the records whose title reads as `$value` in the language */
    private function recordsWhere(string $value, int $languageId): array
    {
        $result = $this->engine->run(new DataQuery(
            tableId: $this->tableId,
            filter: new DataFilterGroup(DataFilterGroup::MODE_AND, [new DataFilter('title', DataFilter::OP_EQ, $value)]),
            limit: null,
            languageId: $languageId,
        ));
        $names = array_map(fn (array $row): string => $this->nameOf($row), $result->rows);
        sort($names);

        return $names;
    }

    /** @return list<string> the names of all records, by title ascending in the language */
    private function recordsSorted(int $languageId): array
    {
        $result = $this->engine->run(new DataQuery(
            tableId: $this->tableId,
            sorts: [new DataSort('title', DataSort::ASC)],
            limit: null,
            languageId: $languageId,
        ));

        return array_map(fn (array $row): string => $this->nameOf($row), $result->rows);
    }

    /** @param array<string, mixed> $row */
    private function nameOf(array $row): string
    {
        $recordId = self::coerceInt($row['record_id'] ?? 0);
        $name = array_search($recordId, $this->rows, true);
        self::assertIsString($name, 'A record of this table: ' . $recordId);

        return $name;
    }

}

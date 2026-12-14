<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Exception\ServiceException;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use App\Util\ActionConfig;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the Translations screen reads (contracts C3 and C8): every translatable text of the items the caller may read,
 * with its source in the effective default language, its target, both hashes and the caller's rights.
 *
 * Pinned behaviour: a text of each of the four kinds (page and section text, action text, menu text, record text) is an
 * entry; the entries come ordered by kind, item label and unit id; a text is missing when the target holds nothing or only
 * what the editors count as empty; a deleted page or record is not listed; a caller sees only the items they may read and
 * may save only the texts of the items they may update. The counts of contract C4 are in `TranslationSummaryTest`.
 *
 * @phpstan-import-type EntriesAnswer from TranslationReader
 * @phpstan-import-type TranslationEntry from TranslationReader
 */
#[Group('security')]
final class TranslationReaderTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    private const MARK = 'qa-tf-rd';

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

    private function reader(): TranslationReader
    {
        return $this->service(TranslationReader::class);
    }

    /**
     * @return array{
     *     page: array{page: \App\Entity\Page, section: \App\Entity\Section, pageId: int, sectionId: int, title: string, text: string},
     *     menu: array{itemId: int, label: string},
     *     record: array{tableId: int, tableName: string, rowId: int, sectionId: int, columnKey: string, unit: string},
     *     action: array{actionId: int, subject: string, body: string, block: string, job: string}
     * }
     */
    private function worlds(string $slug): array
    {
        return [
            'page' => $this->pageWorld('qa_tf_rd_' . $slug, 'Titel ' . self::MARK . ' ' . $slug, 'Hallo ' . self::MARK . ' ' . $slug),
            'menu' => $this->menuWorld('Menue ' . self::MARK . ' ' . $slug),
            'record' => $this->recordWorld('qa_tf_rd_' . $slug, 'Datensatz ' . self::MARK . ' ' . $slug),
            'action' => $this->actionWorld('qa_tf_rd_' . $slug, 'qarblock' . $slug . '0001', 'qarjob' . $slug . '00001', 'Betreff ' . self::MARK . ' ' . $slug, 'Text ' . self::MARK . ' ' . $slug),
        ];
    }

    /**
     * The entries of the marked texts of this test, all kinds, in the order of the answer.
     *
     * @return EntriesAnswer
     */
    private function marked(string $status = 'all', ?string $kind = null, int $page = 1, int $perPage = 100): array
    {
        return $this->reader()->entries(self::TARGET, $kind, $status, self::MARK, $page, $perPage);
    }

    /**
     * @param EntriesAnswer $answer
     * @return array<string, TranslationEntry> unit id => entry
     */
    private function byUnit(array $answer): array
    {
        $byUnit = [];
        foreach ($answer['entries'] as $entry) {
            $byUnit[$entry['unit_id']] = $entry;
        }

        return $byUnit;
    }

    public function testEveryKindOfTextIsAnEntryWithItsSourceAndAMissingTarget(): void
    {
        $world = $this->worlds('all');

        $answer = $this->marked();
        $entries = $this->byUnit($answer);

        self::assertSame(self::TARGET, $answer['language_id']);
        self::assertSame(self::SOURCE, $answer['source_language_id'], 'The source is the effective default language.');
        $units = [
            $world['action']['subject'], $world['action']['body'], $world['menu']['label'],
            $world['page']['title'], $world['page']['text'], $world['record']['unit'],
        ];
        self::assertEqualsCanonicalizing($units, array_keys($entries), 'Each text of the four kinds is one unit.');
        self::assertSame(6, $answer['total']);

        $title = $entries[$world['page']['title']];
        self::assertSame('page', $title['kind']);
        self::assertSame($world['page']['pageId'], $title['item_id']);
        self::assertSame('qa_tf_rd_all', $title['item_label'], 'A page is named by its keyword.');
        self::assertSame('Titel ' . self::MARK . ' all', $title['source']);
        self::assertSame(hash('sha256', 'Titel ' . self::MARK . ' all'), $title['source_hash'], 'The hash is the SHA-256 of the stored value.');
        self::assertNull($title['target']);
        self::assertSame('', $title['target_hash'], 'A missing value has the empty hash.');
        self::assertTrue($title['missing']);
        self::assertTrue($title['can_update']);
        self::assertNull($title['locked_by']);
        self::assertNull($title['expected_version']);
        self::assertContains($title['format'], ['text', 'markdown', 'html']);
        self::assertNotSame('', $title['context']);

        $text = $entries[$world['page']['text']];
        self::assertSame('html', $text['format'], 'K1a: a section textarea stores HTML.');
        self::assertSame('textarea', $text['field_type'], 'K1: a section text field is textarea.');
        self::assertSame('text', $text['field_name']);
        self::assertSame(
            ['context' => 'section', 'id' => $world['page']['sectionId']],
            $text['variables'],
            'K1: section units point at their section for {{ variables.',
        );

        self::assertSame('title', $title['field_name']);
        self::assertSame('text', $title['format'], 'K1a: page title is a plain identifier.');
        self::assertNotSame('', $title['field_type']);
        self::assertSame(['context' => 'page', 'id' => $world['page']['pageId']], $title['variables']);

        $record = $entries[$world['record']['unit']];
        self::assertSame('record', $record['kind']);
        self::assertSame($world['record']['rowId'], $record['item_id']);
        self::assertSame(1, $record['expected_version'], 'A record text carries the version of its record.');
        self::assertSame('text', $record['format'], 'K1a: record cells are plain text.');
        self::assertSame('text', $record['field_type']);
        self::assertNull($record['field_name']);
        self::assertNull($record['variables']);

        $menu = $entries[$world['menu']['label']];
        self::assertSame('navigation_item', $menu['kind']);
        self::assertSame('text', $menu['format']);
        self::assertSame('text', $menu['field_type']);
        self::assertNull($menu['variables']);

        $action = $entries[$world['action']['body']];
        self::assertSame('action', $action['kind']);
        self::assertSame('qa_tf_rd_all', $action['item_label']);
        self::assertSame('html', $action['format'], 'K1a: action body stores HTML.');
        self::assertSame('textarea', $action['field_type'], 'K1: an action body uses the rich-text editor.');
        self::assertSame('action', $action['variables']['context'] ?? null);
        self::assertIsInt($action['variables']['id'] ?? null, 'K1: action variables name the source data table.');

        $subject = $entries[$world['action']['subject']];
        self::assertSame('html', $subject['format'], 'K1a: action subject stores HTML.');
    }

    public function testTheEntriesComeOrderedByKindItemLabelAndUnitId(): void
    {
        $this->worlds('ord');
        $this->pageWorld('qa_tf_rd_ord_a', 'A ' . self::MARK, 'A text ' . self::MARK);

        $kinds = [];
        $pageLabels = [];
        $units = [];
        foreach ($this->marked()['entries'] as $entry) {
            $kinds[] = $entry['kind'];
            if ($entry['kind'] === 'page') {
                $pageLabels[] = $entry['item_label'];
            }
            $units[] = $entry['unit_id'];
        }

        self::assertSame(['action', 'action', 'navigation_item', 'page', 'page', 'record', 'section', 'section'], $kinds, 'Alphabetical by kind.');
        self::assertSame(['qa_tf_rd_ord', 'qa_tf_rd_ord_a'], $pageLabels, 'Within a kind by item label.');
        self::assertCount(8, array_unique($units));

        $again = [];
        foreach ($this->marked()['entries'] as $entry) {
            $again[] = $entry['unit_id'];
        }
        self::assertSame($units, $again, 'The same request gives the same order, so a page break never repeats or skips a text.');
    }

    public function testATextIsMissingWhenTheTargetHoldsNothingOrOnlyWhatCountsAsEmpty(): void
    {
        $world = $this->pageWorld('qa_tf_rd_empty', 'Titel ' . self::MARK, 'Hallo ' . self::MARK);
        $this->setPageTitle($world['page'], self::TARGET, '   ');

        $missing = $this->byUnit($this->marked('missing'));
        self::assertArrayHasKey($world['title'], $missing, 'Whitespace is not a translation.');
        self::assertNull($missing[$world['title']]['target']);

        $this->setPageTitle($world['page'], self::TARGET, 'Title ' . self::MARK);
        $missing = $this->byUnit($this->marked('missing'));
        $all = $this->byUnit($this->marked('all'));

        self::assertArrayNotHasKey($world['title'], $missing, 'A translated text is no longer missing.');
        self::assertArrayHasKey($world['text'], $missing);
        self::assertArrayHasKey($world['title'], $all, 'The `all` status lists it with its target.');
        self::assertSame('Title ' . self::MARK, $all[$world['title']]['target']);
        self::assertSame(hash('sha256', 'Title ' . self::MARK), $all[$world['title']]['target_hash']);
        self::assertFalse($all[$world['title']]['missing']);
    }

    public function testKindQueryAndPagingNarrowTheAnswer(): void
    {
        $this->worlds('flt');

        $pages = $this->marked('all', 'page');
        self::assertSame(1, $pages['total'], 'A page has its title; the text of its section is a section text.');
        self::assertSame(1, $this->marked('all', 'section')['total']);
        $perPage = $this->marked('all', null, 2, 2);
        self::assertSame(6, $perPage['total'], 'The total is the number of matching texts, not of the page.');
        self::assertSame(2, $perPage['page']);
        self::assertSame(2, $perPage['per_page']);
        self::assertCount(2, $perPage['entries']);

        $byLabel = $this->reader()->entries(self::TARGET, 'page', 'all', 'qa_tf_rd_flt', 1, 100);
        self::assertSame(1, $byLabel['total'], 'The query also matches the label of the item.');
        $none = $this->reader()->entries(self::TARGET, null, 'all', 'qa-no-such-text', 1, 100);
        self::assertSame(0, $none['total']);
        self::assertSame([], $none['entries']);
    }

    public function testADeletedPageAndADeletedRecordAreNotListed(): void
    {
        $page = $this->pageWorld('qa_tf_rd_gone', 'Titel ' . self::MARK, 'Hallo ' . self::MARK);
        $record = $this->recordWorld('qa_tf_rd_gone', 'Datensatz ' . self::MARK);
        self::assertCount(3, $this->marked()['entries']);

        $this->db()->executeStatement('UPDATE pages SET deleted_at = UTC_TIMESTAMP() WHERE id = ?', [$page['pageId']]);
        $this->db()->executeStatement('UPDATE data_rows SET deleted_at = UTC_TIMESTAMP() WHERE id = ?', [$record['rowId']]);

        self::assertSame([], $this->byUnit($this->marked()), 'A page or a record that is marked deleted has no texts to translate.');
    }

    public function testTheTargetMustBeARealLanguageAndTheDefaultLanguageListsOnlyTheGlobalValuesAndTheSystemTexts(): void
    {
        $this->pageWorld('qa_tf_rd_default', 'Seite ' . self::MARK, 'Text ' . self::MARK);
        $default = $this->reader()->entries(self::SOURCE, null, 'all', null, 1, 200);
        foreach ($default['entries'] as $entry) {
            self::assertContains($entry['kind'], ['global', 'system'], 'The default language is a target only for the global values and the system texts.');
        }

        foreach ([0, 99999] as $languageId) {
            try {
                $this->reader()->entries($languageId, null, 'missing', null, 1, 25);
                self::fail('Language ' . $languageId . ' must be refused.');
            } catch (ServiceException $e) {
                self::assertSame(400, $e->getCode());
                self::assertSame('invalid_language', $e->getMessage());
                self::assertSame('invalid_language', $e->getData()['code'] ?? null);
            }
        }
    }

    public function testACallerSeesOnlyTheItemsTheyMayReadAndSavesOnlyWhatTheyMayUpdate(): void
    {
        $own = $this->pageWorld('qa_tf_rd_own', 'Eigen ' . self::MARK, 'Eigener Text ' . self::MARK);
        $other = $this->pageWorld('qa_tf_rd_other', 'Fremd ' . self::MARK, 'Fremder Text ' . self::MARK);
        $record = $this->recordWorld('qa_tf_rd_rights', 'Datensatz ' . self::MARK);
        $action = $this->actionWorld('qa_tf_rd_rights', 'qarblockrights0001', 'qarjobrights00001', 'Betreff ' . self::MARK, 'Text ' . self::MARK);

        $reader = $this->persona('tf_reader', ['admin.access', 'admin.page.read', 'admin.data.read', 'admin.action.read']);
        $this->grants()->grantPageAccess($reader['role'], $own['pageId'], DataAccessSecurityService::PERMISSION_READ);
        $this->grants()->grantDataTableAccess($reader['role'], $record['tableId'], DataAccessSecurityService::PERMISSION_READ);
        $this->grants()->grantActionAccess($reader['role'], $action['actionId'], DataAccessSecurityService::PERMISSION_READ);
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $reader['user']->getId());

        $this->actAs($reader['user']);
        $entries = $this->byUnit($this->marked());

        self::assertEqualsCanonicalizing(
            [$own['title'], $own['text'], $record['unit'], $action['subject'], $action['body']],
            array_keys($entries),
            'Only the page, table and action the role may read; not the other page.',
        );
        self::assertArrayNotHasKey($other['title'], $entries);
        foreach ($entries as $entry) {
            self::assertFalse($entry['can_update'], 'A read grant does not allow a save.');
        }

        // A grant to update without the permission to update is nothing: the route permission is the second key.
        $grantOnly = $this->persona('tf_grant_only', ['admin.access', 'admin.page.read']);
        $this->grants()->grantPageAccess($grantOnly['role'], $own['pageId'], DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $this->actAs($grantOnly['user']);
        $entries = $this->byUnit($this->marked());
        self::assertEqualsCanonicalizing([$own['title'], $own['text']], array_keys($entries), 'Without admin.data.read and admin.action.read the records and actions are not read.');
        self::assertFalse($entries[$own['title']]['can_update'], 'The permission admin.page.update is missing, whatever the grant says.');

        // Both keys: the route permission and the grant on the item.
        $writer = $this->persona('tf_writer', ['admin.access', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess($writer['role'], $own['pageId'], DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $this->actAs($writer['user']);
        $entries = $this->byUnit($this->marked());
        self::assertTrue($entries[$own['title']]['can_update']);
        self::assertTrue($entries[$own['text']]['can_update']);
        self::assertArrayNotHasKey($other['title'], $entries);

        // A page the caller may read but not update is listed with `can_update` false; the same persona on the other page
        // sees nothing at all.
        $readsOther = $this->persona('tf_reads_other', ['admin.access', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess($readsOther['role'], $other['pageId'], DataAccessSecurityService::PERMISSION_READ);
        $this->actAs($readsOther['user']);
        $entries = $this->byUnit($this->marked());
        self::assertEqualsCanonicalizing([$other['title'], $other['text']], array_keys($entries));
        self::assertFalse($entries[$other['title']]['can_update'], 'The grant on the page says read only.');
    }

    public function testTheTextsOfARandomizedActionAreHiddenFromACallerWhoMayNotSeeItsArms(): void
    {
        $blocks = [];
        $texts = [];
        foreach (['a', 'b'] as $letter) {
            $block = 'qarblindblk' . $letter . '0001';
            $job = 'qarblindjob' . $letter . '0001';
            $blocks[] = $this->block($block, [$this->keyedEmailJob($block, $job)]);
            $texts = [...$texts, ...$this->texts($block, $job, 'Betreff ' . self::MARK . ' ' . $letter, 'Text ' . self::MARK . ' ' . $letter)];
        }
        $created = $this->asAdmin()->createAction([
            'name' => 'qa_tf_rd_blind',
            'id_action_trigger_types' => $this->triggerTypeId('finished'),
            'id_data_tables' => $this->tableId(),
            'config' => $this->config($blocks, [
                ActionConfig::RANDOMIZE => true,
                ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1],
            ]),
            'translations' => $texts,
        ]);
        $actionId = self::coerceInt($created['id']);

        $permissions = ['admin.access', 'admin.action.read'];
        $blind = $this->persona('tf_blind', $permissions);
        $sighted = $this->persona('tf_sighted', [...$permissions, 'admin.action.arms.read']);
        foreach ([$blind, $sighted] as $persona) {
            $this->grants()->grantActionAccess($persona['role'], $actionId, DataAccessSecurityService::PERMISSION_READ);
            $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $persona['user']->getId());
        }

        $this->actAs($blind['user']);
        self::assertSame([], $this->marked()['entries'], 'Without admin.action.arms.read the texts of the arms are not listed.');

        $this->actAs($sighted['user']);
        self::assertCount(4, $this->marked()['entries'], 'With the right the subject and the body of both arms are listed.');
    }

    public function testTheHashOfAValueIsTheSha256OfItsExactBytes(): void
    {
        self::assertSame('', TranslationUnitRow::hashOf(null), 'A missing value has the empty hash.');
        self::assertSame(hash('sha256', "Zürich\n"), TranslationUnitRow::hashOf("Zürich\n"), 'No trimming, no normalising: the exact stored value.');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', TranslationUnitRow::hashOf('x'));
    }
}

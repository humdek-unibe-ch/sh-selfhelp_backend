<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageDraftVersionService;
use App\Service\CMS\Admin\PageEditLockService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\CMS\DataService;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationAccess;
use App\Service\CMS\Translation\TranslationAdapters;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationSaveService;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\CMS\Translation\TranslationWrite;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNotifier;
use App\Service\Sync\SyncTag;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * The save of the Translations screen (contracts C5 and C9) against the real domain services.
 *
 * Pinned behaviour: a text is written through the item's own service, in the item's own transaction, so a page gets one
 * new draft version for all its texts of one request and the published copy stays as it was, an action gets one new
 * version, a menu item one `navigation_item` revision with the door `translation`, a record one new version and no action
 * runs; every refusal is one reason and leaves the other texts of the request saved; a repeated request is `unchanged`.
 */
#[Group('security')]
final class TranslationSaveTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    /** @var list<int> pages whose edit lock this test took, so the next test (and run) does not find it */
    private array $lockedPages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useGermanAsSource();
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        foreach ($this->lockedPages as $pageId) {
            $this->service(PageEditLockService::class)->forget($pageId);
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    // -- helpers ---------------------------------------------------------------------------------------------------

    /**
     * The text of one unit as the person's screen showed it: its value and the two hashes and the version they carry.
     *
     * @return array{unit_id: string, value: string, source_hash: string, seen_target_hash: string, expected_version: int|null, context_page_id?: int|null}
     */
    private function request(string $unitId, string $value, int $languageId = self::TARGET, ?int $contextPageId = null): array
    {
        $reader = $this->service(TranslationReader::class);
        foreach ($reader->readableUnits() as $unit) {
            if ($unit->unitId === $unitId) {
                $entry = $reader->entryOf($unit, self::SOURCE, $languageId);

                $request = [
                    'unit_id' => $unitId,
                    'value' => $value,
                    'source_hash' => $entry['source_hash'],
                    'seen_target_hash' => $entry['target_hash'],
                    'expected_version' => $entry['expected_version'],
                ];

                return $contextPageId === null ? $request : $request + ['context_page_id' => $contextPageId];
            }
        }
        self::fail('The unit ' . $unitId . ' is not one the caller reads.');
    }

    /**
     * @param list<array{unit_id: string, value: string, source_hash: string, seen_target_hash: string, expected_version: int|null, context_page_id?: int|null}> $entries
     * @return array{saved: int, unchanged: int, refused: int, results: list<array{unit_id: string, status: string, reason?: string}>, actions_with_queued_jobs: list<array{action_id: int, name: string, queued: int}>}
     */
    private function save(array $entries, ?string $queuedJobs = null, int $languageId = self::TARGET): array
    {
        return $this->service(TranslationSaveService::class)->save($languageId, $queuedJobs, $entries);
    }

    /**
     * @param array{results: list<array{unit_id: string, status: string, reason?: string}>} $answer
     * @return array{status: string, reason: string|null}
     */
    private function resultOf(array $answer, string $unitId): array
    {
        foreach ($answer['results'] as $result) {
            if ($result['unit_id'] === $unitId) {
                return ['status' => $result['status'], 'reason' => $result['reason'] ?? null];
            }
        }
        self::fail('No result for ' . $unitId);
    }

    private function pageField(int $pageId, string $field, int $languageId = self::TARGET): ?string
    {
        $value = $this->db()->fetchOne(
            "SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'page'") . " AND owner_id = ? AND text_key = ? AND id_languages = ?",
            [$pageId, $field, $languageId],
        );

        return $value === false ? null : self::coerceString($value);
    }

    private function sectionField(int $sectionId, string $field, int $languageId = self::TARGET): ?string
    {
        $value = $this->db()->fetchOne(
            "SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = ? AND text_key = ? AND id_languages = ?",
            [$sectionId, $field, $languageId],
        );

        return $value === false ? null : self::coerceString($value);
    }

    private function draftVersion(int $pageId): int
    {
        return $this->service(PageDraftVersionService::class)->current($pageId) ?? 0;
    }

    private function revisionVersion(string $kind, int $itemId): int
    {
        return self::coerceInt($this->db()->fetchOne('SELECT COALESCE(MAX(version), 0) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId('?') . ' AND item_id = ?', [$kind, $itemId]));
    }

    /** The lookup code of the door of the newest revision of an item. */
    private function newestDoor(string $kind, int $itemId): string
    {
        return self::coerceString($this->db()->fetchOne(
            'SELECT l.lookup_code FROM revisions r INNER JOIN lookups l ON l.id = r.id_sources WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId('?') . ' AND r.item_id = ? ORDER BY r.version DESC LIMIT 1',
            [$kind, $itemId],
        ));
    }

    /** @return list<string> every tag the notices of this test told to anybody */
    private function tagsTold(): array
    {
        $tags = [];
        foreach ($this->service(ChangeNotifier::class)->pending() as $topicTags) {
            foreach ($topicTags as $tag) {
                $tags[] = $tag;
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * A cache entry in a scope; its computing function runs again only when the scope was cleared.
     */
    private function probe(string $category, ?string $scope, int $scopeId, int &$computes): string
    {
        $cache = $this->service(CacheService::class)->withCategory($category);
        if ($scope !== null) {
            $cache = $cache->withEntityScope($scope, $scopeId);
        }
        $value = $cache->getItem('qa_tf_probe_' . $category . '_' . $scopeId, static function () use (&$computes): string {
            ++$computes;

            return 'computed-' . $computes;
        });

        return $value;
    }

    // -- F1-P1-A5: every listed page/section unit is writable; orphan page fields are not listed ---------------

    public function testEveryListedPageAndSectionUnitSavesAndOrphanPageFieldsAreNotListed(): void
    {
        // Cause (round 1): the store can hold a text under a key the page's type does not own (the page type of the
        // world has no field `label`). Listing it made the save answer 400 "Fields … do not belong to page type",
        // mapped to invalid_value. Fix: list only the fields of the page type.
        $world = $this->pageWorld('qa_tf_sv_all_units', 'Titel alle', 'Hallo alle');
        $this->service(TextStore::class)->write(TextStore::OWNER_PAGE, $world['pageId'], 'label', self::SOURCE, 'Orphan text');
        $orphanUnit = TranslationUnitId::text(TranslationKind::PAGE, $world['pageId'], 'label');
        $listedOrphan = false;
        foreach ($this->service(TranslationReader::class)->readableUnits('page') as $unit) {
            if ($unit->unitId === $orphanUnit) {
                $listedOrphan = true;
                break;
            }
        }
        self::assertFalse(
            $listedOrphan,
            $orphanUnit . ' is a stored text under a key that is not a field of the page type (label is not on it); it must not be listed.',
        );

        $requests = [];
        foreach ($this->service(TranslationReader::class)->readableUnits() as $unit) {
            if (!str_starts_with($unit->unitId, 'text:page:' . $world['pageId'] . ':') && !str_starts_with($unit->unitId, 'text:section:' . $world['sectionId'] . ':')) {
                continue;
            }
            if (!$unit->canUpdate) {
                continue;
            }
            $entry = $this->service(TranslationReader::class)->entryOf($unit, self::SOURCE, self::TARGET);
            $value = $entry['format'] === 'html'
                ? '<p class="single-line-paragraph">Saved ' . $unit->fieldName . '</p>'
                : 'Saved ' . ($unit->fieldName ?? 'text');
            $requests[] = [
                'unit_id' => $unit->unitId,
                'value' => $value,
                'source_hash' => $entry['source_hash'],
                'seen_target_hash' => $entry['target_hash'],
                'expected_version' => $entry['expected_version'],
            ];
        }
        self::assertNotSame([], $requests, 'The page under test must expose at least one writable unit.');

        $answer = $this->save($requests);
        foreach ($answer['results'] as $result) {
            self::assertNotSame(
                'invalid_value',
                $result['reason'] ?? null,
                'Listed unit ' . $result['unit_id'] . ' must save with a valid value; got ' . ($result['reason'] ?? $result['status']),
            );
            self::assertContains($result['status'], ['saved', 'unchanged']);
        }
    }

    // -- A3: a save per kind ---------------------------------------------------------------------------------------

    public function testPageTextsBecomeOneNewDraftVersionAndThePublishedViewStaysAsItWas(): void
    {
        $world = $this->pageWorld('qa_tf_sv_page', 'Titel', 'Hallo Welt');
        $this->service(PageVersionService::class)->createAndPublishVersion($world['pageId']);
        $published = $this->db()->fetchOne('SELECT published_json FROM pages WHERE id = ?', [$world['pageId']]);
        self::assertIsString($published, 'The page has a published copy.');
        $draftBefore = $this->draftVersion($world['pageId']);

        $computes = 0;
        $this->probe(CacheService::CATEGORY_PAGES, CacheService::ENTITY_SCOPE_PAGE, $world['pageId'], $computes);
        $this->probe(CacheService::CATEGORY_PAGES, CacheService::ENTITY_SCOPE_PAGE, $world['pageId'], $computes);
        self::assertSame(1, $computes, 'The probe is cached before the save.');
        $this->service(ChangeNotifier::class)->reset();

        $answer = $this->save([$this->request($world['title'], 'Title'), $this->request($world['text'], 'Hello world')]);

        self::assertSame(2, $answer['saved']);
        self::assertSame(['status' => 'saved', 'reason' => null], $this->resultOf($answer, $world['title']));
        self::assertSame(['status' => 'saved', 'reason' => null], $this->resultOf($answer, $world['text']));
        self::assertSame('Title', $this->pageField($world['pageId'], 'title'));
        self::assertSame('Hello world', $this->sectionField($world['sectionId'], 'text'));
        self::assertSame('Titel', $this->pageField($world['pageId'], 'title', self::SOURCE), 'The source text is not touched.');
        self::assertSame($draftBefore + 2, $this->draftVersion($world['pageId']), 'The page text and the section text are two owner writes: each raises the draft version once.');
        self::assertSame($published, $this->db()->fetchOne('SELECT published_json FROM pages WHERE id = ?', [$world['pageId']]), 'The published copy is as it was: the texts go live with the next publish.');

        self::assertContains(SyncTag::pageDraft($world['pageId']), $this->tagsTold(), 'The editors of the page hear that its draft changed.');
        $this->probe(CacheService::CATEGORY_PAGES, CacheService::ENTITY_SCOPE_PAGE, $world['pageId'], $computes);
        self::assertSame(2, $computes, 'The cache scope of the page was cleared.');

        $entry = $this->request($world['title'], 'Title');
        self::assertSame(hash('sha256', 'Title'), $entry['seen_target_hash'], 'The screen now shows the saved text.');
    }

    public function testAnActionsTextsBecomeOneNewVersionOfTheAction(): void
    {
        $world = $this->actionWorld('qa_tf_sv_action', 'qasvblock0000001', 'qasvjob000000001', 'Betreff', 'Text');
        $versionBefore = $this->revisionVersion('action', $world['actionId']);
        $configBefore = $this->db()->fetchOne('SELECT config FROM actions WHERE id = ?', [$world['actionId']]);

        $answer = $this->save([$this->request($world['subject'], 'Subject'), $this->request($world['body'], 'Body')]);

        self::assertSame(2, $answer['saved']);
        self::assertSame($versionBefore + 1, $this->revisionVersion('action', $world['actionId']), 'The texts of an action are one new version of the action.');
        $stored = $this->db()->fetchAllKeyValue(
            "SELECT text_key, content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'action'") . " AND owner_id = ? AND id_languages = ?",
            [$world['actionId'], self::TARGET],
        );
        self::assertContains('Subject', $stored);
        self::assertContains('Body', $stored);
        self::assertSame($configBefore, $this->db()->fetchOne('SELECT config FROM actions WHERE id = ?', [$world['actionId']]), 'Only the texts changed.');
        self::assertSame([], $answer['actions_with_queued_jobs']);
    }

    public function testAMenuTextIsAnItemRevisionOfTheDoorTranslationAndClearsTheNavigationCaches(): void
    {
        $world = $this->menuWorld('QA Rechtliches');
        $before = $this->revisionVersion('navigation_item', $world['itemId']);
        $computes = 0;
        $this->probe(CacheService::CATEGORY_NAVIGATION, null, $world['itemId'], $computes);
        $this->probe(CacheService::CATEGORY_NAVIGATION, null, $world['itemId'], $computes);
        self::assertSame(1, $computes);
        $this->service(ChangeNotifier::class)->reset();

        $answer = $this->save([$this->request($world['label'], 'QA Legal')]);

        self::assertSame(1, $answer['saved']);
        self::assertSame(
            'QA Legal',
            $this->db()->fetchOne("SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'navigation_item'") . " AND text_key = 'label' AND owner_id = ? AND id_languages = ?", [$world['itemId'], self::TARGET]),
        );
        self::assertSame($before + 1, $this->revisionVersion('navigation_item', $world['itemId']), 'One revision of the item.');
        self::assertSame(LookupService::DATA_REVISION_SOURCES_TRANSLATION, $this->newestDoor('navigation_item', $world['itemId']), 'The history says it was the Translations screen.');
        $this->probe(CacheService::CATEGORY_NAVIGATION, null, $world['itemId'], $computes);
        self::assertSame(2, $computes, 'The navigation caches were cleared.');
        self::assertContains(SyncTag::NAVIGATION, $this->tagsTold(), 'Everybody hears that the navigation changed.');
    }

    public function testARecordTextNeedsItsVersionAndRunsNoAction(): void
    {
        $world = $this->recordWorld('qa_tf_sv_rec', 'Datensatz');
        $this->action(
            'qa_tf_sv_rec_action',
            $this->config([$this->block('qasvrecblock00001', [$this->keyedEmailJob('qasvrecblock00001', 'qasvrecjob0000001')])]),
            LookupService::ACTION_TRIGGER_TYPES_UPDATED,
            $world['tableName'],
        );
        $this->planInProcess(false);
        $jobsBefore = count($this->planningJobRows());
        $versionBefore = self::coerceInt($this->db()->fetchOne('SELECT version FROM data_rows WHERE id = ?', [$world['rowId']]));
        self::assertSame(1, $versionBefore);

        $request = $this->request($world['unit'], 'Record text');
        self::assertSame(1, $request['expected_version']);
        $answer = $this->save([$request]);

        self::assertSame(1, $answer['saved']);
        self::assertSame(
            'Record text',
            $this->db()->fetchOne(
                'SELECT c.value FROM data_cells c INNER JOIN data_cols dc ON dc.id = c.id_data_cols WHERE c.id_data_rows = ? AND dc.field_key = ? AND c.id_languages = ?',
                [$world['rowId'], $world['columnKey'], self::TARGET],
            ),
        );
        self::assertSame(2, self::coerceInt($this->db()->fetchOne('SELECT version FROM data_rows WHERE id = ?', [$world['rowId']])), 'The record has a new version.');
        self::assertSame(LookupService::DATA_REVISION_SOURCES_TRANSLATION, $this->newestDoor('record', $world['rowId']));
        self::assertCount($jobsBefore, $this->planningJobRows(), 'A translation is not an event of the participant: no action is planned.');

        // The same table, the same action, a save of another door: it is planned (so the check above can fail).
        $this->service(DataService::class)->saveData(
            $world['tableName'],
            [$world['columnKey'] => [['language_id' => self::SOURCE, 'value' => 'Neu']]],
            LookupService::TRANSACTION_BY_BY_USER,
            ['record_id' => $world['rowId']],
            false,
        );
        self::assertCount($jobsBefore + 1, $this->planningJobRows(), 'A normal save of the record plans the action.');
    }

    // -- A4: the refusals -------------------------------------------------------------------------------------------

    public function testAnUnknownOrMalformedUnitIsNotFoundAndTheOtherTextsAreSaved(): void
    {
        $world = $this->pageWorld('qa_tf_sv_notfound');
        $gone = $this->pageWorld('qa_tf_sv_gone');
        $this->db()->executeStatement('UPDATE pages SET deleted_at = UTC_TIMESTAMP() WHERE id = ?', [$gone['pageId']]);
        $missing = TranslationUnitId::text(TranslationKind::PAGE, 99999999, 'title');

        $answer = $this->save([
            ['unit_id' => 'nonsense', 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null],
            ['unit_id' => $missing, 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null],
            ['unit_id' => $gone['title'], 'value' => 'x', 'source_hash' => hash('sha256', 'Titel'), 'seen_target_hash' => '', 'expected_version' => null],
            $this->request($world['title'], 'Title'),
        ]);

        self::assertSame(['status' => 'refused', 'reason' => 'not_found'], $this->resultOf($answer, 'nonsense'));
        self::assertSame(['status' => 'refused', 'reason' => 'not_found'], $this->resultOf($answer, $missing));
        self::assertSame(['status' => 'refused', 'reason' => 'not_found'], $this->resultOf($answer, $gone['title']), 'A deleted page has no texts to translate.');
        self::assertSame(['status' => 'saved', 'reason' => null], $this->resultOf($answer, $world['title']), 'The refusals do not stop the other texts.');
        self::assertSame(1, $answer['saved']);
        self::assertSame(3, $answer['refused']);
        self::assertSame(
            ['nonsense', $missing, $gone['title'], $world['title']],
            array_map(static fn (array $result): string => $result['unit_id'], $answer['results']),
            'The results come in the order of the request.',
        );
    }

    public function testACallerWhoMayOnlyReadIsRefusedWithNoRightAndNothingIsWritten(): void
    {
        $world = $this->pageWorld('qa_tf_sv_noright');
        $reader = $this->persona('tf_sv_reader', ['admin.access', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess($reader['role'], $world['pageId'], DataAccessSecurityService::PERMISSION_READ);
        $this->actAs($reader['user']);
        $draft = $this->draftVersion($world['pageId']);

        $answer = $this->save([$this->request($world['title'], 'Title')]);

        self::assertSame(['status' => 'refused', 'reason' => 'no_right'], $this->resultOf($answer, $world['title']));
        self::assertNull($this->pageField($world['pageId'], 'title'));
        self::assertSame($draft, $this->draftVersion($world['pageId']));
    }

    public function testASecondSaveOfTheSameTextIsUnchangedAndWritesNoNewVersion(): void
    {
        $world = $this->pageWorld('qa_tf_sv_unchanged');
        $first = $this->save([$this->request($world['title'], 'Title')]);
        self::assertSame(1, $first['saved']);
        $draft = $this->draftVersion($world['pageId']);

        $again = $this->save([$this->request($world['title'], 'Title')]);

        self::assertSame(['status' => 'unchanged', 'reason' => null], $this->resultOf($again, $world['title']));
        self::assertSame(1, $again['unchanged']);
        self::assertSame(0, $again['saved']);
        self::assertSame($draft, $this->draftVersion($world['pageId']), 'A repeated request is harmless: no new version.');

        $stale = $this->save([['unit_id' => $world['title'], 'value' => 'Title', 'source_hash' => 'f', 'seen_target_hash' => 'f', 'expected_version' => null]]);
        self::assertSame('unchanged', $this->resultOf($stale, $world['title'])['status'], 'A stale screen does not matter when the text is already what the person wants.');
    }

    #[TestDox('A section text written from a view that went stale while the writer waited for the row lock is judged again under the lock and refused target_changed')]
    public function testASectionTextWrittenFromAViewThatWentStaleBeforeTheLockIsJudgedAgainAndRefused(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_save_race', 'Gemeinsam');
        $caller = $this->service(TranslationAccess::class)->caller();
        $adapter = $this->service(TranslationAdapters::class)->for(TranslationKind::SECTION);
        self::assertNotNull($adapter);

        // Two writers read the text while it is still missing in English
        $views = $adapter->units($caller, [$world['sectionId']]);
        self::assertCount(1, $views, 'One unit though two pages show the text.');
        $view = $views[0];
        $parsed = TranslationUnitId::parse($world['unit']);
        self::assertNotNull($parsed);
        $second = new TranslationWrite(
            $parsed,
            'Second',
            TranslationUnitRow::hashOf($view->shownIn(self::SOURCE)),
            TranslationUnitRow::hashOf($view->shownIn(self::TARGET)),
            null,
            $view,
            $world['pageBId'],
        );

        // The first one writes through page A and commits
        self::assertSame(['status' => 'saved', 'reason' => null], $this->resultOf($this->save([$this->request($world['unit'], 'First', self::TARGET, $world['pageAId'])]), $world['unit']));

        // The second one passed its own judgement on the old view; it now holds the row lock and is judged on what is stored
        $versions = [$this->draftVersion($world['pageAId']), $this->draftVersion($world['pageBId'])];
        self::assertSame([$world['unit'] => TranslationRefusal::TARGET_CHANGED], $adapter->write($caller, self::TARGET, [$second], null));
        self::assertSame('First', $this->sectionField($world['sectionId'], 'text'), 'The refused write changed nothing.');
        self::assertSame($versions, [$this->draftVersion($world['pageAId']), $this->draftVersion($world['pageBId'])], 'And moved no draft version.');
    }

    public function testATextOfAPageThatAnotherPersonEditsIsRefusedWithPageLocked(): void
    {
        $world = $this->pageWorld('qa_tf_sv_locked');
        $other = $this->persona('tf_sv_locker', ['admin.access', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess($other['role'], $world['pageId'], DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $this->lockedPages[] = $world['pageId'];
        $this->service(PageEditLockService::class)->acquire($world['pageId'], $other['user']);
        $request = $this->request($world['title'], 'Title');
        $draft = $this->draftVersion($world['pageId']);

        $answer = $this->save([$request]);

        self::assertSame(['status' => 'refused', 'reason' => 'page_locked'], $this->resultOf($answer, $world['title']));
        self::assertNull($this->pageField($world['pageId'], 'title'));
        self::assertSame($draft, $this->draftVersion($world['pageId']));

        $this->service(PageEditLockService::class)->release($world['pageId'], (int) $other['user']->getId());
        $this->service(TranslationReader::class)->reset(); // a new request: the reader reads the locks again
        $answer = $this->save([$request]);
        self::assertSame('saved', $this->resultOf($answer, $world['title'])['status'], 'When the lock is gone the same text is saved.');
    }

    public function testASourceThatChangedAfterThePersonSawItIsRefused(): void
    {
        $world = $this->pageWorld('qa_tf_sv_source');
        $request = $this->request($world['title'], 'Title');
        $this->setPageTitle($world['page'], self::SOURCE, 'Neuer Titel');

        $answer = $this->save([$request]);

        self::assertSame(['status' => 'refused', 'reason' => 'source_changed'], $this->resultOf($answer, $world['title']));
        self::assertNull($this->pageField($world['pageId'], 'title'));
    }

    public function testATargetThatChangedAfterThePersonSawItIsRefused(): void
    {
        $world = $this->pageWorld('qa_tf_sv_target');
        $request = $this->request($world['title'], 'My title');
        $this->setPageTitle($world['page'], self::TARGET, 'Their title');

        $answer = $this->save([$request]);

        self::assertSame(['status' => 'refused', 'reason' => 'target_changed'], $this->resultOf($answer, $world['title']));
        self::assertSame('Their title', $this->pageField($world['pageId'], 'title'), 'The other person\'s text is not overwritten.');
    }

    public function testARecordThatChangedAfterThePersonSawItIsRefusedAsStaleAndNeedsAVersionAtAll(): void
    {
        $world = $this->recordWorld('qa_tf_sv_stale');
        $request = $this->request($world['unit'], 'Record text');
        $this->service(DataService::class)->saveData(
            $world['tableName'],
            [$world['columnKey'] => [['language_id' => self::SOURCE, 'value' => 'Anders']]],
            LookupService::TRANSACTION_BY_BY_USER,
            ['record_id' => $world['rowId']],
            false,
        );
        $other = $this->request($world['unit'], 'Record text');

        $stale = $this->save([$request]);
        self::assertSame(['status' => 'refused', 'reason' => 'source_changed'], $this->resultOf($stale, $world['unit']), 'The source text changed with the record: the hash tells first.');

        $withoutVersion = $this->save([['expected_version' => null] + $other]);
        self::assertSame(['status' => 'refused', 'reason' => 'stale_version'], $this->resultOf($withoutVersion, $world['unit']), 'A record is never saved without the version the person saw.');

        $outdated = $this->save([['expected_version' => 1] + $other]);
        self::assertSame(['status' => 'refused', 'reason' => 'stale_version'], $this->resultOf($outdated, $world['unit']));
        self::assertSame(2, self::coerceInt($this->db()->fetchOne('SELECT version FROM data_rows WHERE id = ?', [$world['rowId']])), 'The refused saves wrote nothing.');

        $current = $this->save([$other]);
        self::assertSame('saved', $this->resultOf($current, $world['unit'])['status']);
    }

    public function testAValueTheFieldCannotHoldIsRefusedAsInvalidAndAnIdTwiceIsOnlyOneClaim(): void
    {
        $world = $this->pageWorld('qa_tf_sv_invalid');
        $tooLong = str_repeat('x', 65536);
        $bad = $this->request($world['title'], $tooLong);
        $badUtf8 = $this->request($world['text'], "caf\xE9");

        $answer = $this->save([$bad, $badUtf8]);
        self::assertSame(['status' => 'refused', 'reason' => 'invalid_value'], $this->resultOf($answer, $world['title']));
        self::assertSame(['status' => 'refused', 'reason' => 'invalid_value'], $this->resultOf($answer, $world['text']));
        self::assertNull($this->pageField($world['pageId'], 'title'));

        $good = $this->request($world['title'], 'Title');
        $twice = $this->save([$good, ['value' => 'Other'] + $good]);
        self::assertSame(['saved', 'refused'], array_map(static fn (array $result): string => $result['status'], $twice['results']));
        self::assertSame('invalid_value', $twice['results'][1]['reason'] ?? null, 'The second claim on the same text is refused.');
        self::assertSame('Title', $this->pageField($world['pageId'], 'title'));
    }

    public function testAnActionWithQueuedJobsIsSavedOnlyWithTheAnswerOfThePerson(): void
    {
        $world = $this->actionWorld('qa_tf_sv_queued', 'qasvqblock000001', 'qasvqjob00000001', 'Betreff', 'Text');
        // The recipient reads English: the job is rendered in the German source text until English texts exist.
        $recipient = $this->participant('tf_sv_english');
        $this->db()->executeStatement('UPDATE users SET id_languages = ? WHERE id = ?', [self::TARGET, $recipient->getId()]);
        $this->saveRecord($recipient);
        self::assertCount(1, $this->jobRows($world['actionId'], 'queued'), 'The save queued the job.');
        $planned = $this->json($this->jobRows($world['actionId'], 'queued')[0]['config'])['email'] ?? null;
        self::assertIsArray($planned);
        self::assertSame('Text', $planned['body'] ?? null, 'The job was planned with the source text: there is no English one yet.');
        $version = $this->revisionVersion('action', $world['actionId']);

        $withoutAnswer = $this->save([$this->request($world['subject'], 'Subject')]);
        self::assertSame(['status' => 'refused', 'reason' => 'queued_jobs_choice_required'], $this->resultOf($withoutAnswer, $world['subject']));
        self::assertSame([['action_id' => $world['actionId'], 'name' => 'qa_tf_sv_queued', 'queued' => 1]], $withoutAnswer['actions_with_queued_jobs']);
        self::assertSame($version, $this->revisionVersion('action', $world['actionId']), 'Nothing was written without an answer.');

        $kept = $this->save([$this->request($world['subject'], 'Subject')], 'keep');
        self::assertSame('saved', $this->resultOf($kept, $world['subject'])['status']);
        self::assertSame($version + 1, $this->revisionVersion('action', $world['actionId']));
        self::assertCount(1, $this->jobRows($world['actionId'], 'queued'), '`keep` leaves the queued job as it was planned.');
        self::assertSame([], $kept['actions_with_queued_jobs']);

        $applied = $this->save([$this->request($world['body'], 'Body')], 'apply_text');
        self::assertSame('saved', $this->resultOf($applied, $world['body'])['status']);
        $jobs = $this->jobRows($world['actionId'], 'queued');
        self::assertCount(1, $jobs, '`apply_text` renders the new text into the queued job and keeps it queued.');
        $email = $this->json($jobs[0]['config'])['email'] ?? null;
        self::assertIsArray($email);
        self::assertSame('Body', $email['body'] ?? null, 'The job of an English reader now carries the English text.');
        self::assertSame('Subject', $email['subject'] ?? null, 'All the texts of the job are the new ones, not only the one that was just saved.');

        // The job stays on the version it was planned from, and its audit names that version and the one its texts come from.
        $plannedFrom = sprintf('action:%d@v%d', $world['actionId'], $version);
        $textsFrom = sprintf('action:%d@v%d', $world['actionId'], $version + 2);
        self::assertSame($version + 2, $this->revisionVersion('action', $world['actionId']), '`keep` and `apply_text` each made one version.');
        self::assertSame($plannedFrom, $jobs[0]['action_ref'], 'The old version is still the one the job was planned from.');
        self::assertSame($textsFrom, $this->json($jobs[0]['config'])['text_ref'] ?? null, 'The version of the texts is recorded on the job.');
        $audit = $this->db()->fetchFirstColumn(
            "SELECT t.transaction_log FROM transactions t WHERE t.table_name = 'scheduled_jobs' AND t.id_table_name = ? ORDER BY t.id",
            [$jobs[0]['id']],
        );
        $applied = array_values(array_filter($audit, static fn (mixed $line): bool => is_string($line) && str_contains($line, 'Texts applied')));
        self::assertCount(1, $applied, 'The audit of the job records that its texts were rendered again.');
        self::assertStringContainsString($textsFrom, self::coerceString($applied[0]), 'The audit names the version the texts come from.');
        self::assertStringContainsString($plannedFrom, self::coerceString($applied[0]), 'The audit names the version the job was planned from.');

        $cancelled = $this->save([$this->request($world['subject'], 'Subject 2')], 'cancel');
        self::assertSame('saved', $this->resultOf($cancelled, $world['subject'])['status']);
        self::assertSame([], $this->jobRows($world['actionId'], 'queued'), '`cancel` ends the queued job.');
    }

    public function testAnUnknownAnswerAboutQueuedJobsIsAnErrorOfTheRequest(): void
    {
        $world = $this->pageWorld('qa_tf_sv_choice');

        try {
            $this->save([$this->request($world['title'], 'Title')], 'delete_everything');
            self::fail('An answer outside apply_text, keep and cancel is refused.');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
        }
        self::assertNull($this->pageField($world['pageId'], 'title'));
    }

    public function testTheLanguageOfASaveMustBeARealLanguageAndAPageTextIsNoUnitInTheDefault(): void
    {
        $world = $this->pageWorld('qa_tf_sv_language');

        foreach ([0 => 'invalid_language', 99999 => 'invalid_language'] as $languageId => $code) {
            try {
                $this->save([$this->request($world['title'], 'Title')], null, $languageId);
                self::fail('Language ' . $languageId . ' must be refused.');
            } catch (ServiceException $e) {
                self::assertSame(400, $e->getCode());
                self::assertSame($code, $e->getData()['code'] ?? $e->getMessage(), 'Language ' . $languageId);
            }
        }
        // The default language is a target only for the global values: a page text in it is refused per text
        $default = $this->save([$this->request($world['title'], 'Title')], null, self::SOURCE);
        self::assertSame('not_found', $default['results'][0]['reason'] ?? null);
        self::assertNull($this->pageField($world['pageId'], 'title'));
        self::assertSame(0, self::coerceInt($this->db()->fetchOne(
            "SELECT COUNT(*) FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'page'") . " AND owner_id = ? AND content = ?",
            [$world['pageId'], 'Title'],
        )), 'Nothing was written under any language.');
    }

    public function testASaveNamesBetweenOneAndTwoHundredTexts(): void
    {
        foreach ([[], array_fill(0, 201, ['unit_id' => 'x', 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null])] as $entries) {
            try {
                $this->save($entries);
                self::fail('A save of ' . count($entries) . ' texts must be refused.');
            } catch (ServiceException $e) {
                self::assertSame(400, $e->getCode());
            }
        }
    }

    public function testAScreenSaveWithAMissingVariableIsStillSaved(): void
    {
        // P1-A6: K2 refusals apply only to import; the screen saves what the person wrote.
        $html = '<p>Hi <strong>{{user.name}}</strong></p>';
        $world = $this->pageWorld('qa_tf_sv_novar', 'Title', $html);
        $withoutVar = '<p>Hi <strong>there</strong></p>';
        $answer = $this->save([$this->request($world['text'], $withoutVar)]);
        self::assertSame('saved', $this->resultOf($answer, $world['text'])['status']);
        self::assertSame($withoutVar, $this->sectionField($world['sectionId'], 'text'));
    }

}

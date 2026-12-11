<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Repository\LookupCodeSql;
use App\Service\CMS\Admin\NavigationExportImportService;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\NavigationItemRevisionAdapter;
use App\Service\Revision\RevisionChangeRow;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Response;

/**
 * A menu item has a history (contract C7, journal kind `navigation_item`): creating it, changing its settings or its
 * texts in any language, and deleting it are each one revision, whoever writes: the menu builder or the Translations
 * screen. `GET /admin/navigation/items/{item_id}/history` lists them in the shape of the other history routes.
 */
#[PhpUnitGroup('integration')]
final class NavigationItemHistoryTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithCmsDefaultLanguage;
    use PermissionMatrixProvider;

    private const API = '/cms-api/v1';
    private const GERMAN = 1;
    private const ENGLISH = 2;

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testEveryWriteOfAMenuItemIsARevisionOfTheKindWhoeverWritesAndTheHistoryListsThemNewestFirst(): void
    {
        $this->writeCmsDefaultLanguage(self::GERMAN);
        $admin = $this->loginAsQaAdmin();
        $journal = $this->service(RevisionJournal::class);

        $itemId = $this->createItem($admin, 'QA History');
        self::assertSame(1, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $itemId), 'The creation is the first revision.');
        self::assertSame('QA History', $this->partAt($journal, $itemId, 1, 'label', self::GERMAN), 'The first revision holds the texts the item was created with.');

        // Moving the item in the builder is version 2; the same move again is no change.
        $this->moveItem($admin, $itemId, 77);
        self::assertSame(2, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $itemId));
        self::assertSame([['position', null]], $this->changedParts($journal, $itemId, 2));
        $this->moveItem($admin, $itemId, 77);
        self::assertSame(2, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $itemId), 'An unchanged save is not a change.');

        // The Translations screen writes one text: version 3, with the door `translation`, in the part of its language
        // and nothing else changes.
        $this->saveEnglishLabelFromTheScreen($admin, $itemId, 'QA History EN');
        self::assertSame(3, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $itemId));
        self::assertSame([['label', self::ENGLISH]], $this->changedParts($journal, $itemId, 3));
        self::assertSame('QA History EN', $this->partAt($journal, $itemId, 3, 'label', self::ENGLISH));
        self::assertSame('QA History', $this->partAt($journal, $itemId, 3, 'label', self::GERMAN), 'The other language is as it was.');
        self::assertNull($this->partAt($journal, $itemId, 2, 'label', self::ENGLISH), 'The journal answers what the item held at version 2: no English label yet.');

        // A label change through the builder route (`PUT /admin/navigation/items/{id}` sends the whole set of texts) is
        // version 4, written through the door `admin`; the English text it sends back unchanged is no change.
        $this->renameItemInTheBuilder($admin, $itemId, 'QA History 2', 'QA History EN');
        self::assertSame(4, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $itemId));
        self::assertContains(['label', self::GERMAN], $this->changedParts($journal, $itemId, 4), 'The German label is a changed part.');
        self::assertNotContains(['label', self::ENGLISH], $this->changedParts($journal, $itemId, 4), 'The English text was sent back as it was.');
        self::assertSame('QA History 2', $this->partAt($journal, $itemId, 4, 'label', self::GERMAN));
        self::assertSame('QA History', $this->partAt($journal, $itemId, 3, 'label', self::GERMAN), 'Version 3 still holds the old German label.');

        // Another move in the builder is version 5.
        $this->moveItem($admin, $itemId, 78);
        self::assertSame(5, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $itemId));
        self::assertSame([['position', null]], $this->changedParts($journal, $itemId, 5));

        // The history route lists the five revisions, newest first, in the shape of the other history routes.
        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/admin/navigation/items/{$itemId}/history", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        self::assertSame(5, $history['total']);
        self::assertSame(5, $history['current_version']);
        self::assertSame(1, $history['page']);
        $items = array_map(static fn (mixed $item): array => self::asArray($item), self::asList($history['items'] ?? null));
        self::assertSame([5, 4, 3, 2, 1], array_map(static fn (array $item): mixed => $item['version'] ?? null, $items));
        self::assertSame(['update', 'update', 'update', 'update', 'create'], array_map(static fn (array $item): mixed => $item['operation'] ?? null, $items));
        self::assertSame(
            ['admin', 'admin', LookupService::DATA_REVISION_SOURCES_TRANSLATION, 'admin', 'admin'],
            array_map(static fn (array $item): mixed => $item['source'] ?? null, $items),
            'The history says which door wrote each revision.',
        );
        self::assertSame('qa.admin@selfhelp.test', $this->actorEmail($items[0]), 'The person who wrote is named.');

        $paged = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/admin/navigation/items/{$itemId}/history?page=2&page_size=4", null, $admin));
        self::assertSame(5, $paged['total']);
        self::assertSame(2, $paged['page']);
        self::assertSame(4, $paged['page_size']);
        self::assertCount(1, self::asList($paged['items'] ?? null), 'Page 2 of size 4 holds the oldest revision.');

        // Deleting the item is a revision too; the history route answers for items that exist.
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/navigation/items/{$itemId}", null, $admin));
        self::assertSame(6, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $itemId));
        $last = $journal->history(NavigationItemRevisionAdapter::KIND, $itemId, 1, 1)['items'][0] ?? null;
        self::assertIsArray($last);
        self::assertSame('delete', $last['operation']);
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . "/admin/navigation/items/{$itemId}/history", null, $admin));
    }

    public function testAnItemMadeByAPageAssignmentStartsItsHistoryToo(): void
    {
        $this->writeCmsDefaultLanguage(self::GERMAN);
        $admin = $this->loginAsQaAdmin();
        $journal = $this->service(RevisionJournal::class);

        // A page that is put into a menu in the call that creates it: the menu item it gets has a first revision.
        $page = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/pages', [
            'keyword' => 'qa_nav_item_history_page',
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/qa_nav_item_history_page',
            'navigationAssignments' => [['menuKey' => LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER, 'position' => 91]],
        ], $admin), Response::HTTP_CREATED);
        $pageId = self::coerceInt($page['id'] ?? null);
        $itemId = self::coerceInt($this->service(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT id FROM navigation_menu_items WHERE id_pages = ?', [$pageId]));

        self::assertSame(1, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $itemId), 'The item that the assignment made has its first revision.');
        $first = $journal->history(NavigationItemRevisionAdapter::KIND, $itemId, 1, 1)['items'][0] ?? null;
        self::assertIsArray($first);
        self::assertSame('create', $first['operation']);
        self::assertSame('admin', $first['source']);
        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/admin/navigation/items/{$itemId}/history", null, $admin));
        self::assertSame(1, $history['total'], 'The history route lists it.');
    }

    public function testAnItemReplacedByABundleImportEndsAndTheOneItBringsStartsItsHistoryWithTheDoorImport(): void
    {
        $this->writeCmsDefaultLanguage(self::GERMAN);
        $admin = $this->loginAsQaAdmin();
        $oldId = $this->createItem($admin, 'QA History Import');

        $exportImport = $this->service(NavigationExportImportService::class);
        $bundle = $exportImport->exportBundle([
            'mode' => NavigationExportImportService::EXPORT_MODE_FULL_SNAPSHOT,
            'menu_keys' => [LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER],
        ]);
        $exportImport->importBundle($bundle, [
            'menu_policies' => [LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER => NavigationExportImportService::POLICY_REPLACE],
        ]);

        $journal = $this->service(RevisionJournal::class);
        $connection = $this->service(EntityManagerInterface::class)->getConnection();
        $newId = self::coerceInt($connection->fetchOne(
            "SELECT MAX(i.id) FROM navigation_menu_items i INNER JOIN texts t ON t.id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'navigation_item'") . " AND t.owner_id = i.id AND t.text_key = 'label' WHERE t.content = ?",
            ['QA History Import'],
        ));
        self::assertGreaterThan($oldId, $newId, 'The replace policy brought a new item with the same label.');

        // The item that was replaced ends with a `delete` revision of the door `import`.
        $ended = $journal->history(NavigationItemRevisionAdapter::KIND, $oldId, 1, 1)['items'][0] ?? null;
        self::assertIsArray($ended);
        self::assertSame('delete', $ended['operation']);
        self::assertSame(LookupService::DATA_REVISION_SOURCES_IMPORT, $ended['source']);

        // The item the import brought starts its history: version 1, the door `import`, and the texts it came with.
        self::assertSame(1, $journal->currentVersion(NavigationItemRevisionAdapter::KIND, $newId));
        $started = $journal->history(NavigationItemRevisionAdapter::KIND, $newId, 1, 1)['items'][0] ?? null;
        self::assertIsArray($started);
        self::assertSame('create', $started['operation']);
        self::assertSame(LookupService::DATA_REVISION_SOURCES_IMPORT, $started['source']);
        self::assertSame('QA History Import', $this->partAt($journal, $newId, 1, 'label', self::GERMAN));
    }

    public function testAnItemThatDoesNotExistHasNoHistoryRoute(): void
    {
        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/admin/navigation/items/99999999/history', null, $this->loginAsQaAdmin()));
    }

    #[PhpUnitGroup('security')]
    public function testTheHistoryRouteIsForThosewhoMayReadTheNavigation(): void
    {
        $admin = $this->loginAsQaAdmin();
        $itemId = $this->createItem($admin, 'QA History Matrix');

        $this->assertAdminOnlyMatrix('GET', self::API . "/admin/navigation/items/{$itemId}/history");
    }

    // -- helpers ----------------------------------------------------------------

    private function createItem(string $token, string $germanLabel): int
    {
        $created = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::API . '/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items',
            ['item_type' => 'group', 'translations' => [['language_id' => self::GERMAN, 'label' => $germanLabel]]],
            $token,
        ), Response::HTTP_CREATED);

        return self::coerceInt(self::asArray($created['item'] ?? null)['id'] ?? null);
    }

    private function moveItem(string $token, int $itemId, int $position): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . '/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/reorder',
            ['items' => [['item_id' => $itemId, 'position' => $position]]],
            $token,
        ));
    }

    /**
     * What the menu builder does when a label is edited: the whole set of texts of the item goes to the update route.
     */
    private function renameItemInTheBuilder(string $token, int $itemId, string $germanLabel, string $englishLabel): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest(
            'PUT',
            self::API . "/admin/navigation/items/{$itemId}",
            ['translations' => [
                ['language_id' => self::GERMAN, 'label' => $germanLabel],
                ['language_id' => self::ENGLISH, 'label' => $englishLabel],
            ]],
            $token,
        ));
    }

    /**
     * What the Translations screen does: read the entry, send its hashes back with the new text.
     */
    private function saveEnglishLabelFromTheScreen(string $token, int $itemId, string $value): void
    {
        $unit = 'text:navigation_item:' . $itemId . ':label';
        $read = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/translations/entries?' . http_build_query([
            'language_id' => self::ENGLISH,
            'status' => 'all',
            'kind' => 'navigation_item',
            'q' => 'QA History',
        ]), null, $token));
        $entry = null;
        foreach (self::asList($read['entries'] ?? null) as $candidate) {
            $candidate = self::asArray($candidate);
            if (($candidate['unit_id'] ?? null) === $unit) {
                $entry = $candidate;
            }
        }
        self::assertNotNull($entry, 'The label of the item is a text of the screen.');

        $saved = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/translations/entries', [
            'language_id' => self::ENGLISH,
            'entries' => [[
                'unit_id' => $unit,
                'value' => $value,
                'source_hash' => $entry['source_hash'],
                'seen_target_hash' => $entry['target_hash'],
                'expected_version' => null,
            ]],
        ], $token));
        self::assertSame(1, $saved['saved']);
    }

    /**
     * @return list<array{0: string, 1: int|null}> the parts a version changed, as path and language
     */
    private function changedParts(RevisionJournal $journal, int $itemId, int $version): array
    {
        return array_map(
            static fn (RevisionChangeRow $row): array => [$row->path, $row->languageId],
            $journal->changes(NavigationItemRevisionAdapter::KIND, $itemId, $version),
        );
    }

    /**
     * @return string|null the part as the version held it, or null when the version held none
     */
    private function partAt(RevisionJournal $journal, int $itemId, int $version, string $path, ?int $languageId): ?string
    {
        $part = $journal->stateAt(NavigationItemRevisionAdapter::KIND, $itemId, $version)[RevisionPart::identityOf($path, $languageId)] ?? null;

        return $part instanceof RevisionPart ? $part->value : null;
    }

    /**
     * @param array<string, mixed> $item a history item
     */
    private function actorEmail(array $item): string
    {
        $actor = self::asArray($item['actor'] ?? null);
        $id = self::coerceInt($actor['id'] ?? null);

        return self::coerceString($this->service(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT email FROM users WHERE id = ?', [$id]));
    }
}

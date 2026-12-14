<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Service\CMS\GlobalVariableService;
use App\Service\CMS\NavigationMenuService;
use App\Service\Core\LookupService;
use App\Service\Mercure\MercureTopicResolver;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\Kind\AssetRevisionAdapter;
use App\Service\Revision\Kind\GlobalValuesRevisionAdapter;
use App\Service\Revision\Kind\NavigationItemRevisionAdapter;
use App\Service\Revision\Kind\NavigationSettingsRevisionAdapter;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Service\Sync\ChangeNotifier;
use App\Service\Text\TextStore;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\AssetFixtures;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\MercureTestRecorder;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * P2-A2 of task `2026-12-04-text-store`: the texts of menu items, the logo alt, the asset alt, action texts and global
 * values are written to the text store through their domain services, with a revision of their journal kind, the
 * caches cleared (a read after the write shows the new text) and the change notice sent. The old tables and columns
 * are gone.
 */
#[Group('text-store')]
final class OwnerTextsTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithCmsDefaultLanguage;

    private const API = '/cms-api/v1';
    private const GERMAN = 1;
    private const ENGLISH = 2;

    protected function setUp(): void
    {
        parent::setUp();
        // One kernel, so the caches a write clears are the ones the next read uses
        $this->client->disableReboot();
        $this->writeCmsDefaultLanguage(self::GERMAN);
        $this->recorder()->reset();
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testMenuLabelDescriptionAndAriaLabelAreTextsOfTheItemWithHistoryCacheAndNotice(): void
    {
        $admin = $this->loginAsQaAdmin();
        $group = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items', [
            'item_type' => 'group',
            'translations' => [
                ['language_id' => self::GERMAN, 'label' => 'QA Gruppe', 'description' => 'QA Beschreibung', 'aria_label' => 'QA Gruppe lesen'],
                ['language_id' => self::ENGLISH, 'label' => 'QA Group'],
            ],
        ], $admin), Response::HTTP_CREATED);
        $itemId = self::coerceInt(self::asArray($group['item'] ?? null)['id'] ?? null);
        $page = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/pages', [
            'keyword' => 'qa_owner_texts_menu',
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/qa_owner_texts_menu',
        ], $admin), Response::HTTP_CREATED);
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items', [
            'item_type' => 'page', 'page_id' => self::coerceInt($page['id'] ?? null), 'parent_item_id' => $itemId,
        ], $admin), Response::HTTP_CREATED);

        // The store holds the three texts of the item; the visitor reads them in their language
        $texts = $this->texts()->all(TextStore::OWNER_NAVIGATION_ITEM, [$itemId])[$itemId] ?? [];
        self::assertSame([self::GERMAN => 'QA Gruppe', self::ENGLISH => 'QA Group'], $texts['label'] ?? null);
        self::assertSame([self::GERMAN => 'QA Beschreibung'], $texts['description'] ?? null);
        self::assertSame([self::GERMAN => 'QA Gruppe lesen'], $texts['aria_label'] ?? null);
        self::assertSame('QA Group', $this->footerItem($itemId, self::ENGLISH)['label'] ?? null);
        self::assertSame('QA Beschreibung', $this->footerItem($itemId, self::ENGLISH)['description'] ?? null, 'A missing English description falls back to German.');

        // A change through the builder: a revision of the item, the cache cleared, the notice sent
        $this->recorder()->reset();
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/navigation/items/' . $itemId, [
            'translations' => [
                ['language_id' => self::GERMAN, 'label' => 'QA Gruppe', 'description' => 'QA Beschreibung', 'aria_label' => 'QA Gruppe lesen'],
                ['language_id' => self::ENGLISH, 'label' => 'QA Group 2', 'aria_label' => 'Read QA group'],
            ],
        ], $admin));
        self::assertSame('QA Group 2', $this->footerItem($itemId, self::ENGLISH)['label'] ?? null, 'The cached menu was cleared.');
        self::assertSame('Read QA group', $this->footerItem($itemId, self::ENGLISH)['aria_label'] ?? null);
        self::assertSame('QA Group 2', $this->partAt(NavigationItemRevisionAdapter::KIND, $itemId, 'label', self::ENGLISH));
        self::assertSame('Read QA group', $this->partAt(NavigationItemRevisionAdapter::KIND, $itemId, 'aria_label', self::ENGLISH));
        self::assertContains('navigation', $this->publicTags(), 'The menu change is announced to everybody.');

        // The table and the stored label column are gone
        self::assertFalse($this->tableExists('navigation_menu_item_translations'));
        self::assertFalse($this->columnExists('navigation_menu_items', 'label'));

        // Deleting the item removes its texts
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/navigation/items/' . $itemId, null, $admin));
        self::assertSame([], $this->texts()->all(TextStore::OWNER_NAVIGATION_ITEM, [$itemId]));
        $this->jsonRequest('DELETE', self::API . '/admin/pages/' . self::coerceInt($page['id'] ?? null), null, $admin);
    }

    public function testTheLogoAltIsATextPerLanguageWithHistoryCacheAndNotice(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->navigation()->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, self::ENGLISH);

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/navigation/settings', [
            'translations' => [
                ['language_id' => self::GERMAN, 'logo_alt' => 'QA Logo DE'],
                ['language_id' => self::ENGLISH, 'logo_alt' => 'QA Logo EN'],
            ],
        ], $admin));

        self::assertSame([self::GERMAN => 'QA Logo DE', self::ENGLISH => 'QA Logo EN'], $this->texts()->all(TextStore::OWNER_NAVIGATION_SETTINGS, [0])[0]['logo_alt'] ?? null);
        self::assertSame('QA Logo EN', $this->branding(self::ENGLISH)['logo_alt'] ?? null, 'The cached menu was cleared.');
        self::assertSame('QA Logo DE', $this->branding(self::GERMAN)['logo_alt'] ?? null);
        self::assertContains('navigation', $this->publicTags());
        $settingsId = self::coerceInt($this->connection()->fetchOne('SELECT id FROM navigation_settings LIMIT 1'));
        self::assertSame('QA Logo EN', $this->partAt(NavigationSettingsRevisionAdapter::KIND, $settingsId, 'logo_alt', self::ENGLISH));
        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/navigation/settings/history', null, $admin));
        self::assertGreaterThanOrEqual(1, self::coerceInt($history['total'] ?? null), 'The settings change is in the history.');

        // An English alt that is not sent again is removed; the visitor falls back to German
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/navigation/settings', [
            'translations' => [['language_id' => self::GERMAN, 'logo_alt' => 'QA Logo DE']],
        ], $admin));
        self::assertSame('QA Logo DE', $this->branding(self::ENGLISH)['logo_alt'] ?? null);
        self::assertFalse($this->columnExists('navigation_settings', 'logo_alt'));

        $this->jsonRequest('PUT', self::API . '/admin/navigation/settings', ['translations' => []], $admin);
    }

    public function testTheAssetAltIsATextPerLanguageWithHistoryCacheAndNotice(): void
    {
        $admin = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->loginAsQaAdmin()];
        $this->client->request('POST', self::API . '/admin/assets', [
            'name' => 'qa-owner-texts-alt',
            'translations' => json_encode([['language_id' => self::GERMAN, 'alt' => 'QA Bild']], JSON_THROW_ON_ERROR),
        ], ['file' => AssetFixtures::upload('qa-owner-texts-alt.png', AssetFixtures::png('qa-owner-texts-alt'))], $admin);
        $asset = $this->assertEnvelopeSuccess($this->lastAnswer(), Response::HTTP_CREATED);
        $assetId = self::coerceInt($asset['id'] ?? null);
        self::assertSame([['language_id' => self::GERMAN, 'locale' => 'de-CH', 'alt' => 'QA Bild']], $asset['translations'] ?? null);

        // A search by the alt finds the asset (the list is cached), then an English alt is added
        $this->client->request('GET', self::API . '/admin/assets?search=' . rawurlencode('QA Bild'), [], [], $admin);
        self::assertContains($assetId, $this->listedAssetIds());
        $this->recorder()->reset();
        $this->client->request('POST', self::API . '/admin/assets/' . $assetId, [
            'translations' => json_encode([
                ['language_id' => self::GERMAN, 'alt' => 'QA Bild'],
                ['language_id' => self::ENGLISH, 'alt' => 'QA Picture'],
            ], JSON_THROW_ON_ERROR),
        ], [], $admin);
        $this->assertEnvelopeSuccess($this->lastAnswer());

        self::assertSame([self::GERMAN => 'QA Bild', self::ENGLISH => 'QA Picture'], $this->texts()->all(TextStore::OWNER_ASSET, [$assetId])[$assetId]['alt'] ?? null);
        $this->client->request('GET', self::API . '/admin/assets?search=' . rawurlencode('QA Picture'), [], [], $admin);
        self::assertContains($assetId, $this->listedAssetIds(), 'The cached list was cleared.');
        self::assertSame('QA Picture', $this->partAt(AssetRevisionAdapter::KIND, $assetId, 'alt', self::ENGLISH));
        self::assertContains('asset:' . $assetId, $this->allTags(), 'The asset change is announced to its editors.');
        self::assertFalse($this->columnExists('assets', 'alt'));

        $this->client->request('DELETE', self::API . '/admin/assets/' . $assetId, [], [], $admin);
    }

    public function testActionTextsAreTextsOfTheActionWithHistoryAndCache(): void
    {
        $admin = $this->loginAsQaAdmin();
        $subjectKey = 'block_qaownerblock0001.job_qaownerjob00001.notification.subject';
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/actions', [
            'name' => 'qa_owner_texts_action',
            'id_action_trigger_types' => $this->triggerTypeId(),
            'id_data_tables' => self::coerceInt($this->connection()->fetchOne("SELECT id FROM data_tables WHERE name LIKE 'qa%' ORDER BY id LIMIT 1")),
            'config' => ['blocks' => [[
                'key' => 'qaownerblock0001',
                'jobs' => [[
                    'key' => 'qaownerjob00001',
                    'job_name' => 'qa_owner_job',
                    'notification' => ['notification_types' => LookupService::NOTIFICATION_TYPES_EMAIL, 'recipient' => '{{recipient.email}}', 'subject' => $subjectKey],
                ]],
            ]]],
            'translations' => [['translation_key' => $subjectKey, 'id_languages' => self::GERMAN, 'content' => 'QA Betreff']],
        ], $admin), Response::HTTP_CREATED);
        $actionId = self::coerceInt($created['id'] ?? null);

        $listed = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/actions/' . $actionId . '/translations', null, $admin));
        self::assertSame('QA Betreff', self::asArray(self::asList($listed)[0] ?? null)['content'] ?? null);

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/actions/' . $actionId, [
            'translations' => [['translation_key' => $subjectKey, 'id_languages' => self::ENGLISH, 'content' => 'QA Subject']],
        ], $admin));
        self::assertSame([self::GERMAN => 'QA Betreff', self::ENGLISH => 'QA Subject'], $this->texts()->all(TextStore::OWNER_ACTION, [$actionId])[$actionId][$subjectKey] ?? null);
        self::assertSame('QA Subject', $this->partAt(ActionRevisionAdapter::KIND, $actionId, ActionRevisionAdapter::PART_TRANSLATION_PREFIX . $subjectKey, self::ENGLISH));
        $listed = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/actions/' . $actionId . '/translations', null, $admin));
        self::assertCount(2, self::asList($listed), 'The cached text list was cleared.');
        self::assertFalse($this->tableExists('action_translations'));

        $this->jsonRequest('DELETE', self::API . '/admin/actions/' . $actionId, null, $admin);
    }

    public function testGlobalValuesAreTextsOfTheOwnerGlobalWithHistoryCacheAndNotice(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->globals()->getGlobalVariableValues(self::ENGLISH);

        $saved = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/texts/global', ['entries' => [
            ['key' => 'qa_owner_site', 'language_id' => self::GERMAN, 'content' => 'QA Seite', 'seen_hash' => ''],
            ['key' => 'qa_owner_site', 'language_id' => self::ENGLISH, 'content' => 'QA Site', 'seen_hash' => ''],
        ]], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/texts/global_texts');
        self::assertContains(['key' => 'qa_owner_site', 'texts' => [
            ['language_id' => self::GERMAN, 'locale' => 'de-CH', 'content' => 'QA Seite', 'content_hash' => hash('sha256', 'QA Seite')],
            ['language_id' => self::ENGLISH, 'locale' => 'en-GB', 'content' => 'QA Site', 'content_hash' => hash('sha256', 'QA Site')],
        ]], self::asList($saved['entries'] ?? null));
        self::assertSame('QA Site', $this->globals()->getGlobalVariableValues(self::ENGLISH)['qa_owner_site'] ?? null, 'The cached values were cleared.');
        self::assertContains('global_values', $this->publicTags());
        self::assertSame('QA Site', $this->partAt(GlobalValuesRevisionAdapter::KIND, 0, 'globals.qa_owner_site', self::ENGLISH));
        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/texts/global/history', null, $admin));
        self::assertGreaterThanOrEqual(1, self::coerceInt($history['total'] ?? null));

        // Deleting the English text: the visitor falls back to German; a name that is no variable name is refused
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/texts/global', ['entries' => [
            ['key' => 'qa_owner_site', 'language_id' => self::ENGLISH, 'content' => null, 'seen_hash' => hash('sha256', 'QA Site')],
        ]], $admin));
        self::assertSame('QA Seite', $this->globals()->getGlobalVariableValues(self::ENGLISH)['qa_owner_site'] ?? null);
        $refused = $this->jsonRequest('PUT', self::API . '/admin/texts/global', ['entries' => [
            ['key' => 'qa-owner', 'language_id' => self::GERMAN, 'content' => 'x', 'seen_hash' => ''],
        ]], $admin);
        self::assertSame(Response::HTTP_BAD_REQUEST, $refused['status'] ?? null);
        self::assertSame(0, self::coerceInt($this->connection()->fetchOne("SELECT COUNT(*) FROM fields WHERE name = 'global_values'")), 'The field is gone.');

        $this->jsonRequest('PUT', self::API . '/admin/texts/global', ['entries' => [['key' => 'qa_owner_site', 'language_id' => self::GERMAN, 'content' => null, 'seen_hash' => hash('sha256', 'QA Seite')]]], $admin);
    }

    /** @return array<string, mixed> */
    private function footerItem(int $itemId, int $languageId): array
    {
        $payload = $this->navigation()->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, $languageId);
        $menus = self::asArray($payload['menus'] ?? null);

        return $this->find(self::asList(self::asArray($menus['web_footer'] ?? null)['items'] ?? null), $itemId) ?? [];
    }

    /**
     * @param list<mixed> $items
     * @return array<string, mixed>|null
     */
    private function find(array $items, int $itemId): ?array
    {
        foreach ($items as $item) {
            $item = self::asArray($item);
            if (self::coerceInt($item['id'] ?? 0) === $itemId) {
                return $item;
            }
            $found = $this->find(self::asList($item['children'] ?? []), $itemId);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function branding(int $languageId): array
    {
        return self::asArray($this->navigation()->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, $languageId)['branding'] ?? null);
    }

    private function partAt(string $kind, int $itemId, string $path, ?int $languageId): ?string
    {
        $journal = $this->service(RevisionJournal::class);
        $part = $journal->stateAt($kind, $itemId, $journal->currentVersion($kind, $itemId))[RevisionPart::identityOf($path, $languageId)] ?? null;

        return $part instanceof RevisionPart ? $part->value : null;
    }

    /** @return list<int> */
    private function listedAssetIds(): array
    {
        $data = $this->assertEnvelopeSuccess($this->lastAnswer());

        return array_map(static fn (mixed $asset): int => self::coerceInt(self::asArray($asset)['id'] ?? 0), self::asList($data['assets'] ?? null));
    }

    /** @return array<string, mixed> */
    private function lastAnswer(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, (string) $this->client->getResponse()->getContent());

        return self::asArray($decoded);
    }

    private function triggerTypeId(): int
    {
        return self::coerceInt($this->connection()->fetchOne(
            "SELECT id FROM lookups WHERE type_code = 'actionTriggerTypes' AND lookup_code = ?",
            [LookupService::ACTION_TRIGGER_TYPES_FINISHED],
        ));
    }

    /** @return list<string> the tags sent to everybody (`sync/public`) */
    private function publicTags(): array
    {
        $public = $this->service(MercureTopicResolver::class)->syncPublicTopic();

        return $this->sent()[$public] ?? [];
    }

    /** @return list<string> every tag sent, whatever the topic */
    private function allTags(): array
    {
        return array_values(array_unique(array_merge([], ...array_values($this->sent()))));
    }

    /** @return array<string, list<string>> topic => tags */
    private function sent(): array
    {
        $out = [];
        foreach ($this->recorder()->getUpdates() as $update) {
            if ($update->getType() !== ChangeNotifier::EVENT_NAME) {
                continue;
            }
            $tags = self::asList(self::asArray(json_decode($update->getData(), true))['tags'] ?? null);
            foreach ($update->getTopics() as $topic) {
                $name = self::asString($topic);
                $out[$name] = array_values(array_unique(array_merge($out[$name] ?? [], array_map(static fn (mixed $tag): string => is_string($tag) ? $tag : '', $tags))));
            }
        }

        return $out;
    }

    private function tableExists(string $table): bool
    {
        return $this->connection()->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]) > 0;
    }

    private function columnExists(string $table, string $column): bool
    {
        return $this->connection()->fetchOne('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$table, $column]) > 0;
    }

    private function recorder(): MercureTestRecorder
    {
        return $this->service(MercureTestRecorder::class);
    }

    private function texts(): TextStore
    {
        return $this->service(TextStore::class);
    }

    private function navigation(): NavigationMenuService
    {
        return $this->service(NavigationMenuService::class);
    }

    private function globals(): GlobalVariableService
    {
        return $this->service(GlobalVariableService::class);
    }

    private function connection(): Connection
    {
        return $this->service(Connection::class);
    }
}

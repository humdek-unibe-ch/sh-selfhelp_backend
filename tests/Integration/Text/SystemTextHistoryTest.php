<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Lifecycle\PluginPurger;
use App\Repository\LookupCodeSql;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\SystemTextsRevisionAdapter;
use App\Service\Text\SystemTextResolver;
use App\Service\Text\TextStore;
use App\Tests\Support\Plugin\QaPlatformPluginFixture;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * The overrides of the system texts have a history (D264, F643): every write of the owner `system` is a version of
 * the journal kind `system_texts` (one item, id 0; a part per key and language, path `system.<key>`, the language in
 * `revision_changes.id_languages`), from the System texts screen (door `admin`), the Translations screen (door
 * `translation`) and a plugin purge (door `system`).
 */
#[Group('text-store')]
final class SystemTextHistoryTest extends QaWebTestCase
{
    private const API = '/cms-api/v1';
    private const KEY = 'mail.confirm.subject';
    private const L1 = 1;
    private const L2 = 2;

    private bool $platformPluginInstalled = false;

    protected function tearDown(): void
    {
        if ($this->platformPluginInstalled) {
            QaPlatformPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        }
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
        parent::tearDown();
    }

    public function testOneSaveInTwoLanguagesIsOneVersionWithTwoChangeRows(): void
    {
        $admin = $this->loginAsQaAdmin();

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/texts/system', ['entries' => [
            ['key' => self::KEY, 'language_id' => self::L1, 'content' => 'Please confirm', 'seen_hash' => ''],
            ['key' => self::KEY, 'language_id' => self::L2, 'content' => 'Bitte bestätigen', 'seen_hash' => ''],
        ]], $admin));

        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/texts/system/history', null, $admin));
        self::assertSame(1, $history['total'] ?? null, 'One save is one version.');

        $revision = $this->newestRevision();
        $changes = $this->db()->fetchAllAssociative(
            'SELECT path, id_languages FROM revision_changes WHERE id_revisions = :id ORDER BY id_languages',
            ['id' => $revision['id']],
        );
        self::assertSame([
            ['path' => 'system.' . self::KEY, 'id_languages' => self::L1],
            ['path' => 'system.' . self::KEY, 'id_languages' => self::L2],
        ], array_map(static fn (array $row): array => ['path' => $row['path'], 'id_languages' => self::coerceInt($row['id_languages'])], $changes));
        self::assertSame($this->adminId(), self::coerceInt($revision['id_users']), 'The admin is the actor.');
        self::assertSame(LookupService::DATA_REVISION_SOURCES_ADMIN, $this->sourceOf($revision));
    }

    public function testATranslationsSaveIsAVersionWithSourceTranslation(): void
    {
        $admin = $this->loginAsQaAdmin();
        $unitId = TranslationUnitId::text(TranslationKind::SYSTEM, SystemTextResolver::OWNER_ID, self::KEY);
        $listed = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/translations/entries?' . http_build_query([
            'language_id' => self::L2,
            'kind' => TranslationKind::SYSTEM,
            'status' => 'all',
            // The search reads the source (German), the target and the item label, not the key
            'q' => 'Bitte bestätigen Sie Ihr Konto',
        ]), null, $admin));
        $entry = null;
        foreach (self::asList($listed['entries'] ?? null) as $candidate) {
            $candidate = self::asArray($candidate);
            if (($candidate['unit_id'] ?? null) === $unitId) {
                $entry = $candidate;
            }
        }
        self::assertNotNull($entry, 'The Translations screen lists the system text.');

        $saved = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . '/admin/translations/entries', ['language_id' => self::L2, 'entries' => [[
            'unit_id' => $unitId,
            'value' => 'Bitte bestätigen (QA)',
            'source_hash' => $entry['source_hash'],
            'seen_target_hash' => $entry['target_hash'],
            'expected_version' => $entry['expected_version'],
        ]]], $admin));
        self::assertSame(1, $saved['saved'] ?? null);

        self::assertSame(LookupService::DATA_REVISION_SOURCES_TRANSLATION, $this->sourceOf($this->newestRevision()));
        self::assertSame(
            [0 => [self::KEY => [self::L2 => 'Bitte bestätigen (QA)']]],
            $this->service(TextStore::class)->all(TextStore::OWNER_SYSTEM, [0], [self::L2], [self::KEY]),
        );
    }

    public function testAPurgeRecordsTheRemovalOfThePluginOverrides(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $plugin = QaPlatformPluginFixture::install($em, $this->service(PluginCatalogueSynchronizer::class), $this->service(PluginCacheInvalidator::class));
        $this->platformPluginInstalled = true;
        $key = QaPlatformPluginFixture::PLUGIN_ID . '.qa_label';
        // The fixture declares no system text of its own, so the override is written straight to the store (no version).
        // The first recorded change of the item then writes a `baseline` version of what was there before it.
        $this->service(TextStore::class)->write(TextStore::OWNER_SYSTEM, SystemTextResolver::OWNER_ID, $key, self::L1, 'Mine');
        $versions = $this->versionCount();

        $purger = $this->service(PluginPurger::class);
        (new \ReflectionMethod($purger, 'deletePluginTaggedRows'))->invoke($purger, $plugin->getId());
        $em->clear();

        self::assertSame($versions + 2, $this->versionCount(), 'The baseline of the unrecorded override, then the removal.');
        self::assertSame('baseline', $this->db()->fetchOne(
            'SELECT l.lookup_code FROM revisions r JOIN lookups l ON l.id = r.id_operations WHERE r.id_revision_kinds = '
            . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item ORDER BY r.version DESC LIMIT 1 OFFSET 1',
            ['kind' => SystemTextsRevisionAdapter::KIND, 'item' => SystemTextsRevisionAdapter::ITEM_ID],
        ));
        $revision = $this->newestRevision();
        self::assertSame(LookupService::DATA_REVISION_SOURCES_SYSTEM, $this->sourceOf($revision));
        $change = $this->db()->fetchAssociative(
            'SELECT path, id_languages, id_before_values, id_after_values FROM revision_changes WHERE id_revisions = :id',
            ['id' => $revision['id']],
        );
        self::assertIsArray($change);
        self::assertSame('system.' . $key, $change['path']);
        self::assertSame(self::L1, self::coerceInt($change['id_languages']));
        self::assertNotNull($change['id_before_values'], 'The old words are kept in the version.');
        self::assertNull($change['id_after_values'], 'After the removal there is no value.');
        self::assertSame([], $this->service(TextStore::class)->all(TextStore::OWNER_SYSTEM, [0], null, [$key]), 'The override is gone.');
    }

    private function db(): Connection
    {
        return $this->service(Connection::class);
    }

    /** @return array<string, mixed> */
    private function newestRevision(): array
    {
        $revision = $this->db()->fetchAssociative(
            'SELECT id, id_users, id_sources FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind')
            . ' AND item_id = :item ORDER BY version DESC LIMIT 1',
            ['kind' => SystemTextsRevisionAdapter::KIND, 'item' => SystemTextsRevisionAdapter::ITEM_ID],
        );
        self::assertIsArray($revision, 'A system_texts version exists.');

        return $revision;
    }

    private function versionCount(): int
    {
        return self::coerceInt($this->db()->fetchOne(
            'SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item',
            ['kind' => SystemTextsRevisionAdapter::KIND, 'item' => SystemTextsRevisionAdapter::ITEM_ID],
        ));
    }

    /** @param array<string, mixed> $revision */
    private function sourceOf(array $revision): mixed
    {
        return $this->db()->fetchOne('SELECT lookup_code FROM lookups WHERE id = :id', ['id' => $revision['id_sources']]);
    }

    private function adminId(): int
    {
        $admin = $this->service(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);

        return (int) $admin->getId();
    }
}

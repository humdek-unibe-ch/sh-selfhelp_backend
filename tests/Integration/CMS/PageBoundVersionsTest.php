<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Page;
use App\Entity\User;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Revision\PluginRevisionJournalInterface;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AssetVersionService;
use App\Service\CMS\Admin\PageVersionInfo;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Service\Sync\ResourceReadIndex;
use App\Tests\Support\AssetFixtures;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\InteractsWithAssetApi;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What a published page version says it was bound to (contract C15, F285).
 *
 * A publish stores, beside the page, `bound_items` (for every section field a plugin lists in `resourceFields`: the
 * item and the version it had in the journal, `res:<type>:<id>@v<n>`, or null while it has none) and `bound_assets`
 * (for every asset the content points at: `asset:<id>@v<n>`). A version keeps what it was published with, whatever
 * happens to the item or the asset afterwards, and an old asset version can still be read.
 */
#[PhpUnitGroup('integration')]
#[PhpUnitGroup('versioning')]
final class PageBoundVersionsTest extends QaWebTestCase
{
    use InteractsWithAssetApi;

    private const ITEM = 77;
    private const API = '/cms-api/v1';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        QaItemPluginFixture::install(
            $this->em,
            $this->service(PluginCatalogueSynchronizer::class),
            $this->service(PluginCacheInvalidator::class),
        );
        $this->service(ResourceReadIndex::class)->invalidate();
    }

    protected function tearDown(): void
    {
        $this->removeUploadedAssetFiles();
        $this->service(ResourceReadIndex::class)->invalidate();
        QaItemPluginFixture::forgetCaches(
            $this->service(CacheService::class),
            $this->service(PluginCacheInvalidator::class),
        );
        parent::tearDown();
    }

    public function testAVersionNamesTheVersionOfThePluginItemItWasPublishedWith(): void
    {
        $page = $this->pages->createPage('qa_bound_items', true);
        $section = $this->pages->createSection('qa_bound_items_section', QaItemPluginFixture::STYLE);
        $this->pages->linkSectionToPage($page, $section, 10);
        $this->pages->setSectionField($section, QaItemPluginFixture::FIELD, (string) self::ITEM);
        $sectionId = (int) $section->getId();

        // The item has no version in the journal yet: the page says so.
        $v1 = $this->publish($page, 'item without a version');
        self::assertSame(
            [['section_id' => $sectionId, 'field' => QaItemPluginFixture::FIELD, 'ref' => null]],
            $this->boundOf($page, $v1, 'bound_items'),
        );

        // The item gets two versions; the next publish names the newest.
        $this->recordItemVersions(1, 2);
        $v2 = $this->publish($page, 'item at v2');
        self::assertSame(
            [['section_id' => $sectionId, 'field' => QaItemPluginFixture::FIELD, 'ref' => 'res:' . QaItemPluginFixture::TYPE_CODE . ':' . self::ITEM . '@v2']],
            $this->boundOf($page, $v2, 'bound_items'),
        );

        // The item moves on; what a version was published with does not.
        $this->recordItemVersions(3, 3);
        $v3 = $this->publish($page, 'item at v3');
        self::assertSame('res:' . QaItemPluginFixture::TYPE_CODE . ':' . self::ITEM . '@v3', $this->boundOf($page, $v3, 'bound_items')[0]['ref'] ?? null);
        $first = $this->boundOf($page, $v1, 'bound_items')[0] ?? [];
        self::assertArrayHasKey('ref', $first);
        self::assertNull($first['ref'], 'Version 1 still says the item had no version.');
        self::assertSame('res:' . QaItemPluginFixture::TYPE_CODE . ':' . self::ITEM . '@v2', $this->boundOf($page, $v2, 'bound_items')[0]['ref'] ?? null);
    }

    public function testAVersionKeepsTheVersionOfTheAssetsItShowed(): void
    {
        $token = $this->loginAsQaAdmin();
        $asset = $this->uploadAsset($token, AssetFixtures::upload('qa-bound-asset.png', null, 'first'));
        $assetId = self::coerceInt($asset['id'] ?? null);
        $uuid = self::coerceString($asset['uuid'] ?? '');
        $url = self::coerceString($asset['url'] ?? '');
        self::assertStringContainsString($uuid, $url, 'The address of an asset carries its uuid.');

        $page = $this->pages->createPage('qa_bound_assets', true);
        $image = $this->pages->createSection('qa_bound_assets_img', 'image');
        $this->pages->linkSectionToPage($page, $image, 10);
        foreach ([1, 2] as $languageId) {
            $this->pages->setSectionField($image, 'img_src', $url, $languageId);
        }

        // The asset had no version of its own yet: publishing gives it its first one and names it.
        $v1 = $this->publish($page, 'first bytes');
        self::assertSame([['uuid' => $uuid, 'ref' => 'asset:' . $assetId . '@v1']], $this->boundOf($page, $v1, 'bound_assets'));

        // The bytes are replaced (version 2 of the asset); the next publish names version 2.
        $this->replaceBytes($token, $assetId, 'second');
        $v2 = $this->publish($page, 'second bytes');
        self::assertSame([['uuid' => $uuid, 'ref' => 'asset:' . $assetId . '@v2']], $this->boundOf($page, $v2, 'bound_assets'));

        // The first version still names the first bytes, and they are still on disk.
        self::assertSame([['uuid' => $uuid, 'ref' => 'asset:' . $assetId . '@v1']], $this->boundOf($page, $v1, 'bound_assets'));
        $file = $this->service(AssetVersionService::class)->fileOf('asset:' . $assetId . '@v1');
        self::assertNotNull($file, 'The bytes of the version a page was published with are kept.');
        self::assertSame(AssetFixtures::png('first'), file_get_contents($file));
    }

    public function testAMarkedAssetIsStillDeliveredWhileAPublishedPageShowsIt(): void
    {
        $token = $this->loginAsQaAdmin();
        $asset = $this->uploadAsset($token, AssetFixtures::upload('qa-shown-asset.png', null, 'shown'));
        $assetId = self::coerceInt($asset['id'] ?? null);
        $url = self::coerceString($asset['url'] ?? '');

        $page = $this->pages->createPage('qa_shown_asset', true);
        $image = $this->pages->createSection('qa_shown_asset_img', 'image');
        $this->pages->linkSectionToPage($page, $image, 10);
        foreach ([1, 2] as $languageId) {
            $this->pages->setSectionField($image, 'img_src', $url, $languageId);
        }
        $this->publish($page, 'shows the asset');

        // Deleting only marks the asset. The live copy of the page still shows it, so visitors still get it.
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . '/admin/assets/' . $assetId, null, $token));
        self::assertSame(200, $this->deliveryStatus($url, null), 'A published page still shows the marked asset: visitors get it.');
        self::assertSame(200, $this->deliveryStatus($url, $token), 'The people who manage it read it too.');

        // Once no published page shows it, a visitor gets nothing; the admin still reads it.
        $this->asAdmin(fn () => $this->service(PageVersionService::class)->unpublishPage((int) $page->getId()));
        $this->pages->invalidatePageScopedCaches();
        self::assertSame(404, $this->deliveryStatus($url, null), 'Nothing shows the marked asset any more: visitors get a 404.');
        self::assertSame(200, $this->deliveryStatus($url, $token), 'The admin still reads a marked asset.');
    }

    // -- helpers ----------------------------------------------------------------

    /** The status of `GET <asset address>` as a visitor (no token) or as the holder of the token. */
    private function deliveryStatus(string $url, ?string $token): int
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->client->request('GET', $path, [], [], $token !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : []);

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * Give the plugin item versions `$from` to `$to` in the journal (kind `res:<type>`) through the plugin API, as its
     * plugin does when it saves the item.
     */
    private function recordItemVersions(int $from, int $to): void
    {
        $journal = self::getContainer()->get('test.plugin_revision_journal');
        self::assertInstanceOf(PluginRevisionJournalInterface::class, $journal);

        for ($version = $from; $version <= $to; ++$version) {
            self::assertSame($version, $journal->recordVersion(QaItemPluginFixture::TYPE_CODE, self::ITEM, ['title' => 'Version ' . $version]));
        }
    }

    private function replaceBytes(string $token, int $assetId, string $salt): void
    {
        $this->client->request(
            'POST',
            self::API . '/admin/assets/' . $assetId,
            [],
            ['file' => AssetFixtures::upload('qa-bound-asset.png', null, $salt)],
            $this->assetBearer($token),
        );
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    /**
     * One list of the snapshot a version holds (`bound_items` or `bound_assets`).
     *
     * @return list<array<string, mixed>>
     */
    private function boundOf(Page $page, PageVersionInfo $version, string $key): array
    {
        $snapshot = $this->service(PageVersionService::class)->getVersionSnapshot((int) $page->getId(), $version->version);

        $rows = [];
        foreach (self::asList($snapshot[$key] ?? null) as $row) {
            $rows[] = self::asArray($row);
        }

        return $rows;
    }

    private function publish(Page $page, string $name): PageVersionInfo
    {
        $version = $this->asAdmin(fn (): PageVersionInfo => $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId(), $name));
        $this->pages->invalidatePageScopedCaches();

        return $version;
    }

    /**
     * Run a page write as the signed-in QA admin (the grant checks need a person); the token is dropped again so the
     * requests that follow carry only their own bearer token.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private function asAdmin(callable $write): mixed
    {
        $this->pages->invalidatePageScopedCaches();
        // What the last request memoised (its signed-in user, its page access) is request state: drop it, as the next request would.
        $resetter = self::getContainer()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        $tokens = $this->service(TokenStorageInterface::class);
        $admin = $this->service(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $tokens->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        try {
            return $write();
        } finally {
            $tokens->setToken(null);
        }
    }
}

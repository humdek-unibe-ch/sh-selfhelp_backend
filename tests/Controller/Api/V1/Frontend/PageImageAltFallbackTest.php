<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Repository\LookupCodeSql;
use App\Service\CMS\AssetTexts;
use App\Entity\Asset;
use App\Entity\Field;
use App\Entity\Language;
use App\Entity\Lookup;
use App\Entity\Section;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * An image's default alt is set once on the asset and fills every image
 * section that leaves its own `alt` empty; a section's own alt always wins.
 */
final class PageImageAltFallbackTest extends QaWebTestCase
{
    private const KEYWORD = 'qa_image_alt_fallback';
    private const LANGUAGE_ID = 1;
    private const ASSET_ALT = 'qa default alt from the asset';

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    public function testEmptySectionAltFallsBackToTheAssetAltAndOwnAltWins(): void
    {
        $url = $this->createAssetWithAlt();

        $page = $this->pages->createPage(self::KEYWORD, true);
        $fallback = $this->pages->createSection(self::KEYWORD . '_fallback', 'image');
        $own = $this->pages->createSection(self::KEYWORD . '_own', 'image');
        $this->pages->linkSectionToPage($page, $fallback, 10);
        $this->pages->linkSectionToPage($page, $own, 20);
        $this->setField($fallback, 'img_src', $url);
        $this->setField($own, 'img_src', $url);
        $this->setField($own, 'alt', 'qa section alt');
        $this->pages->invalidatePageScopedCaches();

        $this->client->request('GET', '/cms-api/v1/pages/by-keyword/' . self::KEYWORD . '?language_id=' . self::LANGUAGE_ID);

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $alts = $this->altsBySectionName();
        self::assertSame(self::ASSET_ALT, $alts[self::KEYWORD . '_fallback'] ?? null, 'An empty alt must take the asset default');
        self::assertSame('qa section alt', $alts[self::KEYWORD . '_own'] ?? null, "A section's own alt must win");
    }

    /**
     * The default alt belongs to the asset, so it is read when the page is
     * served and is not part of the cached page. Proof: the alt is changed
     * straight in the database, behind the cache's back (no service, nothing
     * invalidated), and the very next request of an already cached page shows
     * the new alt. An edit through the admin API therefore needs no flush of
     * the cached pages either.
     */
    public function testAnAssetAltChangeShowsOnAnAlreadyCachedPageWithoutAnyInvalidation(): void
    {
        $url = $this->createAssetWithAlt();
        $uuid = $this->service(AssetStorageService::class)->uuidFromReference($url);
        self::assertNotNull($uuid);

        $keyword = self::KEYWORD . '_cached';
        $page = $this->pages->createPage($keyword, true);
        $section = $this->pages->createSection($keyword . '_section', 'image');
        $this->pages->linkSectionToPage($page, $section, 10);
        $this->setField($section, 'img_src', $url);
        $this->pages->invalidatePageScopedCaches();

        // The first request builds and caches the page, the second reads it from the cache.
        foreach ([1, 2] as $request) {
            $this->client->request('GET', '/cms-api/v1/pages/by-keyword/' . $keyword . '?language_id=' . self::LANGUAGE_ID);
            self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
            self::assertSame(self::ASSET_ALT, $this->altsBySectionName()[$keyword . '_section'] ?? null, "Request {$request}");
        }

        $this->em->getConnection()->executeStatement(
            "UPDATE texts t INNER JOIN assets a ON a.id = t.owner_id SET t.content = :alt WHERE t.id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'asset'") . " AND t.text_key = 'alt' AND a.uuid = :uuid",
            ['alt' => 'qa alt changed later', 'uuid' => $uuid],
        );
        $this->em->clear();

        $this->client->request('GET', '/cms-api/v1/pages/by-keyword/' . $keyword . '?language_id=' . self::LANGUAGE_ID);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertSame('qa alt changed later', $this->altsBySectionName()[$keyword . '_section'] ?? null, 'The cached page must not hold the old alt');
    }

    private function createAssetWithAlt(): string
    {
        /** @var AssetStorageService $storage */
        $storage = $this->service(AssetStorageService::class);
        $type = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::ASSET_TYPES,
            'lookupCode' => LookupService::ASSET_TYPES_ASSET,
        ]);
        self::assertInstanceOf(Lookup::class, $type);

        $uuid = $storage->generateUuid();
        $asset = new Asset(new \DateTimeImmutable('now'));
        $asset->setUuid($uuid);
        $asset->setAssetType($type);
        $asset->setName('qa-alt.png');
        $this->em->persist($asset);
        $this->em->flush();
        // The asset's alt is a text of the store (owner `asset`), written through the asset's text service
        $assetTexts = self::getContainer()->get(AssetTexts::class);
        self::assertInstanceOf(AssetTexts::class, $assetTexts);
        $assetTexts->write((int) $asset->getId(), self::LANGUAGE_ID, self::ASSET_ALT);

        return $storage->publicUrl($uuid);
    }

    private function setField(Section $section, string $fieldName, string $value): void
    {
        $this->pages->setSectionField($section, $fieldName, $value, self::LANGUAGE_ID);
    }

    /**
     * @return array<string, mixed> section name => alt content
     */
    private function altsBySectionName(): array
    {
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);
        $data = $payload['data'] ?? null;
        self::assertIsArray($data);
        $page = $data['page'] ?? null;
        self::assertIsArray($page);
        $sections = $page['sections'] ?? null;
        self::assertIsArray($sections);

        $alts = [];
        foreach ($sections as $section) {
            self::assertIsArray($section);
            $name = $section['section_name'] ?? $section['name'] ?? null;
            $alt = $section['alt'] ?? null;
            if (is_string($name)) {
                $alts[$name] = is_array($alt) ? ($alt['content'] ?? null) : null;
            }
        }

        return $alts;
    }
}

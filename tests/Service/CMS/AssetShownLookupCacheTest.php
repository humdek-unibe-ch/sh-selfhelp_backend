<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS;

use App\Entity\Asset;
use App\Entity\Lookup;
use App\Entity\Page;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * A marked asset shown by a live published page is looked up once; the second delivery reuses the cached answer (F370).
 */
final class AssetShownLookupCacheTest extends QaWebTestCase
{
    private const BODY = 'qa-shown-lookup-body';

    /** @var list<string> */
    private array $writtenFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->writtenFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testTheLookupIsCached(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $storage = $this->service(AssetStorageService::class);
        $asset = $this->createPublicAsset($em, $storage);
        $uuid = $asset->getUuid();

        $this->service(DeletedMarker::class)->mark('assets', (int) $asset->getId(), null);
        $em->refresh($asset);

        $pages = new PageSectionFactory(
            $em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $page = $pages->createPage('qa_asset_shown_page', true);
        $this->service(PageVersionService::class)->publishAsSystem((int) $page->getId(), 'qa_asset_shown');
        $em->refresh($page);
        self::assertInstanceOf(Page::class, $page);
        $page->setPublishedCopy(
            json_encode(['qa_asset' => $uuid], JSON_THROW_ON_ERROR),
            $page->getPublishedVersion(),
        );
        $em->flush();

        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateAllListsInCategory();

        $first = $this->likeQueriesFor('/cms-api/v1/assets/' . $uuid);
        $second = $this->likeQueriesFor('/cms-api/v1/assets/' . $uuid);

        self::assertGreaterThan(0, $first, 'The first delivery runs the published-page lookup.');
        self::assertSame(0, $second, 'The second delivery reuses the cached lookup.');
    }

    private function likeQueriesFor(string $uri): int
    {
        $this->client->enableProfiler();
        $this->client->request('GET', $uri);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile, 'The profiler is not available');
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $count = 0;
        foreach ($collector->getQueries() as $queries) {
            if (!is_array($queries)) {
                continue;
            }
            foreach ($queries as $query) {
                $sql = is_array($query) && isset($query['sql']) && is_string($query['sql']) ? $query['sql'] : '';
                if (str_contains($sql, 'published_json LIKE')) {
                    $count++;
                }
            }
        }

        return $count;
    }

    private function createPublicAsset(EntityManagerInterface $em, AssetStorageService $storage): Asset
    {
        $uuid = $storage->generateUuid();
        $type = $em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::ASSET_TYPES,
            'lookupCode' => LookupService::ASSET_TYPES_ASSET,
        ]);
        self::assertInstanceOf(Lookup::class, $type);

        $asset = new Asset(new \DateTimeImmutable('now'));
        $asset->setUuid($uuid);
        $asset->setAssetType($type);
        $asset->setName('qa-shown.txt');
        $asset->setMimeType('text/plain');
        $asset->setContentHash(hash('sha256', self::BODY));
        $em->persist($asset);
        $em->flush();

        $root = $storage->storageRoot();
        if (!is_dir($root)) {
            mkdir($root, 0755, true);
        }
        $path = $storage->contentPath(hash('sha256', self::BODY));
        file_put_contents($path, self::BODY);
        $this->writtenFiles[] = $path;

        return $asset;
    }
}

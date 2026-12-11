<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Service\CMS\Admin\PageVersionInfo;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Revision\RevisionJournal;
use App\Tests\Support\NarrowsJson;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Publishing a page and the versions that come of it, through the service and the real database.
 *
 * A publish writes a `page` revision to the journal and the live copy (`pages.published_json`,
 * `pages.published_version`) in one transaction; the version id is the journal version number. Every test runs
 * inside the DAMA transaction, so nothing is cleaned up by hand.
 */
#[Group('integration')]
#[Group('versioning')]
class PageVersionServiceTest extends KernelTestCase
{
    use NarrowsJson;

    private PageVersionService $pageVersionService;
    private PageRepository $pageRepository;
    private RevisionJournal $journal;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = static::getContainer();
        $pageVersionService = $container->get(PageVersionService::class);
        $pageRepository = $container->get(PageRepository::class);
        $journal = $container->get(RevisionJournal::class);
        $entityManager = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(PageVersionService::class, $pageVersionService);
        self::assertInstanceOf(PageRepository::class, $pageRepository);
        self::assertInstanceOf(RevisionJournal::class, $journal);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->pageVersionService = $pageVersionService;
        $this->pageRepository = $pageRepository;
        $this->journal = $journal;
        $this->entityManager = $entityManager;

        // Publishing checks the caller's grant on the page like every page write: act as the QA admin.
        $admin = $entityManager->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $tokenStorage = $container->get(TokenStorageInterface::class);
        self::assertInstanceOf(TokenStorageInterface::class, $tokenStorage);
        $tokenStorage->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
    }

    private function homeId(): int
    {
        $page = $this->pageRepository->findOneBy(['keyword' => 'home']);
        self::assertNotNull($page, 'Test page not found');
        self::assertNotNull($page->getId());

        return $page->getId();
    }

    public function testPublishWritesTheRevisionAndTheLiveCopyTogether(): void
    {
        $pageId = $this->homeId();

        $version = $this->pageVersionService->createAndPublishVersion($pageId, 'Test Version', ['description' => 'made by a test']);

        self::assertInstanceOf(PageVersionInfo::class, $version);
        self::assertSame('Test Version', $version->name);
        self::assertGreaterThan(0, $version->version);
        self::assertSame($version->version, $version->id(), 'the version id is the journal version number');
        self::assertTrue($version->isPublished());
        self::assertSame(['description' => 'made by a test'], $version->metadata);

        $page = $this->pageRepository->find($pageId);
        self::assertNotNull($page);
        $this->entityManager->refresh($page);
        self::assertSame($version->version, $page->getPublishedVersion(), 'the live copy names the version it copies');
        $copy = $this->asArray($page->getPublishedSnapshot() ?? []);
        self::assertNotEmpty($this->asArray($copy['page'] ?? [])['sections'] ?? [], 'the live copy holds the snapshot');

        $header = $this->journal->header('page', $pageId, $version->version);
        self::assertSame('publish', $header['operation']);
        self::assertSame('Test Version', $header['label']);
        self::assertArrayHasKey('published_at', $header);
    }

    public function testUnpublishEmptiesTheLiveCopyAndKeepsTheVersion(): void
    {
        $pageId = $this->homeId();
        $version = $this->pageVersionService->createAndPublishVersion($pageId, 'Test Unpublish');

        $this->pageVersionService->unpublishPage($pageId);

        $page = $this->pageRepository->find($pageId);
        self::assertNotNull($page);
        $this->entityManager->refresh($page);
        self::assertNull($page->getPublishedVersion());
        self::assertNull($page->getPublishedJson());
        self::assertFalse($page->isPublished());
        self::assertNull($this->pageVersionService->getPublishedVersionNumber($pageId));

        // The version stays readable and the unpublish is a revision of its own.
        self::assertSame($version->version, $this->pageVersionService->getVersion($pageId, $version->version)->version);
        $unpublish = $this->journal->header('page', $pageId, $version->version + 1);
        self::assertSame('unpublish', $unpublish['operation']);
    }

    public function testPublishingAnOlderVersionCopiesItsSnapshotWithoutANewRevision(): void
    {
        $pageId = $this->homeId();
        $first = $this->pageVersionService->createAndPublishVersion($pageId, 'v1');
        $second = $this->pageVersionService->createAndPublishVersion($pageId, 'v2');
        self::assertGreaterThan($first->version, $second->version);
        $head = $this->journal->currentVersion('page', $pageId);

        $again = $this->pageVersionService->publishVersion($pageId, $first->version);

        self::assertSame($first->version, $again->version);
        $page = $this->pageRepository->find($pageId);
        self::assertNotNull($page);
        $this->entityManager->refresh($page);
        self::assertSame($first->version, $page->getPublishedVersion());
        self::assertSame($head, $this->journal->currentVersion('page', $pageId), 'the version already exists: nothing is appended');
    }

    public function testTheVersionListHoldsThePublishedVersionsNewestFirst(): void
    {
        $pageId = $this->homeId();
        $versions = [];
        for ($i = 1; $i <= 3; $i++) {
            $versions[] = $this->pageVersionService->createAndPublishVersion($pageId, "Test Version {$i}");
        }
        $this->pageVersionService->unpublishPage($pageId);

        $history = $this->pageVersionService->getVersionHistory($pageId, 10, 0);

        self::assertGreaterThanOrEqual(3, $history['total_count']);
        $listed = array_map(static fn (array $row): mixed => $row['id'], $history['versions']);
        self::assertSame([$versions[2]->version, $versions[1]->version, $versions[0]->version], array_slice($listed, 0, 3), 'newest first; the unpublish is no version');
        self::assertTrue($history['versions'][0]['is_published']);
        self::assertSame('Test Version 3', $history['versions'][0]['version_name']);
    }

    public function testCompareTwoVersions(): void
    {
        $pageId = $this->homeId();
        $version1 = $this->pageVersionService->createAndPublishVersion($pageId, 'Version 1');
        $version2 = $this->pageVersionService->createAndPublishVersion($pageId, 'Version 2');

        $comparison = $this->pageVersionService->compareVersions($pageId, $version1->version, $version2->version, 'summary');

        self::assertArrayHasKey('version1', $comparison);
        self::assertArrayHasKey('version2', $comparison);
        self::assertArrayHasKey('diff', $comparison);
        self::assertSame('summary', $comparison['format']);
        self::assertSame($version1->version, $this->asArray($comparison['version1'])['id']);
    }

    public function testADeletedVersionLeavesTheListButStaysInTheJournal(): void
    {
        $pageId = $this->homeId();
        $old = $this->pageVersionService->createAndPublishVersion($pageId, 'old');
        $this->pageVersionService->createAndPublishVersion($pageId, 'new');

        $this->pageVersionService->deleteVersion($pageId, $old->version);

        $listed = array_map(static fn (array $row): mixed => $row['id'], $this->pageVersionService->getVersionHistory($pageId, 50, 0)['versions']);
        self::assertNotContains($old->version, $listed, 'a deleted version leaves the list');
        self::assertNotEmpty($this->journal->stateAt('page', $pageId, $old->version), 'the revision and its content stay');
        $header = $this->journal->header('page', $pageId, $old->version);
        self::assertArrayHasKey('hidden_at', $header);
    }

    public function testThePublishedVersionCannotBeDeleted(): void
    {
        $pageId = $this->homeId();
        $version = $this->pageVersionService->createAndPublishVersion($pageId, 'Test Delete Published');

        try {
            $this->pageVersionService->deleteVersion($pageId, $version->version);
            self::fail('the live version must not be deletable');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('bad_request', $e->getMessage());
            self::assertStringContainsString('Cannot delete the currently published version', $e->displayText());
        }
    }

    public function testAVersionOfAnotherPageIsNotFound(): void
    {
        $pageId = $this->homeId();
        $version = $this->pageVersionService->createAndPublishVersion($pageId, 'mine');

        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(404);
        $this->pageVersionService->getVersion($pageId, $version->version + 1000);
    }
}

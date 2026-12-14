<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\CMS\Admin\SystemPagePublisher;
use App\Service\Revision\Kind\PageRevisionAdapter;
use App\Service\Revision\RevisionJournal;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The system pages are published through the journal like every other page (F140): the migrations write their draft,
 * and what runs after them gives a page that was never published its first version, brings a page the platform
 * published up to date, and leaves a page an editor published alone.
 */
#[PhpUnitGroup('integration')]
final class SystemPagePublisherTest extends QaKernelTestCase
{
    private Connection $db;
    private SystemPagePublisher $publisher;
    private PageVersionService $versions;
    private RevisionJournal $journal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->em->getConnection();
        $this->publisher = $this->service(SystemPagePublisher::class);
        $this->versions = $this->service(PageVersionService::class);
        $this->journal = $this->service(RevisionJournal::class);
    }

    public function testEverySystemPageOfAnInstallIsPublishedAfterTheMigrations(): void
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT p.id, p.keyword, p.published_version, p.published_json
             FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types AND pt.kind = 'system'
             WHERE p.deleted_at IS NULL",
        );
        self::assertNotSame([], $rows);

        foreach ($rows as $row) {
            $keyword = $this->coerceString($row['keyword']);
            self::assertNotNull($row['published_version'], "The system page '{$keyword}' serves a published version.");
            self::assertNotNull($row['published_json'], "The system page '{$keyword}' has its live copy.");
            self::assertTrue(
                $this->journal->hasRevisions(PageRevisionAdapter::KIND, $this->coerceInt($row['id'])),
                "The system page '{$keyword}' has its publication in the journal.",
            );
        }
    }

    public function testAPageThatWasNeverPublishedIsPublishedAsThePlatform(): void
    {
        [$pageId, $keyword] = $this->aSystemPage();
        $versionBefore = $this->journal->currentVersion(PageRevisionAdapter::KIND, $pageId);
        $this->db->executeStatement('UPDATE pages SET published_json = NULL, published_version = NULL WHERE id = :id', ['id' => $pageId]);
        $this->em->clear();

        $result = $this->publisher->publishPending();

        self::assertContains($keyword, $result['published']);
        self::assertNotContains($keyword, $result['left']);
        self::assertSame([], $result['failed']);
        $version = $this->journal->currentVersion(PageRevisionAdapter::KIND, $pageId);
        self::assertSame($versionBefore + 1, $version, 'The publication is the next version of the page.');
        self::assertSame($version, $this->coerceInt($this->db->fetchOne('SELECT published_version FROM pages WHERE id = :id', ['id' => $pageId])));
        $header = $this->journal->header(PageRevisionAdapter::KIND, $pageId, $version);
        self::assertSame('system', $header['actor_kind']);
        self::assertSame('system', $header['source']);
        self::assertSame(SystemPagePublisher::LABEL_INITIAL, $header['label']);
    }

    public function testAPageThePlatformPublishedIsPublishedAgainWhenItsDraftChanged(): void
    {
        [$pageId, $keyword] = $this->aSystemPage();
        $this->publisher->publishPending();
        $this->em->clear();
        $published = $this->journal->currentVersion(PageRevisionAdapter::KIND, $pageId);
        self::assertFalse($this->versions->hasUnpublishedChanges($pageId), 'The page matches its live copy before the change.');

        // The platform published it (its actor is `system`); a content migration then changes the draft.
        $this->db->executeStatement("UPDATE revisions SET actor_kind = 'system' WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'page'") . " AND item_id = :id AND version = :version", ['id' => $pageId, 'version' => $published]);
        $this->changeTheDraft($pageId);
        self::assertTrue($this->versions->hasUnpublishedChanges($pageId));

        $result = $this->publisher->publishPending();

        self::assertContains($keyword, $result['updated']);
        $version = $this->journal->currentVersion(PageRevisionAdapter::KIND, $pageId);
        self::assertSame($published + 1, $version);
        self::assertSame(SystemPagePublisher::LABEL_UPDATED, $this->journal->header(PageRevisionAdapter::KIND, $pageId, $version)['label']);
        $this->em->clear();
        self::assertFalse($this->versions->hasUnpublishedChanges($pageId), 'The visitors now get what the migration wrote.');
    }

    public function testAPageAnEditorPublishedIsLeftAloneWhenItsDraftChanged(): void
    {
        [$pageId, $keyword] = $this->aSystemPage();
        $this->actAsAdmin();
        $this->versions->createAndPublishVersion($pageId, 'Edited by an editor');
        $this->em->clear();
        $published = $this->journal->currentVersion(PageRevisionAdapter::KIND, $pageId);
        self::assertSame('user', $this->journal->header(PageRevisionAdapter::KIND, $pageId, $published)['actor_kind']);

        $this->changeTheDraft($pageId);
        $result = $this->publisher->publishPending();

        self::assertContains($keyword, $result['left'], 'The operator is told that an editor\'s publication differs from the draft.');
        self::assertNotContains($keyword, $result['updated']);
        self::assertSame($published, $this->journal->currentVersion(PageRevisionAdapter::KIND, $pageId), 'No new version: the editor\'s live copy stays.');
        self::assertSame($published, $this->coerceInt($this->db->fetchOne('SELECT published_version FROM pages WHERE id = :id', ['id' => $pageId])));
    }

    // -- helpers ----------------------------------------------------------------

    /**
     * @return array{0: int, 1: string} a system page of the install: its id and keyword
     */
    private function aSystemPage(): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT p.id, p.keyword
             FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types AND pt.kind = 'system'
             WHERE p.deleted_at IS NULL AND p.keyword = 'login'
             LIMIT 1",
        );
        self::assertIsArray($row, 'The install has the system page "login".');

        return [$this->coerceInt($row['id']), $this->coerceString($row['keyword'])];
    }

    /** What a content migration does to a system page: it changes the draft. */
    private function changeTheDraft(int $pageId): void
    {
        $this->db->executeStatement('UPDATE pages SET is_headless = 1 - is_headless WHERE id = :id', ['id' => $pageId]);
        $this->em->clear();
    }

    private function actAsAdmin(): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));

        $context = $this->service(UserContextService::class);
        $reflection = new \ReflectionClass($context);
        foreach (['userResolved' => false, 'cachedUser' => null] as $property => $value) {
            if ($reflection->hasProperty($property)) {
                $reflection->getProperty($property)->setValue($context, $value);
            }
        }
    }
}

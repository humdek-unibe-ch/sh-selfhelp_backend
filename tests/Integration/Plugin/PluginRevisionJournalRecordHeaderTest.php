<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Plugin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataTable;
use App\Entity\Plugin\Plugin;
use App\Entity\User;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Revision\PluginRandomSeedInterface;
use App\Plugin\Revision\PluginRevisionJournalInterface;
use App\Plugin\Users\PluginRecordWriterInterface;
use App\Repository\LookupCodeSql;
use App\Service\ACL\ACLService;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\DataTableExportService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\CMS\DataService;
use App\Service\CMS\Effective\PublicSectionAccessService;
use App\Service\CMS\Effective\PublicSectionScope;
use App\Service\Core\LookupService;
use App\Service\Revision\RevisionOrigin;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\Plugin\QaUsersPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * What the header of a revision says about a record a plugin writes through `PluginRecordWriterInterface::saveFor()`,
 * the other half of the plugin journal API (C8, C14, C15, F317): the host fills the writer and the kind of actor, the
 * seed of the plugin's random draw lands on the revision and in the export, and a write that names the page and the
 * section it was made for gets the page version that was served as `page_ref`.
 *
 * The QA users plugin owns the table prefix, the QA items plugin registers the type `qa_item` and its style.
 */
#[PhpUnitGroup('revision-journal')]
final class PluginRevisionJournalRecordHeaderTest extends QaKernelTestCase
{
    private const PREFIX = QaUsersPluginFixture::TABLE_PREFIX;

    private PluginRecordWriterInterface $writer;
    private PluginRandomSeedInterface $seeds;
    private Connection $db;
    private Plugin $usersPlugin;
    private int $adminId;
    private int $ownerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->service(PluginRecordWriterInterface::class);
        $seeds = self::getContainer()->get('test.plugin_random_seed');
        self::assertInstanceOf(PluginRandomSeedInterface::class, $seeds);
        $this->seeds = $seeds;
        $this->db = $this->em->getConnection();

        $invalidator = $this->service(PluginCacheInvalidator::class);
        $this->usersPlugin = QaUsersPluginFixture::install($this->em, $invalidator);
        QaItemPluginFixture::install($this->em, $this->service(PluginCatalogueSynchronizer::class), $invalidator);

        $this->adminId = $this->userId(QaBaselineFixture::QA_ADMIN_EMAIL);
        $this->ownerId = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
    }

    protected function tearDown(): void
    {
        $requests = $this->service(RequestStack::class);
        while ($requests->getCurrentRequest() !== null) {
            $requests->pop();
        }
        $this->signInAs(null);
        // The cache pool outlives the database rollback: the next test must not find the QA plugins.
        $invalidator = $this->service(PluginCacheInvalidator::class);
        QaUsersPluginFixture::forget($invalidator);
        QaItemPluginFixture::forgetCaches($this->service(CacheService::class), $invalidator);
        parent::tearDown();
    }

    // == who: the kind of actor and the writer (F317) ==========================================

    public function testAPersonWhoWritesForThemselvesIsAUserAndThePluginIsTheWriter(): void
    {
        $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);

        $recordId = $this->saveFor('kind_user', $this->ownerId);

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('plugin', $row['source']);
        self::assertSame('user', $row['actor_kind']);
        self::assertSame($this->ownerId, $this->asInt($row['id_users']));
        self::assertSame($this->ownerId, $this->asInt($row['id_owner_users']));
        self::assertSame($this->pluginWriter(), $row['writer']);
    }

    public function testAManagerWhoWritesForAParticipantEntersTheRecordOnTheirBehalf(): void
    {
        // The administrator manages everybody; the host has checked that before the write, the plugin states nothing.
        $this->signInAs(QaBaselineFixture::QA_ADMIN_EMAIL);

        $recordId = $this->saveFor('kind_on_behalf', $this->adminId);

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('plugin', $row['source'], 'the door is still the plugin');
        self::assertSame('on_behalf', $row['actor_kind'], 'the same word a core form entered on behalf has');
        self::assertSame($this->adminId, $this->asInt($row['id_users']), 'the actor is the person who typed it');
        self::assertSame($this->ownerId, $this->asInt($row['id_owner_users']), 'the participant owns the record');
        self::assertSame($this->pluginWriter(), $row['writer']);
        self::assertSame('on_behalf', $this->headerOf($recordId)['actor_kind'], 'the history API says it too');

        // A later write by the participant themselves is the participant's own.
        $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $this->saveFor('kind_on_behalf', $this->ownerId, ['note' => 'my own edit'], recordId: $recordId);
        self::assertSame('user', $this->revisionRow($recordId, 2)['actor_kind']);
        self::assertSame($this->ownerId, $this->asInt($this->revisionRow($recordId, 2)['id_users']));
        self::assertSame('on_behalf', $this->revisionRow($recordId, 1)['actor_kind'], 'the first revision keeps what it was');
    }

    public function testAVisitorOfAPublicEndpointWritesAsAVisitor(): void
    {
        $this->signInAs(null);
        // A public plugin endpoint: a request is being served, nobody is signed in, the plugin passes the system actor.
        $this->service(RequestStack::class)->push(Request::create('/cms-api/v1/qa/public-endpoint', 'POST'));

        $recordId = $this->saveFor('kind_visitor', PluginRecordWriterInterface::SYSTEM_ACTOR);

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('visitor', $row['actor_kind'], 'F317: the host tells a visitor from the system');
        self::assertNull($row['id_users'], 'a visitor has no account to name');
        self::assertSame($this->ownerId, $this->asInt($row['id_owner_users']));
        self::assertSame($this->pluginWriter(), $row['writer']);
    }

    public function testTheSystemOutsideARequestWritesAsTheSystem(): void
    {
        $this->signInAs(null);

        $recordId = $this->saveFor('kind_system', PluginRecordWriterInterface::SYSTEM_ACTOR);

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('system', $row['actor_kind']);
        self::assertNull($row['id_users']);
        self::assertSame($this->pluginWriter(), $row['writer']);
    }

    public function testAJobOfThePluginWritesAsAJobAndTheRevisionNamesIt(): void
    {
        $user = $this->em->getRepository(User::class)->find($this->ownerId);
        self::assertInstanceOf(User::class, $user);
        $job = (new ScheduledJobFactory($this->em))->createDueQueuedEmailJob($user, 'qa_plugin_header_job');
        $jobId = (int) $job->getId();
        $this->signInAs(null);

        $recordId = $this->service(RevisionOrigin::class)->run(
            $jobId,
            null,
            fn (): int => $this->saveFor('kind_job', PluginRecordWriterInterface::SYSTEM_ACTOR),
        );

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('job', $row['actor_kind']);
        self::assertSame($jobId, $this->asInt($row['id_scheduled_jobs']));
        self::assertSame($this->pluginWriter(), $row['writer'], 'the plugin wrote it, whoever ran the job');
    }

    // == the seed of a random draw (C14) =============================================================

    public function testTheSeedOfTheDrawIsStoredOnTheRevisionAndInTheExport(): void
    {
        $this->signInAs(QaBaselineFixture::QA_ADMIN_EMAIL);
        $seed = $this->seeds->seedFor(QaItemPluginFixture::TYPE_CODE, 5, $this->ownerId);

        $drawn = $this->saveFor('seed', $this->adminId, randomSeed: $seed);
        $plain = $this->saveFor('seed', $this->adminId);

        self::assertSame($seed, $this->revisionRow($drawn, 1)['random_seed']);
        self::assertNull($this->revisionRow($plain, 1)['random_seed'], 'a write without a draw names no seed');

        // A later write that names none leaves the seed in the history where it was; the export shows the newest one that was named.
        $this->saveFor('seed', $this->adminId, ['note' => 'edit 2'], recordId: $drawn);
        self::assertNull($this->revisionRow($drawn, 2)['random_seed']);
        $second = $this->seeds->seedFor(QaItemPluginFixture::TYPE_CODE, 5, $this->ownerId, 2);
        $this->saveFor('seed', $this->adminId, ['note' => 'edit 3'], recordId: $drawn, randomSeed: $second);
        $this->saveFor('seed', $this->adminId, ['note' => 'edit 4'], recordId: $drawn);
        self::assertSame($seed, $this->revisionRow($drawn, 1)['random_seed']);
        self::assertSame($second, $this->revisionRow($drawn, 3)['random_seed']);

        $rows = $this->exported('seed');
        self::assertCount(2, $rows);
        self::assertSame($second, $rows[$drawn][DataTableExportService::RANDOM_SEED_COLUMN] ?? null, 'the seed of attempt 2 is the newest one named');
        self::assertArrayNotHasKey(DataTableExportService::RANDOM_SEED_COLUMN, $rows[$plain], 'a record that came from no draw has no seed cell');
        self::assertSame('_random_seed', DataTableExportService::RANDOM_SEED_COLUMN);
    }

    public function testATableWhoseRecordsCameFromNoDrawIsExportedExactlyAsBefore(): void
    {
        $this->signInAs(QaBaselineFixture::QA_ADMIN_EMAIL);
        $recordId = $this->saveFor('no_seed', $this->adminId);

        foreach ($this->exported('no_seed')[$recordId] as $column => $value) {
            self::assertNotSame(DataTableExportService::RANDOM_SEED_COLUMN, $column);
        }
    }

    public function testASeedThatIsEmptyOrTooLongIsRefusedBeforeAnythingIsWritten(): void
    {
        $this->signInAs(QaBaselineFixture::QA_ADMIN_EMAIL);

        foreach (['', str_repeat('s', 192)] as $bad) {
            try {
                $this->saveFor('bad_seed', $this->adminId, randomSeed: $bad);
                self::fail('A seed is 1 to 191 characters long.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(0, $this->asInt($this->db->fetchOne('SELECT COUNT(*) FROM data_tables WHERE name = :n', ['n' => self::PREFIX . 'bad_seed'])), 'not even the table was made');
    }

    // == the page version the write was made on (C15) ======================================================

    public function testAWriteOnAPublishedSectionStoresThePageVersionThatWasServed(): void
    {
        [$page, $sectionId] = $this->itemPage('qa_header_published');
        $versions = $this->service(PageVersionService::class);
        $this->journal()->recordVersion(QaItemPluginFixture::TYPE_CODE, 5, ['title' => 'Item v1']);
        $this->journal()->recordVersion(QaItemPluginFixture::TYPE_CODE, 5, ['title' => 'Item v2']);
        foreach (['one', 'two', 'three'] as $name) {
            $versions->publishAsSystem($page, $name);
        }
        $this->pagesFactory()->invalidatePageScopedCaches();

        $scope = $this->service(PublicSectionAccessService::class)->forSection($page, $sectionId, QaItemPluginFixture::STYLE);
        $this->signInAs(null);
        $recordId = $this->saveFor('page_ref', PluginRecordWriterInterface::SYSTEM_ACTOR, contentRef: 'res:qa_item:5@v2', section: $scope);

        // A page version is a page revision: three publishes make version 3, and the item was at version 2.
        $expected = 'page:' . $page . '@v3';
        self::assertSame('res:qa_item:5@v2', $this->rowColumn($recordId, 'content_ref'));
        self::assertSame($expected, $this->rowColumn($recordId, 'page_ref'));
        $revision = $this->revisionRow($recordId, 1);
        self::assertSame('res:qa_item:5@v2', $revision['content_ref']);
        self::assertSame($expected, $revision['page_ref']);
        self::assertSame($expected, $this->headerOf($recordId)['page_ref']);
        self::assertSame('res:qa_item:5@v2', $this->headerOf($recordId)['content_ref']);

        // The export shows both references.
        $row = $this->exported('page_ref')[$recordId] ?? [];
        self::assertSame($expected, $row[DataTableExportService::PAGE_REF_COLUMN] ?? null);
        self::assertSame('res:qa_item:5@v2', $row[DataTableExportService::CONTENT_REF_COLUMN] ?? null);
    }

    public function testAPageThatWasNeverPublishedIsServedItsDraftAndTheRecordSaysSo(): void
    {
        [$page, $sectionId] = $this->itemPage('qa_header_draft');

        $scope = $this->service(PublicSectionAccessService::class)->forSection($page, $sectionId, QaItemPluginFixture::STYLE);
        $this->signInAs(null);
        $recordId = $this->saveFor('page_ref_draft', PluginRecordWriterInterface::SYSTEM_ACTOR, section: $scope);

        self::assertSame('page:' . $page . '@draft', $this->rowColumn($recordId, 'page_ref'));
        self::assertSame('page:' . $page . '@draft', $this->revisionRow($recordId, 1)['page_ref']);
        self::assertNull($this->rowColumn($recordId, 'content_ref'), 'the page is where it was written, not what was answered');
    }

    public function testAWriteWithoutASectionLeavesThePageReferenceAsItWas(): void
    {
        [$page, $sectionId] = $this->itemPage('qa_header_none');
        $this->service(PageVersionService::class)->publishAsSystem($page, 'one');
        $this->pagesFactory()->invalidatePageScopedCaches();
        $scope = $this->service(PublicSectionAccessService::class)->forSection($page, $sectionId, QaItemPluginFixture::STYLE);
        $this->signInAs(null);

        $recordId = $this->saveFor('page_ref_none', PluginRecordWriterInterface::SYSTEM_ACTOR, section: $scope);
        self::assertSame('page:' . $page . '@v1', $this->rowColumn($recordId, 'page_ref'));

        // A job of the plugin writes the record again and names no page: the revision says so, the record keeps its page.
        $this->saveFor('page_ref_none', PluginRecordWriterInterface::SYSTEM_ACTOR, ['note' => 'touched by a job'], recordId: $recordId);
        self::assertNull($this->revisionRow($recordId, 2)['page_ref']);
        self::assertSame('page:' . $page . '@v1', $this->rowColumn($recordId, 'page_ref'));

        $plain = $this->saveFor('page_ref_never', PluginRecordWriterInterface::SYSTEM_ACTOR);
        self::assertNull($this->rowColumn($plain, 'page_ref'));
        self::assertNull($this->revisionRow($plain, 1)['page_ref']);
    }

    // == helpers ======================================================================================

    /**
     * `saveFor` into `qa_users_<table>` for the QA user, the plugin being the QA users plugin.
     *
     * @param array<string, mixed> $data
     */
    private function saveFor(
        string $table,
        int $actor,
        array $data = ['note' => 'written by a plugin'],
        ?string $contentRef = null,
        ?int $recordId = null,
        ?string $randomSeed = null,
        ?PublicSectionScope $section = null,
    ): int {
        return $this->writer->saveFor(
            QaUsersPluginFixture::PLUGIN_ID,
            $this->ownerId,
            $actor,
            self::PREFIX . $table,
            $data,
            $contentRef,
            $recordId,
            null,
            $randomSeed,
            $section,
        );
    }

    /**
     * An open page with one section of the QA item style that holds item 5.
     *
     * @return array{0: int, 1: int} the page id and the section id
     */
    private function itemPage(string $keyword): array
    {
        $pages = $this->pagesFactory();
        $page = $pages->createPage($keyword, true);
        $section = $pages->createSection($keyword . '_section', QaItemPluginFixture::STYLE);
        $pages->linkSectionToPage($page, $section, 10);
        $pages->setSectionField($section, QaItemPluginFixture::FIELD, '5');
        $pages->invalidatePageScopedCaches();

        return [(int) $page->getId(), (int) $section->getId()];
    }

    private function pagesFactory(): PageSectionFactory
    {
        return new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    private function journal(): PluginRevisionJournalInterface
    {
        $journal = self::getContainer()->get('test.plugin_revision_journal');
        self::assertInstanceOf(PluginRevisionJournalInterface::class, $journal);

        return $journal;
    }

    private function pluginWriter(): string
    {
        return 'plugin:' . QaUsersPluginFixture::PLUGIN_ID . '@' . $this->usersPlugin->getVersion();
    }

    /**
     * The rows of the export of a table by record id, as the admin export builds them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exported(string $table): array
    {
        $dataTable = $this->service(DataService::class)->getDataTableByName(self::PREFIX . $table);
        self::assertInstanceOf(DataTable::class, $dataTable);

        $rows = [];
        foreach ($this->service(DataTableExportService::class)->batches($dataTable, $this->adminId, true, null, true, 1) as $batch) {
            foreach ($batch as $row) {
                $row = self::asArray($row);
                $rows[self::asInt($row['record_id'] ?? null)] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function revisionRow(int $recordId, int $version): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT r.*, op.lookup_code AS operation, src.lookup_code AS source FROM revisions r'
            . ' JOIN lookups op ON op.id = r.id_operations JOIN lookups src ON src.id = r.id_sources'
            . " WHERE r.id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND r.item_id = :id AND r.version = :v",
            ['id' => $recordId, 'v' => $version],
        );
        self::assertIsArray($row, "revision $version of record $recordId");

        return $row;
    }

    /**
     * The newest header the history API shows for a record.
     *
     * @return array<string, mixed>
     */
    private function headerOf(int $recordId): array
    {
        $items = $this->service(DataRevisionService::class)->history($recordId, 1, 100)['items'];
        self::assertNotSame([], $items);

        return self::asArray($items[0]);
    }

    private function rowColumn(int $recordId, string $column): ?string
    {
        $value = $this->db->fetchOne('SELECT `' . $column . '` FROM data_rows WHERE id = :id', ['id' => $recordId]);

        return is_string($value) ? $value : null;
    }

    private function userId(string $email): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, $email . ' must be seeded. Run: composer test:reset-db');

        return (int) $user->getId();
    }

    /** Sign a QA user in (by e-mail) or nobody. */
    private function signInAs(?string $email): void
    {
        $tokens = $this->service(TokenStorageInterface::class);
        if ($email === null) {
            $tokens->setToken(null);
        } else {
            $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
            self::assertInstanceOf(User::class, $user);
            $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }
        // The user context remembers the first user it resolved.
        $this->service(UserContextService::class)->reset();
    }
}

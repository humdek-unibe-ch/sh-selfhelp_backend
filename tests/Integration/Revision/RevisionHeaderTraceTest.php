<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Revision;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataTable;
use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Http\RequestContext;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Users\PluginRecordWriterInterface;
use App\Repository\LookupCodeSql;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\DataTableExportService;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataService;
use App\Service\CMS\DataWrite\RecordRestoreService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Service\Core\UserDataCleanerService;
use App\Service\Revision\ActorKind;
use App\Service\Revision\RevisionOrigin;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\Plugin\QaPlatformJobHandler;
use App\Tests\Support\Plugin\QaPlatformPluginFixture;
use App\Tests\Support\Plugin\QaUsersPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * What the header of a revision says about the write (contract C2), against the real save path and the real
 * database: the kind of actor, the people and the job behind it, the software that wrote it, and for which page
 * and content it was written.
 *
 *  - `actor_kind` is `user` for a signed-in person, `visitor` for a person without an account on a public page,
 *    `system` for a command, `job` while a scheduled job runs (`id_scheduled_jobs` names the job, F286) and
 *    `on_behalf` only when a flow names it;
 *  - `writer` is `core@<version>`, or `plugin:<id>@<semver>` for what a plugin wrote, resolved by the host (F289);
 *  - an impersonation session writes as the impersonated person, and the administrator behind it is
 *    `id_impersonating_users` (`impersonated_by` in the history); erasing the administrator clears the name and
 *    keeps the revision;
 *  - the page version a write was made on (`page_ref`, C15) and the seed of a random draw (`random_seed`, C14).
 */
#[Group('revision-journal')]
final class RevisionHeaderTraceTest extends QaKernelTestCase
{
    private DataService $dataService;
    private RecordRestoreService $restoreService;
    private DataRevisionService $revisions;
    private ScheduledJobExecutor $executor;
    private RevisionOrigin $origin;
    private RequestStack $requests;
    private UserFactory $users;
    private Connection $db;
    private string $coreWriter;
    private bool $usersPluginInstalled = false;
    private bool $platformPluginInstalled = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dataService = $this->service(DataService::class);
        $this->restoreService = $this->service(RecordRestoreService::class);
        $this->revisions = $this->service(DataRevisionService::class);
        $this->executor = $this->service(ScheduledJobExecutor::class);
        $this->origin = $this->service(RevisionOrigin::class);
        $this->requests = $this->service(RequestStack::class);
        $this->users = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $this->db = $this->em->getConnection();

        $version = self::getContainer()->getParameter('tpfwb.cms_version');
        self::assertIsString($version);
        $this->coreWriter = 'core@' . $version;
    }

    protected function tearDown(): void
    {
        QaPlatformJobHandler::$onExecute = null;
        while ($this->requests->getCurrentRequest() !== null) {
            $this->requests->pop();
        }
        $this->signInAs(null);
        if ($this->usersPluginInstalled) {
            QaUsersPluginFixture::forget($this->service(PluginCacheInvalidator::class));
        }
        if ($this->platformPluginInstalled) {
            QaPlatformPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        }
        parent::tearDown();
    }

    // -- who: the kind of actor -----------------------------------------------------------------------

    public function testASignedInPersonWritesAsUserWithTheCoreWriter(): void
    {
        $actor = $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);

        $recordId = $this->save('qa_trace_user', ['title' => 'By a person']);

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('user', $row['actor_kind']);
        self::assertSame($actor, $this->asInt($row['id_users']));
        self::assertNull($row['id_impersonating_users']);
        self::assertNull($row['id_scheduled_jobs']);
        self::assertSame($this->coreWriter, $row['writer']);

        $header = $this->headerOf($recordId);
        self::assertSame('user', $header['actor_kind']);
        self::assertSame($actor, $this->asArray($header['actor'])['id']);
        self::assertNull($header['impersonated_by']);
        self::assertNull($header['job_id']);
    }

    public function testAPersonWithoutAnAccountWritesAsVisitorAndACommandAsSystem(): void
    {
        $this->signInAs(null);

        // A public page: nobody is signed in, but a person's request is being served.
        $this->requests->push(Request::create('/qa/trace/public-form', 'POST'));
        $visitorRecord = $this->save('qa_trace_visitor', ['title' => 'From a public page']);
        $this->requests->pop();

        $visitor = $this->revisionRow($visitorRecord, 1);
        self::assertSame('visitor', $visitor['actor_kind']);
        self::assertNull($visitor['id_users'], 'A visitor has no account to name.');
        self::assertSame($this->coreWriter, $visitor['writer']);

        // A command or an import: no person, no request.
        $systemRecord = $this->save('qa_trace_visitor', ['title' => 'By a command'], transactionBy: LookupService::TRANSACTION_BY_BY_SYSTEM);
        $system = $this->revisionRow($systemRecord, 1);
        self::assertSame('system', $system['actor_kind']);
        self::assertNull($system['id_users']);
    }

    public function testAWriterThatKnowsItActsOnBehalfNamesThatKindAndNoOneElseCan(): void
    {
        $actor = $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $context = (new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_FORM))->withActorKind(ActorKind::OnBehalf);

        $recordId = $this->save('qa_trace_on_behalf', ['title' => 'For somebody else'], context: $context);

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('on_behalf', $row['actor_kind']);
        self::assertSame($actor, $this->asInt($row['id_users']), 'The kind says how; the people on the header say who.');

        // Left to the host, the same person writing for themselves is a user.
        $plain = $this->save('qa_trace_on_behalf', ['title' => 'For myself']);
        self::assertSame('user', $this->revisionRow($plain, 1)['actor_kind']);
    }

    // -- the job ----------------------------------------------------------------------------------------

    public function testAJobRunWritesAsJobNamesTheJobAndLeavesNoScopeBehind(): void
    {
        $owner = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $user = $this->em->getRepository(User::class)->find($owner);
        self::assertInstanceOf(User::class, $user);
        $job = (new ScheduledJobFactory($this->em))->createDueQueuedEmailJob($user, 'qa_trace_core_job');
        $jobId = (int) $job->getId();
        $this->signInAs(null);

        $recordId = $this->origin->run($jobId, null, fn (): int => $this->save(
            'qa_trace_job',
            ['title' => 'By a job', 'id_users' => $owner],
            context: new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_JOB),
            transactionBy: LookupService::TRANSACTION_BY_BY_CRON_JOB,
        ));

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('job', $row['actor_kind']);
        self::assertSame($jobId, $this->asInt($row['id_scheduled_jobs']));
        self::assertNull($row['id_users'], 'A job run has no signed-in person.');
        self::assertSame($owner, $this->asInt($row['id_owner_users']), 'The record still belongs to the person it was made for.');
        self::assertSame($this->coreWriter, $row['writer']);
        self::assertSame('job', $row['source']);

        $header = $this->headerOf($recordId);
        self::assertSame('job', $header['actor_kind']);
        self::assertSame($jobId, $header['job_id']);
        self::assertNull($header['actor']);

        // The scope ended with the run: the next write is the signed-in person's again.
        self::assertNull($this->origin->jobId());
        self::assertNull($this->origin->writer());
        $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $after = $this->save('qa_trace_job', ['title' => 'By the person again']);
        $afterRow = $this->revisionRow($after, 1);
        self::assertSame('user', $afterRow['actor_kind']);
        self::assertNull($afterRow['id_scheduled_jobs']);

        // Removing the job keeps what the job wrote: the revision stays and only the link goes.
        $this->db->executeStatement('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]);
        $kept = $this->revisionRow($recordId, 1);
        self::assertSame('job', $kept['actor_kind']);
        self::assertNull($kept['id_scheduled_jobs']);
    }

    public function testAJobOfAPluginWritesAsJobWithThePluginAsWriter(): void
    {
        $plugin = QaPlatformPluginFixture::install(
            $this->em,
            $this->service(PluginCatalogueSynchronizer::class),
            $this->service(PluginCacheInvalidator::class),
        );
        $this->platformPluginInstalled = true;
        $owner = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $user = $this->em->getRepository(User::class)->find($owner);
        self::assertInstanceOf(User::class, $user);
        $job = (new ScheduledJobFactory($this->em))->create(
            QaPlatformPluginFixture::NOTE_JOB,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $user,
            new \DateTime('now', new \DateTimeZone('UTC')),
            'qa_trace_plugin_job',
            ['plugin_config' => ['item_id' => 1]],
        );
        $jobId = (int) $job->getId();
        $this->signInAs(null);
        QaPlatformJobHandler::$calls = [];

        // What a plugin's job handler does: write a record, knowing nothing of the revision header.
        $recordId = null;
        QaPlatformJobHandler::$onExecute = function (ScheduledJob $running) use (&$recordId, $owner, $jobId): void {
            self::assertSame($jobId, $running->getId());
            $recordId = $this->save(
                'qa_trace_plugin_job',
                ['title' => 'By the plugin job', 'id_users' => $owner],
                context: new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_JOB),
                transactionBy: LookupService::TRANSACTION_BY_BY_CRON_JOB,
            );
        };

        $this->executor->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);

        $calls = $this->handlerCalls();
        self::assertCount(1, $calls, 'The handler of the plugin ran the job once.');
        self::assertSame($jobId, $calls[0]['id']);
        self::assertIsInt($recordId);
        $row = $this->revisionRow($recordId, 1);
        self::assertSame('job', $row['actor_kind']);
        self::assertSame($jobId, $this->asInt($row['id_scheduled_jobs']));
        self::assertSame('plugin:' . QaPlatformPluginFixture::PLUGIN_ID . '@' . $plugin->getVersion(), $row['writer'], 'The software that ran the job: the plugin that contributed its type.');
        self::assertNull($this->origin->jobId());
    }

    // -- the plugin -------------------------------------------------------------------------------------

    public function testAPluginThatWritesForSomebodyElseIsTheWriterWhileTheActorStaysThePersonOnBehalf(): void
    {
        $plugin = QaUsersPluginFixture::install($this->em, $this->service(PluginCacheInvalidator::class));
        $this->usersPluginInstalled = true;
        $adminId = $this->signInAs(QaBaselineFixture::QA_ADMIN_EMAIL);
        $ownerId = $this->userId(QaBaselineFixture::QA_USER_EMAIL);

        $recordId = $this->service(PluginRecordWriterInterface::class)->saveFor(
            QaUsersPluginFixture::PLUGIN_ID,
            $ownerId,
            $adminId,
            QaUsersPluginFixture::TABLE_PREFIX . 'trace',
            ['note' => 'Plan: breathing'],
        );

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('plugin:' . QaUsersPluginFixture::PLUGIN_ID . '@' . $plugin->getVersion(), $row['writer']);
        self::assertSame('plugin', $row['source']);
        self::assertSame('on_behalf', $row['actor_kind'], 'A person who writes for somebody they manage enters the record on their behalf (part 4); the plugin is the software.');
        self::assertSame($adminId, $this->asInt($row['id_users']), 'the actor is still the person who typed it');
        self::assertSame($ownerId, $this->asInt($row['id_owner_users']));
    }

    // -- impersonation ------------------------------------------------------------------------------------

    public function testAnImpersonatedWriteNamesTheImpersonatedPersonAndTheAdministratorBehindItAndErasingTheAdministratorKeepsTheRevision(): void
    {
        $admin = $this->users->createUser('qa.trace.admin@tpfwb.test', 'QA Trace Admin');
        $adminId = (int) $admin->getId();
        $targetId = $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);

        // An impersonation session: the token is the target's, the access token's `act` names the administrator.
        $this->requests->push($this->impersonationRequest($adminId, $targetId));
        $recordId = $this->save('qa_trace_impersonation', ['title' => 'Typed by the administrator']);
        $this->requests->pop();

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('user', $row['actor_kind']);
        self::assertSame($targetId, $this->asInt($row['id_users']), 'The actor is the impersonated person.');
        self::assertSame($adminId, $this->asInt($row['id_impersonating_users']), 'The administrator behind the session is on the header.');
        self::assertSame($targetId, $this->asInt($this->db->fetchOne('SELECT id_users FROM data_rows WHERE id = :id', ['id' => $recordId])));

        $header = $this->headerOf($recordId);
        self::assertSame($targetId, $this->asArray($header['actor'])['id']);
        self::assertSame($adminId, $this->asArray($header['impersonated_by'])['id'], 'The history says who really typed.');
        self::assertSame('QA Trace Admin', $this->asArray($header['impersonated_by'])['name']);

        // A request outside the session is not an impersonation, even for the same person.
        $own = $this->save('qa_trace_impersonation', ['title' => 'Typed by the person'], $recordId);
        self::assertSame($recordId, $own);
        self::assertNull($this->revisionRow($recordId, 2)['id_impersonating_users']);

        // Erasing the administrator clears their name from the history; the revision and what it says stay.
        $removal = $this->service(UserDataCleanerService::class)->removeData($adminId);
        $this->service(UserDataCleanerService::class)->finishAfterCommit($adminId, $removal);

        self::assertGreaterThanOrEqual(1, $removal->removed['data_revision_actor_links']);
        $kept = $this->revisionRow($recordId, 1);
        self::assertNull($kept['id_impersonating_users'], 'The erased administrator is no longer named.');
        self::assertSame($targetId, $this->asInt($kept['id_users']), 'The impersonated person stays on it.');
        self::assertSame('user', $kept['actor_kind']);
        self::assertSame(2, $this->revisionCount($recordId), 'No revision was removed.');
        self::assertNull($this->headerOf($recordId, 1)['impersonated_by']);
    }

    // -- for which content --------------------------------------------------------------------------------

    public function testACoreFormWritesTheSamePageVersionAsContentAndAsPageAndTheRecordKeepsTheLatest(): void
    {
        $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $first = (new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_FORM))->forPage('page:7@v3');

        $recordId = $this->save('qa_trace_page', ['title' => 'Collected on v3'], context: $first);

        $row = $this->revisionRow($recordId, 1);
        self::assertSame('page:7@v3', $row['page_ref']);
        self::assertSame('page:7@v3', $row['content_ref'], 'A core form names the page version as the content it was written for.');
        self::assertSame('page:7@v3', $this->rowColumn($recordId, 'page_ref'));
        self::assertSame('page:7@v3', $this->headerOf($recordId)['page_ref']);

        // The next write is made on a newer version of the page; an import that names none never clears it.
        $this->save('qa_trace_page', ['title' => 'Edited on v4'], $recordId, (new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_FORM))->forPage('page:7@v4'));
        self::assertSame('page:7@v4', $this->revisionRow($recordId, 2)['page_ref']);
        self::assertSame('page:7@v4', $this->rowColumn($recordId, 'page_ref'));
        $this->save('qa_trace_page', ['title' => 'Imported'], $recordId, new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_IMPORT));
        self::assertNull($this->revisionRow($recordId, 3)['page_ref'], 'The header says what this write named: nothing.');
        self::assertSame('page:7@v4', $this->rowColumn($recordId, 'page_ref'), 'The record keeps the page it was last collected on.');

        // The table export shows both references of the record.
        $table = $this->dataService->getDataTableByName('qa_trace_page');
        self::assertInstanceOf(DataTable::class, $table);
        $rows = [];
        foreach ($this->service(DataTableExportService::class)->batches($table, $this->userId(QaBaselineFixture::QA_ADMIN_EMAIL), true, null, true, 1) as $batch) {
            foreach ($batch as $row) {
                $rows[] = self::asArray($row);
            }
        }
        self::assertCount(1, $rows);
        self::assertSame('page:7@v4', $rows[0][DataTableExportService::PAGE_REF_COLUMN] ?? null);
        self::assertSame('page:7@v4', $rows[0][DataTableExportService::CONTENT_REF_COLUMN] ?? null);
    }

    public function testARestoreCarriesThePageVersionOfTheStateItBringsBack(): void
    {
        $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $recordId = $this->save('qa_trace_restore', ['title' => 'One'], context: (new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_FORM))->forPage('page:7@v3'));
        $this->save('qa_trace_restore', ['title' => 'Two'], $recordId, (new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_FORM))->forPage('page:7@v4'));

        $this->restoreService->restoreRecord(
            $this->tableId('qa_trace_restore'),
            $recordId,
            1,
            null,
            true,
            RecordWriteContext::interactive(LookupService::DATA_REVISION_SOURCES_FORM, 2),
        );

        $row = $this->revisionRow($recordId, 3);
        self::assertSame('restore', $row['operation']);
        self::assertSame(1, $this->asInt($row['restored_from_version']));
        self::assertSame('page:7@v3', $row['page_ref'], 'The old state was collected on page version 3.');
        self::assertSame('page:7@v3', $row['content_ref']);
        self::assertSame('page:7@v3', $this->rowColumn($recordId, 'page_ref'));
    }

    public function testTheSeedOfARandomDrawIsStoredOnTheHeader(): void
    {
        $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $context = (new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_PLUGIN))->withRandomSeed('qa-seed-42');

        $recordId = $this->save('qa_trace_seed', ['title' => 'Drawn'], context: $context);

        self::assertSame('qa-seed-42', $this->revisionRow($recordId, 1)['random_seed']);
        $this->save('qa_trace_seed', ['title' => 'Edited'], $recordId);
        self::assertNull($this->revisionRow($recordId, 2)['random_seed'], 'A write without a draw names no seed.');
    }

    public function testAPageReferenceAndASeedAreWellFormedOrRefusedBeforeAnythingIsWritten(): void
    {
        $context = new RecordWriteContext();

        foreach (['', 'page:7', 'page:x@v1', 'res:qa_item:3@v1', 'page:7@draft ', "page:7@v1\n"] as $bad) {
            try {
                $context->withPageRef($bad);
                self::fail(sprintf('"%s" is not a page reference.', $bad));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('page:7@draft', $context->withPageRef('page:7@draft')->pageRef);

        foreach (['', str_repeat('x', 192)] as $bad) {
            try {
                $context->withRandomSeed($bad);
                self::fail('A seed is 1 to 191 characters.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(str_repeat('x', 191), $context->withRandomSeed(str_repeat('x', 191))->randomSeed);
    }

    // -- helpers ---------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $data
     */
    private function save(
        string $table,
        array $data,
        ?int $recordId = null,
        ?RecordWriteContext $context = null,
        string $transactionBy = LookupService::TRANSACTION_BY_BY_USER,
    ): int {
        $result = $this->dataService->saveData(
            $table,
            $data + ['trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            $transactionBy,
            $recordId !== null ? ['record_id' => $recordId] : null,
            false,
            null,
            $context,
        );
        self::assertIsInt($result);

        return $result;
    }

    /** The request of an impersonation session: the authenticator resolved the administrator once. */
    private function impersonationRequest(int $adminId, int $targetId): Request
    {
        $users = $this->em->getRepository(User::class);
        $targetPublicId = $users->findPublicIdById($targetId);
        $adminPublicId = $users->findPublicIdById($adminId);
        self::assertNotNull($targetPublicId);
        self::assertNotNull($adminPublicId);

        $request = Request::create('/qa/trace/impersonation', 'POST');
        $request->attributes->set(RequestContext::TOKEN_PAYLOAD_ATTRIBUTE, [
            'sub' => $targetPublicId,
            'impersonation' => true,
            'act' => ['sub' => $adminPublicId],
        ]);
        $request->attributes->set(RequestContext::IMPERSONATOR_ID_ATTRIBUTE, $adminId);

        return $request;
    }

    /** Sign in as a QA user (by e-mail) or as nobody; returns the user id, 0 for nobody. */
    private function signInAs(?string $email): int
    {
        $tokens = $this->service(TokenStorageInterface::class);
        $userId = 0;
        if ($email === null) {
            $tokens->setToken(null);
        } else {
            $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
            self::assertInstanceOf(User::class, $user);
            $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
            $userId = (int) $user->getId();
        }
        // The user context remembers the first user it resolved.
        $this->service(UserContextService::class)->reset();

        return $userId;
    }

    private function userId(string $email): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return (int) $user->getId();
    }

    private function tableId(string $name): int
    {
        return $this->asInt($this->db->fetchOne('SELECT id FROM data_tables WHERE name = :n', ['n' => $name]));
    }

    private function rowColumn(int $recordId, string $column): ?string
    {
        $value = $this->db->fetchOne('SELECT `' . $column . '` FROM data_rows WHERE id = :id', ['id' => $recordId]);

        return is_string($value) ? $value : null;
    }

    private function revisionCount(int $recordId): int
    {
        return $this->asInt($this->db->fetchOne("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND item_id = :id", ['id' => $recordId]));
    }

    /**
     * What the handlers of the QA platform plugin were asked to run so far (read through a method, so the
     * analyser does not assume the list is still the empty one a test began with).
     *
     * @return list<array{type: string, id: int, config: array<string, mixed>}>
     */
    private function handlerCalls(): array
    {
        return QaPlatformJobHandler::$calls;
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
     * The header the history API shows for a version of a record.
     *
     * @return array<string, mixed>
     */
    private function headerOf(int $recordId, int $version = 1): array
    {
        foreach ($this->revisions->history($recordId, 1, 100)['items'] as $item) {
            $item = $this->asArray($item);
            if ($item['version'] === $version) {
                return $item;
            }
        }
        self::fail("No version $version in the history of record $recordId.");
    }
}

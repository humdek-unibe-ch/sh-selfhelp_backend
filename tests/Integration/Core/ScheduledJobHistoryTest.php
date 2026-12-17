<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Core;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataTable;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Lifecycle\PluginPurger;
use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Revision\PluginRevisionJournalInterface;
use App\Repository\LookupCodeSql;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\Core\LookupService;
use App\Service\Core\UserDataCleanerService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Text\SystemTextResolver;
use App\Service\Text\TextStore;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\Factories\DataGridFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\Plugin\QaPlatformPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A scheduled job is execution history: what was sent, to whom, when, and how it ended (contract C2, findings
 * F284, F341, F357). Removing the thing a job was made for must never erase that history by accident, and a
 * deliberate erasure must say what it removed.
 *
 *  - the foreign keys from a job to its action, table, record, job type and status are RESTRICT, and from an action
 *    to its table and trigger type too; only the owner of a job (`id_users`) still takes it along;
 *  - erasing a user deletes the jobs they own and redacts the jobs made for their records that belong to somebody
 *    else or to nobody (C20, F357): the row, its recipient, status and dates stay, its content goes, a queued one is
 *    cancelled;
 *  - deleting an action only marks it (the caller decides what happens to its queued jobs) and removes no job;
 *    erasing the content of a table (C4) redacts the jobs made for its records; purging a plugin removes the jobs
 *    made for what it removes; deleting a table only marks it and removes no job;
 *  - a plugin update keeps a lookup entry that a job or an action still points at.
 */
#[Group('job-history')]
final class ScheduledJobHistoryTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private Connection $db;
    private DataGridFactory $grid;
    private ScheduledJobFactory $jobs;
    private UserFactory $users;
    private bool $platformPluginInstalled = false;

    /** The first real language (`de-CH`). */
    private const LANGUAGE = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->em->getConnection();
        $this->grid = new DataGridFactory($this->db);
        $this->jobs = new ScheduledJobFactory($this->em);
        $this->users = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
    }

    protected function tearDown(): void
    {
        if ($this->platformPluginInstalled) {
            QaPlatformPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        }
        parent::tearDown();
    }

    public function testNothingThatAJobWasMadeForCascadesAwayWithIt(): void
    {
        $rules = $this->deleteRules('scheduled_jobs');
        foreach (['id_actions', 'id_data_tables', 'id_data_rows', 'id_job_types', 'id_job_status'] as $column) {
            self::assertSame('RESTRICT', $rules[$column] ?? null, "scheduled_jobs.$column keeps the history of the job.");
        }
        self::assertSame('CASCADE', $rules['id_users'] ?? null, 'The owner of a job still takes it along: it is their data.');

        $actionRules = $this->deleteRules('actions');
        foreach (['id_action_trigger_types', 'id_data_tables'] as $column) {
            self::assertSame('RESTRICT', $actionRules[$column] ?? null, "actions.$column does not delete an action behind its back.");
        }

        // And the database really refuses.
        $owner = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $tableId = $this->grid->table('qa_sjh_restrict', ['title' => 'text']);
        $rowId = $this->grid->row($tableId, $owner, ['title' => 'A record a job was made for']);
        $table = $this->em->getRepository(DataTable::class)->find($tableId);
        self::assertInstanceOf(DataTable::class, $table);
        $actionId = (int) (new ActionFactory($this->em))->createAction($table, LookupService::ACTION_TRIGGER_TYPES_FINISHED, [], 'qa_sjh_restrict_action')->getId();
        $this->job('qa_sjh_row_job', null, rowId: $rowId);
        $this->job('qa_sjh_table_job', null, tableId: $tableId);
        $this->job('qa_sjh_action_job', null, actionId: $actionId);

        foreach ([
            'record' => ['DELETE FROM data_rows WHERE id = :id', $rowId],
            'action' => ['DELETE FROM actions WHERE id = :id', $actionId],
            'table' => ['DELETE FROM data_tables WHERE id = :id', $tableId],
        ] as $what => [$sql, $id]) {
            try {
                $this->db->executeStatement($sql, ['id' => $id]);
                self::fail("The $what cannot be deleted while a job was made for it.");
            } catch (ForeignKeyConstraintViolationException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(3, $this->jobCount('qa_sjh_%'), 'No job went.');
    }

    public function testErasingAUsersDataRemovesTheJobsTheyOwnAndRedactsTheOnesMadeForTheirRecords(): void
    {
        $erased = $this->users->createUser('qa.sjh.erased@tpfwb.test', 'QA Erased');
        $other = $this->users->createUser('qa.sjh.other@tpfwb.test', 'QA Other');
        $erasedId = (int) $erased->getId();
        $otherId = (int) $other->getId();
        $tableId = $this->grid->table('qa_sjh_user_erasure', ['title' => 'text']);
        $theirRecord = $this->grid->row($tableId, $erasedId, ['title' => 'Theirs']);
        $otherRecord = $this->grid->row($tableId, $otherId, ['title' => 'Somebody else\'s']);

        $owned = $this->job('qa_sjh_owned', $erased, rowId: $theirRecord);
        $ofAnotherUser = $this->job('qa_sjh_of_another_user', $other, rowId: $theirRecord);
        $ofNobody = $this->job('qa_sjh_of_nobody', null, rowId: $theirRecord);
        $forAnotherRecord = $this->job('qa_sjh_for_another_record', $other, rowId: $otherRecord);
        $unlinked = $this->job('qa_sjh_unlinked', $other);

        $cleaner = $this->service(UserDataCleanerService::class);
        $removal = $cleaner->removeData($erasedId);
        $cleaner->finishAfterCommit($erasedId, $removal);
        $this->em->clear();

        self::assertSame(1, $removal->removed['scheduled_jobs'], 'Only the job they own goes with them: it is their data.');
        self::assertSame(2, $removal->removed['scheduled_jobs_redacted'], 'The two made for their record, whoever they go to, are redacted (C20, F357).');
        self::assertSame(2, $removal->removed['scheduled_jobs_cancelled'], 'Both were still queued: nothing is sent about an erased record.');
        self::assertSame(1, $removal->removed['data_rows']);

        self::assertFalse($this->jobRow($owned), 'The job they own is gone.');
        foreach ([$ofAnotherUser, $ofNobody] as $jobId) {
            $row = $this->jobRow($jobId);
            self::assertIsArray($row, 'A job made for the erased record stays: it is history.');
            self::assertNotNull($row['redacted_at']);
            self::assertNull($row['description'], 'What it said is gone.');
            self::assertNull($row['id_data_rows'], 'It no longer points at the erased record.');
            self::assertSame('deleted', $row['status'], 'A queued one is cancelled.');
            self::assertSame('subject_erased', $row['reason']);
        }
        foreach ([$forAnotherRecord, $unlinked] as $jobId) {
            $row = $this->jobRow($jobId);
            self::assertIsArray($row, 'A job that is not about the erased user is not touched.');
            self::assertNull($row['redacted_at']);
            self::assertSame('queued', $row['status']);
        }
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM data_rows WHERE id = :id', ['id' => $otherRecord]));
    }

    public function testDeletingAnActionOnlyMarksItAndErasingATableRedactsTheJobsMadeForItsRecords(): void
    {
        $owner = $this->users->createUser('qa.sjh.table.owner@tpfwb.test', 'QA Table Owner');
        $watcher = $this->users->createUser('qa.sjh.table.watcher@tpfwb.test', 'QA Table Watcher');
        $tableId = $this->grid->table('qa_sjh_table_erasure', ['title' => 'text']);
        $record = $this->grid->row($tableId, (int) $owner->getId(), ['title' => 'In the table']);
        $table = $this->em->getRepository(DataTable::class)->find($tableId);
        self::assertInstanceOf(DataTable::class, $table);
        $actions = new ActionFactory($this->em);
        $tableAction = $actions->createAction($table, LookupService::ACTION_TRIGGER_TYPES_FINISHED, [], 'qa_sjh_table_action');
        $recordJob = $this->job('qa_sjh_t_record', $watcher, rowId: $record);
        $tableJob = $this->job('qa_sjh_t_table', null, tableId: $tableId);
        $actionJob = $this->job('qa_sjh_t_action', $watcher, actionId: (int) $tableAction->getId());

        // A table and an action that stay, with their own jobs.
        $keptTableId = $this->grid->table('qa_sjh_table_kept', ['title' => 'text']);
        $keptTable = $this->em->getRepository(DataTable::class)->find($keptTableId);
        self::assertInstanceOf(DataTable::class, $keptTable);
        $keptAction = $actions->createAction($keptTable, LookupService::ACTION_TRIGGER_TYPES_FINISHED, [], 'qa_sjh_kept_action');
        $keptActionId = (int) $keptAction->getId();
        $keptJob = $this->job('qa_sjh_kept_by_action', $watcher, actionId: $keptActionId);
        $doomedAction = $actions->createAction($keptTable, LookupService::ACTION_TRIGGER_TYPES_UPDATED, [], 'qa_sjh_doomed_action');
        $doomedActionId = (int) $doomedAction->getId();
        $this->job('qa_sjh_d_of_a_user', $watcher, actionId: $doomedActionId);
        $this->job('qa_sjh_d_of_nobody', null, actionId: $doomedActionId);

        // The action first. Its queued jobs make the caller decide; whatever the answer, deleting only marks the action
        // (rule 5.6c) and removes no job.
        $actionService = $this->asAdmin();
        try {
            $actionService->deleteAction($doomedActionId);
            self::fail('Expected 409: the action has queued jobs.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_CONFLICT, $e->getCode());
            self::assertSame('queued_jobs_decision_required', $e->getMessage());
        }
        self::assertTrue($actionService->deleteAction($doomedActionId, 'keep'));
        $this->em->clear();
        self::assertSame(2, $this->jobCount('qa_sjh_d_%'), 'Marking the action removes no job.');
        self::assertSame(1, $this->jobCount('qa_sjh_kept_by_action'), 'The jobs of the other action are not touched.');
        self::assertIsString($this->db->fetchOne('SELECT deleted_at FROM actions WHERE id = :id', ['id' => $doomedActionId]), 'The action row stays, marked.');

        // Then the table. Deleting it only marks it (rule 5.6c): its row, records, actions and every job stay.
        self::assertTrue($this->service(DataTableService::class)->deleteDataTable('qa_sjh_table_erasure'));
        $this->em->clear();
        self::assertSame(3, $this->jobCount('qa_sjh_t_%'), 'Marking the table removes no job.');
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM data_tables WHERE id = :id', ['id' => $tableId]));

        // Erasing its content (C4) removes the records and, first, redacts the jobs made for them (whoever they go to); the
        // table row stays, marked, with its action and every job row.
        $shown = $table->getDisplayName();
        $erased = $this->service(DataTableService::class)->eraseDataTable($tableId, is_string($shown) && $shown !== '' ? $shown : (string) $table->getName());
        $this->em->clear();
        self::assertSame(1, $erased['jobs'], 'The one job made for a record of the table was redacted, and counted.');
        $row = $this->jobRow($recordJob);
        self::assertIsArray($row, 'The job stays: it is history.');
        self::assertNotNull($row['redacted_at']);
        self::assertNull($row['description'], 'What it said is gone.');
        self::assertNull($row['id_data_rows'], 'It no longer points at the erased record.');
        self::assertSame('deleted', $row['status'], 'It was queued: it is cancelled.');
        self::assertSame('table_erased', $row['reason']);
        foreach ([$tableJob, $actionJob, $keptJob] as $untouched) {
            $row = $this->jobRow($untouched);
            self::assertIsArray($row, 'A job that is not made for a record of the table stays as it was.');
            self::assertNull($row['redacted_at']);
            self::assertSame('queued', $row['status']);
        }
        self::assertFalse($this->db->fetchOne('SELECT id FROM data_rows WHERE id = :id', ['id' => $record]), 'The record is erased.');
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM data_tables WHERE id = :id', ['id' => $tableId]), 'The table row stays.');
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM actions WHERE id = :id', ['id' => (int) $tableAction->getId()]));
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM actions WHERE id = :id', ['id' => $keptActionId]));
    }

    public function testPurgingAPluginRemovesItsDataItsHistoryItsActionsAndItsJobsAndNothingElse(): void
    {
        $plugin = $this->installPlatformPlugin();
        $owner = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $user = $this->em->getRepository(User::class)->find($owner);
        self::assertInstanceOf(User::class, $user);
        $data = $this->service(DataService::class);

        // A table of the plugin with a record that has a history, an action on it, and jobs of three kinds.
        $pluginRecord = $data->saveData(
            'qa_sjh_plugin_table',
            ['title' => 'Plugin data', 'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            null,
            false,
        );
        self::assertIsInt($pluginRecord);
        $this->db->executeStatement('UPDATE data_tables SET id_plugins = :plugin WHERE name = :name', ['plugin' => $plugin->getId(), 'name' => 'qa_sjh_plugin_table']);
        $pluginTable = $this->em->getRepository(DataTable::class)->findOneBy(['name' => 'qa_sjh_plugin_table']);
        self::assertInstanceOf(DataTable::class, $pluginTable);
        $pluginAction = (new ActionFactory($this->em))->createAction($pluginTable, LookupService::ACTION_TRIGGER_TYPES_FINISHED, [], 'qa_sjh_plugin_action');
        self::assertSame(1, $this->recordRevisionCount($pluginRecord));

        $this->jobOfType('qa_sjh_p_type', QaPlatformPluginFixture::NOTE_JOB, $user);
        $this->job('qa_sjh_p_record', null, rowId: $pluginRecord);
        $this->job('qa_sjh_p_action', $user, actionId: (int) $pluginAction->getId());

        // The texts and the history the purge removes with them (F644): the plugin action's subject (a recorded write,
        // so `action:<id>` has a history), an item of the plugin's resource type with a text and a version, and an
        // administrator's override of a text of the plugin.
        $texts = $this->service(TextStore::class);
        $pluginActionId = (int) $pluginAction->getId();
        $this->service(RevisionRecorder::class)->around(
            $this->service(ActionRevisionAdapter::class),
            $pluginActionId,
            new RevisionWrite(),
            static fn () => $texts->write(TextStore::OWNER_ACTION, $pluginActionId, 'qa_sjh_subject', self::LANGUAGE, 'Subject'),
        );
        self::assertGreaterThan(0, $this->revisionCountOfScope('action:' . $pluginActionId), 'The plugin action has a history before the purge.');
        $itemKind = TextStore::OWNER_RESOURCE_PREFIX . QaItemPluginFixture::TYPE_CODE;
        $texts->write($itemKind, 1, 'label', self::LANGUAGE, 'Item');
        $itemKindId = $this->asInt($this->db->fetchOne(
            'SELECT id FROM lookups WHERE type_code = :type AND lookup_code = :kind',
            ['type' => LookupService::TEXT_OWNER_KINDS, 'kind' => $itemKind],
        ));
        $pluginJournal = self::getContainer()->get('test.plugin_revision_journal');
        self::assertInstanceOf(PluginRevisionJournalInterface::class, $pluginJournal);
        $pluginJournal->recordVersion(QaItemPluginFixture::TYPE_CODE, 1, ['label' => 'Item']);
        self::assertSame(1, $this->revisionCountOfScope($itemKind . ':1'), 'The plugin item has a history before the purge.');
        $overrideKey = QaPlatformPluginFixture::PLUGIN_ID . '.qa_label';
        $texts->write(TextStore::OWNER_SYSTEM, SystemTextResolver::OWNER_ID, $overrideKey, self::LANGUAGE, 'Mine');

        // Something of the core that must survive: a table, a record with history, a job, an action with a text.
        $coreRecord = $data->saveData(
            'qa_sjh_core_table',
            ['title' => 'Core data', 'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            null,
            false,
        );
        self::assertIsInt($coreRecord);
        $this->job('qa_sjh_core_job', $user, rowId: $coreRecord);
        $coreTable = $this->em->getRepository(DataTable::class)->findOneBy(['name' => 'qa_sjh_core_table']);
        self::assertInstanceOf(DataTable::class, $coreTable);
        $coreActionId = (int) (new ActionFactory($this->em))->createAction($coreTable, LookupService::ACTION_TRIGGER_TYPES_FINISHED, [], 'qa_sjh_core_action')->getId();
        $texts->write(TextStore::OWNER_ACTION, $coreActionId, 'qa_sjh_core_subject', self::LANGUAGE, 'Core');

        $purger = $this->service(PluginPurger::class);
        $purge = new \ReflectionMethod($purger, 'deletePluginTaggedRows');
        $purge->invoke($purger, $plugin->getId());
        $this->em->clear();

        self::assertSame(0, $this->jobCount('qa_sjh_p_%'), 'The jobs on its job types, for its records and by its actions are gone.');
        self::assertFalse($this->db->fetchOne('SELECT id FROM data_rows WHERE id = :id', ['id' => $pluginRecord]));
        self::assertSame(0, $this->recordRevisionCount($pluginRecord), 'The history of its records goes with them.');
        self::assertSame(0, $this->asInt($this->db->fetchOne("SELECT COUNT(*) FROM revision_values WHERE scope_key = :scope", ['scope' => 'record:' . $pluginRecord])));
        self::assertFalse($this->db->fetchOne('SELECT id FROM actions WHERE id = :id', ['id' => $pluginActionId]));
        self::assertSame(0, $this->asInt($this->db->fetchOne('SELECT COUNT(*) FROM lookups WHERE id_plugins = :plugin', ['plugin' => $plugin->getId()])));

        self::assertSame(0, $this->textCount(TextStore::OWNER_ACTION, $pluginActionId), 'The texts of its action go with the action.');
        self::assertSame(0, $this->revisionCountOfScope('action:' . $pluginActionId), 'So does the history of its action.');
        self::assertSame(0, $this->asInt($this->db->fetchOne(
            "SELECT COUNT(*) FROM texts WHERE id_text_owner_kinds = :kind AND owner_id = 1 AND text_key = 'label'",
            ['kind' => $itemKindId],
        )), 'The texts of the items of its resource type are gone.');
        self::assertSame(0, $this->revisionCountOfScope($itemKind . ':1'), 'So is the history of those items.');
        self::assertSame(0, $this->asInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM lookups WHERE type_code IN (:groups) AND lookup_code = :kind',
            ['groups' => [LookupService::TEXT_OWNER_KINDS, LookupService::REVISION_KINDS], 'kind' => $itemKind],
            ['groups' => ArrayParameterType::STRING],
        )), 'Its text owner kind and journal kind are gone.');
        self::assertSame(0, $this->asInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'system'") . ' AND text_key = :key',
            ['key' => $overrideKey],
        )), 'The overrides of its texts are gone.');

        self::assertSame(1, $this->jobCount('qa_sjh_core_job'), 'A job of the core stays.');
        self::assertSame(1, $this->recordRevisionCount($coreRecord), 'So does the history of a record of the core.');
        self::assertSame(1, $this->textCount(TextStore::OWNER_ACTION, $coreActionId), 'And the text of an action of the core.');
    }

    public function testAPluginUpdateKeepsAJobTypeThatAJobStillRunsOn(): void
    {
        $plugin = $this->installPlatformPlugin();
        $owner = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $user = $this->em->getRepository(User::class)->find($owner);
        self::assertInstanceOf(User::class, $user);
        $jobId = $this->jobOfType('qa_sjh_u_running', QaPlatformPluginFixture::NOTE_JOB, $user);

        $synchronizer = $this->service(PluginCatalogueSynchronizer::class);
        $manifest = $this->manifestWithoutTheNoteJob();
        $synchronizer->sync($plugin, new PluginManifest($manifest));

        self::assertSame(1, $this->lookupCount(QaPlatformPluginFixture::NOTE_JOB), 'A job still runs on the type: the entry stays, inert, until a purge.');
        self::assertSame(1, $this->jobCount('qa_sjh_u_running'), 'The job and its history are untouched.');
        self::assertSame(1, $this->lookupCount(QaPlatformPluginFixture::SLEEP_JOB), 'The types still declared are kept as before.');

        // Once nothing points at it any more, the next update removes it.
        $this->db->executeStatement('DELETE FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]);
        $synchronizer->sync($plugin, new PluginManifest($manifest));
        self::assertSame(0, $this->lookupCount(QaPlatformPluginFixture::NOTE_JOB));
    }

    // -- helpers ---------------------------------------------------------------------------------------

    /**
     * The next version of the QA platform plugin: it no longer declares the note job, neither as a job nor as a lookup entry.
     *
     * @return array<string, mixed>
     */
    private function manifestWithoutTheNoteJob(): array
    {
        $manifest = QaPlatformPluginFixture::manifestData();
        $jobs = is_array($manifest['scheduledJobs'] ?? null) ? $manifest['scheduledJobs'] : [];
        $manifest['scheduledJobs'] = array_values(array_filter(
            $jobs,
            static fn (mixed $job): bool => is_array($job) && ($job['type'] ?? null) !== QaPlatformPluginFixture::NOTE_JOB,
        ));
        $lookups = is_array($manifest['lookups'] ?? null) ? $manifest['lookups'] : [];
        $extends = is_array($lookups['extends'] ?? null) ? $lookups['extends'] : [];
        foreach ($extends as $index => $block) {
            if (!is_array($block) || ($block['typeCode'] ?? null) !== LookupService::JOB_TYPES) {
                continue;
            }
            $entries = is_array($block['entries'] ?? null) ? $block['entries'] : [];
            $block['entries'] = array_values(array_filter(
                $entries,
                static fn (mixed $entry): bool => is_array($entry) && ($entry['code'] ?? null) !== QaPlatformPluginFixture::NOTE_JOB,
            ));
            $extends[$index] = $block;
        }
        $manifest['lookups'] = ['extends' => array_values($extends)];

        return $manifest;
    }

    private function installPlatformPlugin(): \App\Entity\Plugin\Plugin
    {
        $plugin = QaPlatformPluginFixture::install(
            $this->em,
            $this->service(PluginCatalogueSynchronizer::class),
            $this->service(PluginCacheInvalidator::class),
        );
        $this->platformPluginInstalled = true;

        return $plugin;
    }

    /**
     * An email job (queued, due now) made for what the arguments name.
     */
    private function job(string $description, ?User $user, ?int $rowId = null, ?int $tableId = null, ?int $actionId = null): int
    {
        $job = $this->jobs->create(
            LookupService::JOB_TYPES_EMAIL,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $user,
            new \DateTime('now', new \DateTimeZone('UTC')),
            $description,
        );

        return $this->link((int) $job->getId(), $rowId, $tableId, $actionId);
    }

    private function jobOfType(string $description, string $jobType, ?User $user): int
    {
        $job = $this->jobs->create(
            $jobType,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $user,
            new \DateTime('now', new \DateTimeZone('UTC')),
            $description,
        );

        return (int) $job->getId();
    }

    private function link(int $jobId, ?int $rowId, ?int $tableId, ?int $actionId): int
    {
        if ($rowId !== null || $tableId !== null || $actionId !== null) {
            $this->db->executeStatement(
                'UPDATE scheduled_jobs SET id_data_rows = :row, id_data_tables = :tbl, id_actions = :act WHERE id = :id',
                ['row' => $rowId, 'tbl' => $tableId, 'act' => $actionId, 'id' => $jobId],
            );
        }

        return $jobId;
    }

    /**
     * What is left of a job: its content, its record, how it ended and whether it was redacted. False when it is gone.
     *
     * @return array<string, mixed>|false
     */
    private function jobRow(int $jobId): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT j.description, j.id_data_rows, j.redacted_at, j.reason, s.lookup_code AS status
               FROM scheduled_jobs j JOIN lookups s ON s.id = j.id_job_status WHERE j.id = :id',
            ['id' => $jobId],
        );
    }

    private function jobCount(string $descriptionLike): int
    {
        return $this->asInt($this->db->fetchOne('SELECT COUNT(*) FROM scheduled_jobs WHERE description LIKE :d', ['d' => $descriptionLike]));
    }

    private function recordRevisionCount(int $recordId): int
    {
        return $this->asInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId("'record'") . ' AND item_id = :id',
            ['id' => $recordId],
        ));
    }

    private function revisionCountOfScope(string $scopeKey): int
    {
        return $this->asInt($this->db->fetchOne('SELECT COUNT(*) FROM revisions WHERE scope_key = :scope', ['scope' => $scopeKey]));
    }

    private function textCount(string $ownerKind, int $ownerId): int
    {
        return $this->asInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId(':kind') . ' AND owner_id = :id',
            ['kind' => $ownerKind, 'id' => $ownerId],
        ));
    }

    private function lookupCount(string $code): int
    {
        return $this->asInt($this->db->fetchOne('SELECT COUNT(*) FROM lookups WHERE lookup_code = :c', ['c' => $code]));
    }

    private function userId(string $email): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return (int) $user->getId();
    }

    /**
     * What happens to a row of the table when the thing a column points at is deleted.
     *
     * @return array<string, string> column => rule
     */
    private function deleteRules(string $table): array
    {
        /** @var array<string, string> $rules */
        $rules = $this->db->fetchAllKeyValue(
            'SELECT k.COLUMN_NAME, rc.DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS rc'
            . ' JOIN information_schema.KEY_COLUMN_USAGE k ON k.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND k.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA'
            . ' WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = :t AND k.TABLE_NAME = :t',
            ['t' => $table],
        );

        return $rules;
    }
}

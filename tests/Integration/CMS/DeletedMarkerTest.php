<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataTable;
use App\Entity\Group;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\AdminAnalyticsService;
use App\Service\CMS\Admin\DataTableExportService;
use App\Service\CMS\DataColumnService;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataRevision\DataRevisionService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataService;
use App\Service\CMS\DataWrite\RecordRestoreService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\FormFileUploadService;
use App\Util\DeletedFilter;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The deleted marker (contract C3): `deleted_at` and `id_deleted_by_users` on the kinds that can be deleted.
 *
 * A deleted record is marked, never removed: its row, its cells, its history and its files stay until somebody
 * erases them on purpose. Every reader of the store leaves it out unless it asks for it (`excludeDeleted: false`),
 * a write to it is refused as "not found", and the history of a deleted record can still be read. The marker
 * service marks once (the first mark stays), restores, and forgets a removed person without un-deleting.
 */
#[PhpUnitGroup('form-list')]
final class DeletedMarkerTest extends QaKernelTestCase
{
    private const TABLE = 'qa_del_marker';

    private DataService $data;
    private DataReadService $dataRead;
    private FormRecordReader $formRecords;
    private RecordRestoreService $restoreService;
    private DataRevisionService $revisions;
    private DeletedMarker $marker;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->data = $this->service(DataService::class);
        $this->dataRead = $this->service(DataReadService::class);
        $this->formRecords = $this->service(FormRecordReader::class);
        $this->restoreService = $this->service(RecordRestoreService::class);
        $this->revisions = $this->service(DataRevisionService::class);
        $this->marker = $this->service(DeletedMarker::class);
        $this->db = $this->em->getConnection();
    }

    protected function tearDown(): void
    {
        $files = $this->service(FormFileUploadService::class);
        $this->removeTree($files->storageRoot() . '/guest');
        parent::tearDown();
    }

    // -- the marker of a record --------------------------------------------------------------------

    public function testDeletingARecordMarksItWithWhenAndByWhomAndKeepsTheRowTheHistoryAndTheEvent(): void
    {
        $actor = $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $kept = $this->save(['title' => 'Kept']);
        $gone = $this->save(['title' => 'Gone']);
        self::assertFalse($this->marker->isDeleted('data_rows', $gone));

        self::assertTrue($this->data->deleteData($this->tableId(), $gone, true));

        $row = $this->db->fetchAssociative(
            'SELECT r.id, r.deleted_at, r.id_deleted_by_users, r.version, t.lookup_code AS trigger_code,'
            . ' TIMESTAMPDIFF(SECOND, r.deleted_at, UTC_TIMESTAMP()) AS age FROM data_rows r'
            . ' LEFT JOIN lookups t ON t.id = r.id_action_trigger_types WHERE r.id = :id',
            ['id' => $gone],
        );
        self::assertIsArray($row, 'The row is marked, not removed.');
        self::assertNotNull($row['deleted_at']);
        self::assertGreaterThanOrEqual(0, $this->asInt($row['age']));
        self::assertLessThan(120, $this->asInt($row['age']), 'The time is UTC and is now.');
        self::assertSame($actor, $this->asInt($row['id_deleted_by_users']));
        self::assertSame('deleted', $row['trigger_code'], 'The event still says what happened; the marker decides who is gone.');
        self::assertTrue($this->marker->isDeleted('data_rows', $gone));
        self::assertFalse($this->marker->isDeleted('data_rows', $kept), 'Nothing else is marked.');
        self::assertFalse($this->marker->isDeleted('data_rows', 987654321), 'What does not exist is not deleted.');

        // The cells and the history stay: a deletion is a version, not an erasure.
        self::assertSame(1, $this->asInt($this->db->fetchOne('SELECT COUNT(*) FROM data_cells WHERE id_data_rows = :id', ['id' => $gone])));
        self::assertSame(2, $this->asInt($row['version']));
        $history = $this->revisions->history($gone, 1, 10)['items'];
        self::assertSame(['delete', 'create'], array_column($history, 'operation'));
        self::assertSame('Gone', $this->revisions->stateAt($gone, 1)['title|0']->value);
    }

    public function testEveryReaderLeavesAMarkedRecordOutUnlessItAsksForIt(): void
    {
        $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $alpha = $this->save(['title' => 'Alpha']);
        $beta = $this->save(['title' => 'Beta']);
        $gamma = $this->save(['title' => 'Gamma']);
        $tableId = $this->tableId();
        $engine = $this->service(DataQueryEngine::class);
        self::assertSame(3, $engine->count(new DataQuery($tableId)));
        self::assertSame(3, $this->asInt($this->service(DataTableService::class)->getDataTableStats(self::TABLE)['totalRows']));
        $entriesBefore = $this->entriesToday();

        $this->data->deleteData($tableId, $beta, true);

        // The data query engine: the one place every list, table, prefill and export of the store reads through.
        $live = new DataQuery($tableId);
        $all = new DataQuery($tableId, excludeDeleted: false);
        self::assertSame([$alpha, $gamma], $this->ids($engine->run($live)->rows));
        self::assertSame(2, $engine->count($live));
        self::assertNull($engine->first($live->forRecord($beta)), 'A deleted record answers like a missing one.');
        self::assertNotNull($engine->first($all->forRecord($beta)), 'An administrator who asks for deleted records gets them.');
        self::assertSame([$alpha, $beta, $gamma], $this->ids($engine->run($all)->rows));
        self::assertSame(3, $engine->count($all));
        self::assertSame(['Alpha', 'Gamma'], array_column($engine->facet($live, 'title'), 'value'));
        self::assertSame(['Alpha', 'Beta', 'Gamma'], array_column($engine->facet($all, 'title'), 'value'));
        $batched = [];
        foreach ($engine->batches($live, 1) as $batch) {
            $batched = [...$batched, ...$this->ids($batch)];
        }
        self::assertSame([$alpha, $gamma], $batched);

        // The legacy readers of the data service.
        self::assertSame([$alpha, $gamma], $this->ids($this->dataRead->getData($tableId, '', false)));
        self::assertSame([$alpha, $beta, $gamma], $this->ids($this->dataRead->getData($tableId, '', false, null, false, false)));
        $batchedByService = [];
        foreach ($this->dataRead->getDataInBatches($tableId, null, true, 1, 1) as $batch) {
            $batchedByService = [...$batchedByService, ...$this->ids($batch)];
        }
        self::assertSame([$alpha, $gamma], $batchedByService);
        self::assertNull($this->data->findRecordInTable($tableId, $beta));
        self::assertNotNull($this->data->findRecordInTable($tableId, $beta, true), 'Only the flows that restore or inspect deleted rows may ask.');
        self::assertSame([], $this->formRecords->getFormRecordDataForRecord(self::TABLE, $beta, true), 'A deleted record never prefills a form.');
        self::assertNotSame([], $this->formRecords->getFormRecordDataForRecord(self::TABLE, $alpha, true));

        // The table screens and the export.
        self::assertSame(2, $this->asInt($this->service(DataTableService::class)->getDataTableStats(self::TABLE)['totalRows']));
        $table = $this->data->getDataTableByName(self::TABLE);
        self::assertInstanceOf(DataTable::class, $table);
        $export = $this->service(DataTableExportService::class);
        $adminId = $this->userId(QaBaselineFixture::QA_ADMIN_EMAIL);
        self::assertSame([$alpha, $gamma], $this->exportedIds($export, $table, $adminId, true));
        self::assertSame([$alpha, $beta, $gamma], $this->exportedIds($export, $table, $adminId, false));

        // The dashboard counts what is there, not what was deleted.
        self::assertSame($entriesBefore - 1, $this->entriesToday());
    }

    public function testAMarkedRecordCannotBeWrittenAgainButItsHistoryStaysReadable(): void
    {
        $this->signInAs(QaBaselineFixture::QA_USER_EMAIL);
        $recordId = $this->save(['title' => 'First']);
        $tableId = $this->tableId();
        $this->data->deleteData($tableId, $recordId, true);
        $revisionsBefore = $this->revisionCount($recordId);

        // An update names a record that is not there.
        $result = $this->data->saveData(
            self::TABLE,
            ['title' => 'After the delete', 'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_UPDATED],
            LookupService::TRANSACTION_BY_BY_USER,
            ['record_id' => $recordId],
            false,
        );
        self::assertFalse($result);
        self::assertSame($revisionsBefore, $this->revisionCount($recordId), 'Nothing was written.');
        self::assertSame('First', $this->cellText($recordId, 'title'));

        foreach ([
            'delete again' => fn () => $this->data->deleteData($tableId, $recordId, true),
            'restore' => fn () => $this->restoreService->restoreRecord($tableId, $recordId, 1, null, true, RecordWriteContext::interactive(LookupService::DATA_REVISION_SOURCES_FORM, 2)),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("A deleted record cannot be written ($what).");
            } catch (ServiceException $e) {
                self::assertSame(404, $e->getCode(), $what);
            }
        }

        // What it said and who did what stays readable for the people who may read history.
        self::assertSame('First', $this->revisions->stateAt($recordId, 1)['title|0']->value);
        self::assertSame(2, $this->revisions->history($recordId, 1, 10)['total']);
    }

    public function testADeletedRecordServesNoFileAndTheTableDownloadLeavesItOut(): void
    {
        // As a plugin or a form stores them: a file column, a key in the cell, a file in the guest directory.
        $files = $this->service(FormFileUploadService::class);
        $recordId = $this->saveBySystem(['qa_note' => 'started']);
        $table = $this->data->getDataTableByName(self::TABLE);
        self::assertInstanceOf(DataTable::class, $table);
        $tableId = (int) $table->getId();
        $key = $files->storeRecordFile($this->upload('track.gpx', '<?xml version="1.0"?><gpx version="1.1"><trk/></gpx>'), $tableId, $recordId, 'qa_track', null);
        $this->service(DataColumnService::class)->markFileColumns($table, ['qa_track']);
        $this->saveBySystem(['qa_track' => json_encode(['key' => $key], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)], $recordId);
        $this->em->clear();

        self::assertNotNull($files->findRecordFilesById($recordId, 'qa_track'));
        self::assertNotNull($files->cellValue($recordId, 'qa_track'));
        self::assertCount(1, $files->findTableFiles(self::TABLE, [$recordId]));

        $this->data->deleteData($tableId, $recordId, false);

        self::assertNull($files->findRecordFilesById($recordId, 'qa_track'), 'A deleted record delivers no file.');
        self::assertNull($files->cellValue($recordId, 'qa_track'));
        self::assertSame([], $files->findTableFiles(self::TABLE, [$recordId]), 'The zip of the table leaves it out.');
        self::assertGreaterThan(0, $this->asInt($this->db->fetchOne('SELECT COUNT(*) FROM data_cells WHERE id_data_rows = :id', ['id' => $recordId])), 'The cells stay for the history and the restore.');
        self::assertNotNull($this->db->fetchOne('SELECT deleted_at FROM data_rows WHERE id = :id', ['id' => $recordId]));
        self::assertNull($this->db->fetchOne('SELECT id_deleted_by_users FROM data_rows WHERE id = :id', ['id' => $recordId]), 'Nobody was signed in: the marker names nobody.');
    }

    // -- the marker service and the filter -------------------------------------------------------------

    public function testTheMarkerIsSetOnceRestoredAndForgetsAPersonWithoutUndeleting(): void
    {
        $first = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $second = $this->userId(QaBaselineFixture::QA_ADMIN_EMAIL);
        $group = (new GroupFactory($this->em))->createGroup('qa_del_marker_group');
        $groupId = (int) $group->getId();

        self::assertTrue($this->marker->mark('groups', $groupId, $first));
        $marked = $this->db->fetchAssociative('SELECT deleted_at, id_deleted_by_users FROM `groups` WHERE id = :id', ['id' => $groupId]);
        self::assertIsArray($marked);
        self::assertSame($first, $this->asInt($marked['id_deleted_by_users']));

        self::assertFalse($this->marker->mark('groups', $groupId, $second), 'A marked item is not marked again.');
        $again = $this->db->fetchAssociative('SELECT deleted_at, id_deleted_by_users FROM `groups` WHERE id = :id', ['id' => $groupId]);
        self::assertSame($marked, $again, 'The first mark stays: who and when are still true.');
        self::assertTrue($this->marker->isDeleted('groups', $groupId));

        // The person is erased: the item stays deleted, nobody is named.
        self::assertGreaterThanOrEqual(1, $this->marker->detachUser($first));
        $detached = $this->db->fetchAssociative('SELECT deleted_at, id_deleted_by_users FROM `groups` WHERE id = :id', ['id' => $groupId]);
        self::assertIsArray($detached);
        self::assertNotNull($detached['deleted_at']);
        self::assertNull($detached['id_deleted_by_users']);

        self::assertTrue($this->marker->restore('groups', $groupId));
        self::assertFalse($this->marker->isDeleted('groups', $groupId));
        self::assertFalse($this->marker->restore('groups', $groupId), 'A live item is not restored again.');
        self::assertFalse($this->marker->mark('groups', 987654321, $first), 'What does not exist is not marked.');

        foreach (['users', 'lookups', 'data_cells', 'groups` SET x = 1 -- '] as $table) {
            try {
                $this->marker->mark($table, 1, null);
                self::fail("$table does not carry the marker.");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testEveryKindThatCarriesTheMarkerIsListedAndNothingElse(): void
    {
        $mapped = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->hasField('deletedAt')) {
                $mapped[] = $metadata->getTableName();
                self::assertTrue($metadata->hasAssociation('deletedBy'), $metadata->getName() . ' names who deleted it.');
            }
        }
        sort($mapped);
        $listed = DeletedMarker::TABLES;
        sort($listed);
        self::assertSame($listed, $mapped, 'The entities with the marker are exactly the tables the marker service knows.');

        foreach (DeletedMarker::TABLES as $table) {
            $columns = $this->db->fetchFirstColumn(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
                . " AND COLUMN_NAME IN ('deleted_at', 'id_deleted_by_users') ORDER BY COLUMN_NAME",
                ['t' => $table],
            );
            self::assertSame(['deleted_at', 'id_deleted_by_users'], $columns, $table);
        }
    }

    public function testTheFilterReadsTheRequestAndAppliesToSqlAndDql(): void
    {
        self::assertSame(DeletedFilter::Exclude, DeletedFilter::fromRequestValue(null));
        self::assertSame(DeletedFilter::Exclude, DeletedFilter::fromRequestValue('nonsense'));
        self::assertSame(DeletedFilter::Exclude, DeletedFilter::fromRequestValue(['only']));
        self::assertSame(DeletedFilter::Only, DeletedFilter::fromRequestValue(' Only '));
        self::assertSame(DeletedFilter::Include, DeletedFilter::fromRequestValue('INCLUDE'));
        self::assertSame('g.deleted_at IS NULL', DeletedFilter::Exclude->sql('g'));
        self::assertSame('g.deleted_at IS NOT NULL', DeletedFilter::Only->sql('g'));
        self::assertSame('1 = 1', DeletedFilter::Include->sql('g'));

        $live = (new GroupFactory($this->em))->createGroup('qa_del_filter_live');
        $gone = (new GroupFactory($this->em))->createGroup('qa_del_filter_gone');
        $this->marker->mark('groups', (int) $gone->getId(), null);
        $this->em->clear();

        $names = function (DeletedFilter $filter): array {
            $qb = $this->em->createQueryBuilder()->select('g.name')->from(Group::class, 'g')
                ->where('g.name IN (:names)')->setParameter('names', ['qa_del_filter_live', 'qa_del_filter_gone'])
                ->orderBy('g.name');
            $filter->applyTo($qb, 'g');

            $found = [];
            foreach ($qb->getQuery()->getSingleColumnResult() as $name) {
                $found[] = self::asString($name);
            }

            return $found;
        };
        self::assertNotNull($live->getId());
        self::assertSame(['qa_del_filter_live'], $names(DeletedFilter::Exclude));
        self::assertSame(['qa_del_filter_gone'], $names(DeletedFilter::Only));
        self::assertSame(['qa_del_filter_gone', 'qa_del_filter_live'], $names(DeletedFilter::Include));
    }

    // -- helpers ---------------------------------------------------------------------------------------

    /**
     * @param array<string, string> $data
     */
    private function save(array $data, ?int $recordId = null): int
    {
        $result = $this->data->saveData(
            self::TABLE,
            $data + ['trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            LookupService::TRANSACTION_BY_BY_USER,
            $recordId !== null ? ['record_id' => $recordId] : null,
            false,
        );
        self::assertIsInt($result);

        return $result;
    }

    /**
     * @param array<string, string> $data
     */
    private function saveBySystem(array $data, ?int $recordId = null): int
    {
        $result = $this->data->saveData(
            self::TABLE,
            $data + ['trigger_type' => LookupService::ACTION_TRIGGER_TYPES_UPDATED],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            $recordId !== null ? ['record_id' => $recordId] : null,
            false,
        );
        self::assertIsInt($result);

        return $result;
    }

    private function signInAs(string $email): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $this->service(UserContextService::class)->reset();

        return (int) $user->getId();
    }

    private function userId(string $email): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return (int) $user->getId();
    }

    private function tableId(): int
    {
        return $this->asInt($this->db->fetchOne('SELECT id FROM data_tables WHERE name = :n', ['n' => self::TABLE]));
    }

    private function revisionCount(int $recordId): int
    {
        return $this->asInt($this->db->fetchOne("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND item_id = :id", ['id' => $recordId]));
    }

    private function cellText(int $recordId, string $fieldKey): ?string
    {
        $value = $this->db->fetchOne(
            'SELECT c.value FROM data_cells c JOIN data_cols dc ON dc.id = c.id_data_cols WHERE c.id_data_rows = :id AND dc.field_key = :k AND c.id_languages IS NULL',
            ['id' => $recordId, 'k' => $fieldKey],
        );

        return is_string($value) ? $value : null;
    }

    private function entriesToday(): int
    {
        $data = $this->service(AdminAnalyticsService::class)->getTodayOperations()['data'] ?? null;

        return $this->asInt($this->asArray($data)['entries_today'] ?? null);
    }

    /**
     * @param iterable<array-key, mixed> $rows
     * @return list<int>
     */
    private function ids(iterable $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $row = $this->asArray($row);
            $ids[] = $this->coerceInt($row['record_id'] ?? null);
        }
        sort($ids);

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function exportedIds(DataTableExportService $export, DataTable $table, int $adminId, bool $excludeDeleted): array
    {
        $rows = [];
        foreach ($export->batches($table, $adminId, true, null, $excludeDeleted, 1) as $batch) {
            $rows = [...$rows, ...$batch];
        }

        return $this->ids($rows);
    }

    private function upload(string $name, string $body): UploadedFile
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'qa_');
        file_put_contents($tmp, $body);

        return new UploadedFile($tmp, $name, null, null, true);
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}

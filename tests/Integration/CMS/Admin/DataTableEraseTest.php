<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataRow;
use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Service\CMS\DataService;
use App\Service\CMS\FormFileUploadService;
use App\Service\Core\LookupService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * Erasing the content of a data table is a deliberate act (contract C4): the caller types the name the table is
 * shown under, the records, their history and their files go for good, an audit row names what went, and the table row
 * stays, marked deleted. A job that points at one of the records does not block it: it is redacted (it keeps the fact
 * that it existed and loses what quoted the record) and a queued one is cancelled with `table_erased`.
 * `ActionErasureTest` covers the jobs and the trigger logs of actions in depth.
 */
#[PhpUnitGroup('integration')]
final class DataTableEraseTest extends QaWebTestCase
{
    use AssertsResponseSchema;

    private const API = '/cms-api/v1';
    private const TABLE = 'qa_erase_endpoint_table';

    private EntityManagerInterface $em;
    private Connection $db;
    private DataTableFactory $tables;

    /** @var list<string> files this test stored, removed in tearDown */
    private array $storedFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->tables = new DataTableFactory($this->em, $this->service(DataService::class));
    }

    protected function tearDown(): void
    {
        foreach ($this->storedFiles as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function testTheNameHasToBeTypedAndAWrongNameErasesNothing(): void
    {
        $admin = $this->loginAsQaAdmin();
        $ownerId = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $this->tables->addRow(self::TABLE, ['qa_field' => 'one'], $ownerId);
        $this->tables->addRow(self::TABLE, ['qa_field' => 'two'], $ownerId);
        $tableId = $this->tableId();

        $wrong = $this->jsonRequest('POST', self::API . "/admin/data/tables/{$tableId}/erase", ['confirm_name' => 'not the name'], $admin);
        $this->assertEnvelopeError($wrong, 400);
        self::assertSame('confirm_name_mismatch', $wrong['error'] ?? null);

        $missing = $this->jsonRequest('POST', self::API . "/admin/data/tables/{$tableId}/erase", [], $admin);
        $this->assertEnvelopeError($missing, 400);

        self::assertSame(2, $this->rowCount($tableId), 'A wrong or missing name erases nothing.');
        self::assertNull($this->deletedAt($tableId), 'And does not mark the table either.');
    }

    public function testErasingRemovesTheRecordsHistoryFilesAndJobsAndLeavesTheTableMarked(): void
    {
        $admin = $this->loginAsQaAdmin();
        $ownerId = $this->userId(QaBaselineFixture::QA_USER_EMAIL);
        $adminId = $this->userId(QaBaselineFixture::QA_ADMIN_EMAIL);
        $fileKey = $this->storeFile($ownerId, 'erase-me.txt');
        $first = $this->tables->addRow(self::TABLE, ['qa_field' => 'one', 'qa_doc' => $fileKey], $ownerId);
        $second = $this->tables->addRow(self::TABLE, ['qa_field' => 'two'], $ownerId);
        $tableId = $this->tableId();
        self::assertGreaterThan(0, $this->revisionCount($first) + $this->revisionCount($second));

        // A queued job points at one of the records: it must not block the erase; it is redacted and cancelled.
        $row = $this->em->getRepository(DataRow::class)->find($first);
        self::assertInstanceOf(DataRow::class, $row);
        $owner = $this->em->getRepository(User::class)->find($ownerId);
        $job = (new ScheduledJobFactory($this->em))->create(
            LookupService::JOB_TYPES_TASK,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $owner instanceof User ? $owner : null,
            new \DateTime('+1 day', new \DateTimeZone('UTC')),
            'qa_erase_endpoint_job',
        );
        $job->setDataRow($row);
        $this->em->flush();
        $jobId = (int) $job->getId();

        $answer = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/data/tables/{$tableId}/erase", [
            'confirm_name' => $this->shownName($tableId),
        ], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/data/table_erased');

        self::assertTrue($answer['erased']);
        self::assertSame(2, $answer['records']);
        self::assertSame(1, $answer['jobs'], 'The queued job of the record was redacted first.');
        self::assertGreaterThanOrEqual(2, $answer['history_revisions']);
        self::assertSame(1, $answer['files']);

        // Rows, cells, history and the stored file are gone.
        self::assertSame(0, $this->rowCount($tableId));
        self::assertSame(0, $this->coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM data_cells c JOIN data_rows r ON r.id = c.id_data_rows WHERE r.id_data_tables = :t', ['t' => $tableId])));
        self::assertSame(0, $this->revisionCount($first) + $this->revisionCount($second));
        self::assertFileDoesNotExist($this->storedFiles[0]);

        // The job stays as the fact that it existed: cancelled, redacted, no longer pointing at the record.
        $kept = $this->db->fetchAssociative(
            'SELECT sj.id_data_rows, sj.redacted_at, sj.reason, js.lookup_code AS status
               FROM scheduled_jobs sj JOIN lookups js ON js.id = sj.id_job_status WHERE sj.id = :id',
            ['id' => $jobId],
        );
        self::assertIsArray($kept, 'A redacted job is not removed.');
        self::assertNull($kept['id_data_rows']);
        self::assertNotNull($kept['redacted_at']);
        self::assertSame('table_erased', $kept['reason']);
        self::assertSame(LookupService::SCHEDULED_JOBS_STATUS_DELETED, $kept['status']);

        // The table row stays, marked deleted, with the person who erased it.
        self::assertNotNull($this->deletedAt($tableId), 'The table stays, marked deleted.');
        self::assertSame($adminId, $this->coerceInt($this->db->fetchOne('SELECT id_deleted_by_users FROM data_tables WHERE id = :id', ['id' => $tableId])));

        // The audit row names who erased what.
        $audit = $this->db->fetchAssociative(
            "SELECT id_users, transaction_log FROM transactions WHERE table_name = 'data_tables' AND id_table_name = :id AND transaction_log LIKE :log ORDER BY id DESC LIMIT 1",
            ['id' => $tableId, 'log' => '%Data table content erased%'],
        );
        self::assertIsArray($audit, 'An audit row records the erase.');
        self::assertSame($adminId, $this->coerceInt($audit['id_users']));
        self::assertStringContainsString('2 records', $this->coerceString($audit['transaction_log']));
    }

    public function testAnUnknownTableIsRefusedLikeEveryTableRoute(): void
    {
        $admin = $this->loginAsQaAdmin();

        // The grant check comes first on every table route, so a table that does not exist reveals nothing.
        $this->assertEnvelope403($this->jsonRequest('POST', self::API . '/admin/data/tables/999999999/erase', ['confirm_name' => 'x'], $admin));
    }

    // -- helpers ----------------------------------------------------------------

    private function userId(string $email): int
    {
        return $this->coerceInt($this->db->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => $email]));
    }

    private function tableId(): int
    {
        return $this->coerceInt($this->db->fetchOne('SELECT id FROM data_tables WHERE name = :name', ['name' => self::TABLE]));
    }

    private function shownName(int $tableId): string
    {
        $name = $this->db->fetchOne("SELECT COALESCE(NULLIF(display_name, ''), name) FROM data_tables WHERE id = :id", ['id' => $tableId]);

        return is_string($name) ? $name : '';
    }

    private function rowCount(int $tableId): int
    {
        return $this->coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM data_rows WHERE id_data_tables = :t', ['t' => $tableId]));
    }

    private function revisionCount(int $recordId): int
    {
        return $this->coerceInt($this->db->fetchOne("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND item_id = :id", ['id' => $recordId]));
    }

    private function deletedAt(int $tableId): ?string
    {
        $at = $this->db->fetchOne('SELECT deleted_at FROM data_tables WHERE id = :id', ['id' => $tableId]);

        return is_string($at) ? $at : null;
    }

    /** Store a real file the way an upload does and return the key a cell holds for it. */
    private function storeFile(int $uploaderId, string $name): string
    {
        $files = $this->service(FormFileUploadService::class);
        $key = sprintf('uploads/form-files/user_%d/section_901/field_doc/%s', $uploaderId, '1_aabbccdd_' . $name);
        $path = $files->storageRoot() . '/' . substr($key, strlen('uploads/form-files/'));
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, 'qa ' . $name);
        $this->storedFiles[] = $path;

        return $key;
    }
}

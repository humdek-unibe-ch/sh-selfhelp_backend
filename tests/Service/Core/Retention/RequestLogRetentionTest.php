<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core\Retention;

use App\Service\Action\CoreRecurringJobs;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\LookupService;
use App\Service\Core\Retention\RetentionCleanupService;
use App\Service\Text\PropertyStore;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Request-log retention and the daily cleanup job (D317, P4-A4).
 */
final class RequestLogRetentionTest extends QaKernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->em->getConnection();
        static::mockTime('2027-03-01');
    }

    public function testOldRowsGo(): void
    {
        $this->setRetentionDays(30);
        $oldId = $this->insertLog('2027-01-29 00:00:00');
        $keptId = $this->insertLog('2027-01-31 00:00:00');

        $counts = $this->service(RetentionCleanupService::class)->run(
            new \DateTimeImmutable('2027-03-01 00:00:00', new \DateTimeZone('UTC')),
        );

        self::assertSame(1, $counts['request_log'] ?? null);
        self::assertFalse($this->db->fetchOne('SELECT id FROM api_request_logs WHERE id = :id', ['id' => $oldId]));
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM api_request_logs WHERE id = :id', ['id' => $keptId]));
    }

    public function testZeroKeepsAll(): void
    {
        $this->setRetentionDays(0);
        $oldId = $this->insertLog('2027-01-29 00:00:00');
        $keptId = $this->insertLog('2027-01-31 00:00:00');

        $counts = $this->service(RetentionCleanupService::class)->run(
            new \DateTimeImmutable('2027-03-01 00:00:00', new \DateTimeZone('UTC')),
        );

        self::assertSame(0, $counts['request_log'] ?? null);
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM api_request_logs WHERE id = :id', ['id' => $oldId]));
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM api_request_logs WHERE id = :id', ['id' => $keptId]));
    }

    public function testTheJobIsAlwaysQueued(): void
    {
        $this->service(CoreRecurringJobs::class)->ensureAll();

        $rows = $this->db->fetchAllAssociative(
            "SELECT sj.date_to_be_executed
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = 'jobTypes' AND jt.lookup_code = :type
         INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = 'scheduledJobsStatus' AND st.lookup_code = 'queued'",
            ['type' => LookupService::JOB_TYPES_RETENTION_CLEANUP],
        );
        self::assertCount(1, $rows);
        $due = self::coerceString($rows[0]['date_to_be_executed'] ?? null);
        self::assertTrue(
            str_starts_with($due, '2027-03-01 02:30') || str_starts_with($due, '2027-03-01'),
            'The first run is due at 02:30 UTC or now: ' . $due,
        );
    }

    private function setRetentionDays(int $days): void
    {
        $pageId = self::coerceInt($this->db->fetchOne("SELECT id FROM pages WHERE keyword = 'tpfwb-cms-preferences'"));
        $fieldId = self::coerceInt($this->db->fetchOne("SELECT id FROM fields WHERE name = 'request_log_retention_days'"));
        self::assertGreaterThan(0, $pageId);
        self::assertGreaterThan(0, $fieldId);
        $this->service(PropertyStore::class)->writePage($pageId, $fieldId, (string) $days);
        $this->service(CmsPreferenceService::class)->invalidateCmsPreferencesCaches();
    }

    private function insertLog(string $requestTime): int
    {
        $this->db->insert('api_request_logs', [
            'path' => '/cms-api/v1/qa-retention',
            'method' => 'GET',
            'status_code' => 200,
            'request_time' => $requestTime,
            'response_time' => $requestTime,
            'duration_ms' => 1,
        ]);

        return (int) $this->db->lastInsertId();
    }
}

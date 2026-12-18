<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Repository\LookupCodeSql;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Which records an analysis sees (contracts C11, C12): the records of test users and the records marked as excluded
 * stay out of the data browser and of the exports unless the reader asks for them (`include_test=1`,
 * `include_excluded=1`), and every row carries the marks as the columns `_is_test`, `_excluded_at` and
 * `_excluded_reason`. Excluding a record needs a reason, writes a record revision and does not hide the record from
 * its owner; including it again reverses that.
 */
#[PhpUnitGroup('integration')]
final class AnalysisScopeTest extends QaWebTestCase
{
    use AssertsResponseSchema;

    private const API = '/cms-api/v1';
    private const TABLE = 'qa_analysis_scope_table';

    private EntityManagerInterface $em;
    private Connection $db;
    private int $tableId;
    private int $ownerId;
    private int $realRecord;
    private int $pilotRecord;
    private int $testUserRecord;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $tables = new DataTableFactory($this->em, $this->service(DataService::class));
        $this->ownerId = $this->coerceInt($this->db->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => QaBaselineFixture::QA_USER_EMAIL]));

        $tester = (new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class)))
            ->createUser('qa.analysis.tester@example.test', 'QA test participant');
        $tester->setIsTest(true);
        $this->em->flush();

        $this->realRecord = $tables->addRow(self::TABLE, ['qa_field' => 'real'], $this->ownerId);
        $this->pilotRecord = $tables->addRow(self::TABLE, ['qa_field' => 'pilot'], $this->ownerId);
        $this->testUserRecord = $tables->addRow(self::TABLE, ['qa_field' => 'tester'], (int) $tester->getId());
        $this->tableId = $this->coerceInt($this->db->fetchOne('SELECT id FROM data_tables WHERE name = :name', ['name' => self::TABLE]));
    }

    public function testAnExclusionNeedsAReasonWritesARevisionAndKeepsTheRecordForItsOwner(): void
    {
        $admin = $this->loginAsQaAdmin();
        $before = $this->versionOf($this->pilotRecord);

        // No reason, no exclusion.
        $this->assertEnvelopeError($this->jsonRequest('POST', $this->excludeUrl(), [], $admin), 400);
        $this->assertEnvelopeError($this->jsonRequest('POST', $this->excludeUrl(), ['reason' => '   '], $admin), 400);
        self::assertSame($before, $this->versionOf($this->pilotRecord), 'A refused exclusion writes nothing.');

        $result = $this->assertEnvelopeSuccess($this->jsonRequest('POST', $this->excludeUrl(), ['reason' => 'pilot run'], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/data/record_exclusion');
        self::assertTrue($result['excluded']);
        self::assertSame('pilot run', $result['excluded_reason']);
        self::assertNotNull($result['excluded_at']);
        self::assertSame($before + 1, $result['version'], 'The exclusion is a new version of the record.');

        // The record revision names the operation and the reason.
        $revision = $this->db->fetchAssociative(
            "SELECT op.lookup_code AS operation, r.label FROM revisions r JOIN lookups op ON op.id = r.id_operations WHERE r.id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND r.item_id = :id AND r.version = :v",
            ['id' => $this->pilotRecord, 'v' => $before + 1],
        );
        self::assertIsArray($revision);
        self::assertSame('exclude', $revision['operation']);
        self::assertStringContainsString('pilot run', $this->coerceString($revision['label']));

        // Excluding it twice is a conflict, not a second revision.
        $again = $this->jsonRequest('POST', $this->excludeUrl(), ['reason' => 'again'], $admin);
        $this->assertEnvelopeError($again, 409);
        self::assertSame('already_excluded', $this->asArray($again['data'] ?? null)['code'] ?? null);
        self::assertSame($this->publicIdOfRecord($this->pilotRecord), $this->asArray($again['data'] ?? null)['record_id'] ?? null);
        self::assertSame($before + 1, $this->versionOf($this->pilotRecord));

        // The owner still sees the record (the page and the person's own entries do not read through an analysis).
        $own = $this->service(DataReadService::class)->getData($this->tableId, '', true, $this->ownerId, false, true, 1);
        self::assertContains($this->pilotRecord, $this->recordIds($this->rowsOf($own)), 'An excluded record stays visible to its owner.');
    }

    public function testTheDataBrowserAndTheExportLeaveAnExcludedRecordOutUnlessAskedAndInclusionReversesIt(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', $this->excludeUrl(), ['reason' => 'pilot run'], $admin));

        // Left out by default ...
        self::assertSame([$this->realRecord], $this->browse($admin, ''));
        self::assertSame([$this->realRecord], $this->export($admin, ''));
        // ... shown when asked for, with the marks of the record.
        $withExcluded = $this->browseRows($admin, '&include_excluded=1');
        self::assertEqualsCanonicalizing([$this->realRecord, $this->pilotRecord], $this->recordIds($withExcluded));
        $pilot = $this->rowOf($withExcluded, $this->pilotRecord);
        self::assertNotEmpty($pilot['_excluded_at'], 'The row carries the time of the exclusion.');
        self::assertSame('pilot run', $pilot['_excluded_reason']);
        $real = $this->rowOf($withExcluded, $this->realRecord);
        self::assertEmpty($real['_excluded_at'] ?? null);
        self::assertEqualsCanonicalizing([$this->realRecord, $this->pilotRecord], $this->export($admin, '&include_excluded=1'));

        // Including the record again reverses it, and is a version of its own.
        $version = $this->versionOf($this->pilotRecord);
        $included = $this->assertEnvelopeSuccess($this->jsonRequest('POST', $this->includeUrl(), null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/data/record_exclusion');
        self::assertFalse($included['excluded']);
        self::assertNull($included['excluded_at']);
        self::assertSame($version + 1, $included['version']);
        self::assertEqualsCanonicalizing([$this->realRecord, $this->pilotRecord], $this->browse($admin, ''));

        $notExcluded = $this->jsonRequest('POST', $this->includeUrl(), null, $admin);
        $this->assertEnvelopeError($notExcluded, 409);
        self::assertSame('not_excluded', $this->asArray($notExcluded['data'] ?? null)['code'] ?? null);
    }

    public function testTheRecordsOfATestUserAreLeftOutByDefaultAndShownOnRequest(): void
    {
        $admin = $this->loginAsQaAdmin();

        self::assertEqualsCanonicalizing([$this->realRecord, $this->pilotRecord], $this->browse($admin, ''), 'A test participant is not part of the analysis by default.');
        self::assertEqualsCanonicalizing([$this->realRecord, $this->pilotRecord], $this->export($admin, ''));

        $rows = $this->browseRows($admin, '&include_test=1');
        self::assertEqualsCanonicalizing([$this->realRecord, $this->pilotRecord, $this->testUserRecord], $this->recordIds($rows));
        self::assertEquals(1, $this->rowOf($rows, $this->testUserRecord)['_is_test'], 'The row of a test participant is marked.');
        self::assertEquals(0, $this->rowOf($rows, $this->realRecord)['_is_test']);
        self::assertEqualsCanonicalizing([$this->realRecord, $this->pilotRecord, $this->testUserRecord], $this->export($admin, '&include_test=1'));
    }

    public function testTheBulkExportFollowsTheSameSwitches(): void
    {
        $admin = $this->loginAsQaAdmin();

        $default = $this->bulkExportJson($admin, []);
        $withTest = $this->bulkExportJson($admin, ['include_test' => true]);

        self::assertCount(2, $default, 'The bulk export leaves the test participant out by default.');
        self::assertCount(3, $withTest, 'And shows the records of test participants on request.');
    }

    // -- helpers ----------------------------------------------------------------

    private function excludeUrl(): string
    {
        return self::API . "/admin/data/tables/{$this->tableId}/records/{$this->pilotRecord}/exclude";
    }

    private function includeUrl(): string
    {
        return self::API . "/admin/data/tables/{$this->tableId}/records/{$this->pilotRecord}/include";
    }

    private function versionOf(int $recordId): int
    {
        return $this->coerceInt($this->db->fetchOne('SELECT version FROM data_rows WHERE id = :id', ['id' => $recordId]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function browseRows(string $token, string $query): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/data?table_name=' . self::TABLE . $query, null, $token));

        return $this->rowsOf($data['rows'] ?? null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsOf(mixed $rows): array
    {
        return array_map(fn (mixed $row): array => $this->asArray($row), $this->asList($rows));
    }

    /**
     * @return list<int> the record ids the data browser shows
     */
    private function browse(string $token, string $query): array
    {
        return $this->recordIds($this->browseRows($token, $query));
    }

    /**
     * @return list<int> the record ids a JSON export holds
     */
    private function export(string $token, string $query): array
    {
        $this->client->request('GET', self::API . '/admin/data/tables/' . self::TABLE . '/export?format=json' . $query, [], [], $this->authHeaders($token));
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());

        return $this->recordIds($this->rowsOf(json_decode((string) $response->getContent(), true)));
    }

    /**
     * @param array<string, mixed> $body
     * @return list<mixed>
     */
    private function bulkExportJson(string $token, array $body): array
    {
        $this->client->request('POST', self::API . '/admin/data/tables/bulk-export', [], [], $this->authHeaders($token), (string) json_encode([
            'table_names' => [self::TABLE],
            'format' => 'json',
        ] + $body));
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode());

        $path = (string) tempnam(sys_get_temp_dir(), 'qa_bulk_');
        file_put_contents($path, $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse ? file_get_contents($response->getFile()->getPathname()) : (string) $response->getContent());
        try {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path) === true, 'The bulk export is a zip.');
            $entry = $zip->getNameIndex(0);
            self::assertIsString($entry);
            $decoded = json_decode((string) $zip->getFromName($entry), true);
            $zip->close();
        } finally {
            @unlink($path);
        }
        self::assertIsArray($decoded);

        return array_values($decoded);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function recordIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = $row['record_id'] ?? $row['id'] ?? $row['recordId'] ?? null;
            self::assertTrue(is_int($id) || (is_string($id) && ctype_digit($id)), 'A row names its record: ' . json_encode(array_keys($row)));
            $ids[] = (int) $id;
        }
        sort($ids);

        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function rowOf(array $rows, int $recordId): array
    {
        foreach ($rows as $row) {
            if ($this->coerceInt($row['record_id'] ?? $row['id'] ?? $row['recordId'] ?? 0) === $recordId) {
                return $row;
            }
        }
        self::fail("Record {$recordId} is not among the rows.");
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\Group;

/**
 * A first save that loses the live-name race still writes into the winner's table (F652).
 *
 * Connection B commits for real (outside DAMA); setUp purges leftovers after the previous
 * test's DAMA transaction has rolled back.
 */
#[Group('integration')]
final class DataTableCreationRaceTest extends QaKernelTestCase
{
    private const TABLE = 'qa_dbf_race';

    private Connection $committed;
    private int $winnerTableId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $source = $this->em->getConnection()->getParams();
        $this->committed = DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => $this->asString($source['host'] ?? '127.0.0.1'),
            'port' => $this->coerceInt($source['port'] ?? 3306),
            'user' => $this->asString($source['user'] ?? ''),
            'password' => $this->asString($source['password'] ?? ''),
            'dbname' => $this->asString($source['dbname'] ?? ''),
            'charset' => 'utf8mb4',
        ]);
        $this->purgeCommittedTable();
    }

    protected function tearDown(): void
    {
        // Do not DELETE on the committed connection here: DAMA's outer transaction on
        // connection A still holds locks until parent::tearDown rolls it back.
        $this->committed->close();
        parent::tearDown();
    }

    public function testASaveThatLosesTheRaceWritesIntoTheWinnersTable(): void
    {
        $a = $this->em->getConnection();
        $a->beginTransaction();
        $a->fetchOne('SELECT COUNT(*) FROM data_tables');

        $this->committed->executeStatement(
            'INSERT INTO data_tables (name, timestamp) VALUES (:n, UTC_TIMESTAMP())',
            ['n' => self::TABLE],
        );
        $this->winnerTableId = $this->coerceInt($this->committed->lastInsertId());
        $this->committed->executeStatement(
            'INSERT INTO data_rows (id_data_tables, timestamp, id_users, version, public_id) VALUES (:t, UTC_TIMESTAMP(), NULL, 1, :p)',
            ['t' => $this->winnerTableId, 'p' => PublicId::generate()],
        );

        $recordId = $this->service(DataService::class)->saveData(
            self::TABLE,
            [
                'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED,
                'qa_field' => 'from-loser',
            ],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            null,
            false,
        );
        self::assertGreaterThan(0, $recordId);
        $a->commit();

        self::assertSame(
            1,
            $this->coerceInt($this->committed->fetchOne(
                'SELECT COUNT(*) FROM data_tables WHERE name_live = :n',
                ['n' => self::TABLE],
            )),
        );

        self::assertSame(
            2,
            $this->coerceInt($a->fetchOne(
                'SELECT COUNT(*) FROM data_rows WHERE id_data_tables = :t AND deleted_at IS NULL FOR SHARE',
                ['t' => $this->winnerTableId],
            )),
        );

        self::assertSame(
            $this->winnerTableId,
            $this->coerceInt($a->fetchOne(
                'SELECT id_data_tables FROM data_rows WHERE id = :id',
                ['id' => $recordId],
            )),
        );
    }

    private function purgeCommittedTable(): void
    {
        $ids = $this->committed->fetchFirstColumn(
            'SELECT id FROM data_tables WHERE name = :n',
            ['n' => self::TABLE],
        );
        foreach ($ids as $id) {
            $tableId = $this->coerceInt($id);
            $this->committed->executeStatement('DELETE FROM data_rows WHERE id_data_tables = :id', ['id' => $tableId]);
            $this->committed->executeStatement('DELETE FROM data_cols WHERE id_data_tables = :id', ['id' => $tableId]);
            $this->committed->executeStatement('DELETE FROM data_tables WHERE id = :id', ['id' => $tableId]);
            $this->committed->executeStatement(
                "DELETE FROM transactions WHERE table_name = 'data_tables' AND id_table_name = :id",
                ['id' => $tableId],
            );
        }
        $this->winnerTableId = 0;
    }
}

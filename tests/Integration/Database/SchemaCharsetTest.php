<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Database;

use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * Schema fixes of task `2026-12-11-database-fixes` part 1: one collation (D269), no cascading catalogue keys (F650),
 * no stored routines (D270), and a foreign key on the record owner (rule 2.11).
 * Every table is InnoDB, and the connection makes a table without an engine clause InnoDB (D302, F685).
 */
#[Group('integration')]
final class SchemaCharsetTest extends QaKernelTestCase
{
    public function testEveryTableAndColumnUsesTheOneCollation(): void
    {
        $badTables = self::coerceInt($this->connection()->fetchOne(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() "
            . "AND table_collation <> 'utf8mb4_0900_ai_ci' AND table_name <> 'doctrine_migration_versions'"
        ));
        self::assertSame(0, $badTables, 'Every base table uses utf8mb4_0900_ai_ci.');

        $columns = array_map(
            static fn (array $row): array => array_change_key_case($row, CASE_LOWER),
            $this->connection()->fetchAllAssociative(
                "SELECT table_name, column_name, collation_name FROM information_schema.columns "
                . "WHERE table_schema = DATABASE() AND collation_name IS NOT NULL "
                . "AND collation_name <> 'utf8mb4_0900_ai_ci' AND table_name <> 'doctrine_migration_versions' "
                . 'ORDER BY table_name, column_name'
            ),
        );
        self::assertSame(
            [['table_name' => 'texts', 'column_name' => 'text_key', 'collation_name' => 'ascii_bin']],
            $columns,
            'Only texts.text_key keeps another collation (ascii_bin).'
        );
    }

    public function testNoCatalogueKeyCascades(): void
    {
        $rows = array_map(
            static fn (array $row): array => array_change_key_case($row, CASE_LOWER),
            $this->connection()->fetchAllAssociative(
                'SELECT k.table_name, k.column_name, k.referenced_table_name '
                . 'FROM information_schema.key_column_usage k '
                . 'JOIN information_schema.referential_constraints r '
                . 'ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name '
                . 'WHERE k.table_schema = DATABASE() '
                . "AND k.referenced_table_name IN ('languages', 'lookups') AND r.delete_rule = 'CASCADE' "
                . 'ORDER BY 1, 2'
            ),
        );
        self::assertSame(
            [['table_name' => 'role_data_access', 'column_name' => 'id_resource_types', 'referenced_table_name' => 'lookups']],
            $rows,
            'Only role_data_access.id_resource_types may cascade to a catalogue lookup.'
        );
    }

    public function testRecordOwnerHasAKey(): void
    {
        $row = array_change_key_case(
            $this->connection()->fetchAssociative(
                "SELECT delete_rule, referenced_table_name FROM information_schema.referential_constraints "
                . "WHERE constraint_schema = DATABASE() AND constraint_name = 'fk_data_rows_id_users'"
            ) ?: [],
            CASE_LOWER,
        );
        self::assertNotSame([], $row);
        // MySQL stores RESTRICT as NO ACTION in information_schema for InnoDB.
        self::assertContains($row['delete_rule'], ['RESTRICT', 'NO ACTION']);
        self::assertSame('users', $row['referenced_table_name']);
    }

    public function testEveryTableIsInnoDb(): void
    {
        $tables = $this->connection()->fetchFirstColumn(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() "
            . "AND table_type = 'BASE TABLE' AND engine <> 'InnoDB' ORDER BY table_name"
        );
        self::assertSame([], $tables, 'Every table is InnoDB (D302, F685): MyISAM drops foreign keys without a word.');
    }

    public function testTheConnectionCreatesInnoDbTablesOnAnyServer(): void
    {
        // The connection's init command sets it (doctrine.yaml, D302), whatever the server's default is.
        self::assertSame('InnoDB', $this->connection()->fetchOne('SELECT @@SESSION.default_storage_engine'));
    }

    public function testNoStoredRoutines(): void
    {
        $count = self::coerceInt($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE()'
        ));
        self::assertSame(0, $count, 'No stored procedure or function remains.');
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}

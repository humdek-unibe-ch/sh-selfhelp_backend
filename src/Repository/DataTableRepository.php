<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\DataTable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Plain queries on the data table entity. The reads of the generic data store
 * (rows by a filter fragment, a user and a language) run through the data query
 * engine and live in {@see \App\Service\CMS\LegacyDataTableReader}: a repository
 * calls no service (rule 1.4b).
 *
 * @extends ServiceEntityRepository<DataTable>
 */
class DataTableRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DataTable::class);
    }

    /**
     * Get data table id by name
     *
     * @param string $name Data table name
     * @return int Data table id
     */
    public function getDataTableIdByName(string $name): int
    {
        $dataTable = $this->findOneBy(['name' => $name]);
        assert($dataTable !== null);
        $id = $dataTable->getId();
        assert($id !== null);

        return $id;
    }

    /**
     * Insert a live data table when no live one of the name exists; on a duplicate `name_live` return the winner's id.
     *
     * Uses `ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)` so a concurrent first save under REPEATABLE READ still
     * learns the winner's id without a SELECT that would miss the other session's commit (F652).
     *
     * @return array{id: int, created: bool}
     */
    public function insertLiveIfAbsent(string $name, ?string $displayName): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $affected = $conn->executeStatement(
            'INSERT INTO data_tables (name, display_name, timestamp) VALUES (:name, :display, UTC_TIMESTAMP()) '
            . 'ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
            [
                'name' => $name,
                'display' => $displayName,
            ],
            [
                'name' => ParameterType::STRING,
                'display' => $displayName === null ? ParameterType::NULL : ParameterType::STRING,
            ]
        );
        // Capture before any later statement: DBAL 4 throws NoIdentityValue once another
        // query has run. Still do not trust this id alone on a shared (DAMA) connection.
        $insertId = null;
        if ($affected === 1) {
            try {
                $rawInsertId = $conn->lastInsertId();
                $insertId = is_numeric($rawInsertId) ? (int) $rawInsertId : null;
            } catch (\Doctrine\DBAL\Exception) {
                $insertId = null;
            }
        }
        // name_live is the source of truth for the live row (F652).
        $rawId = $conn->fetchOne(
            'SELECT id FROM data_tables WHERE name_live = :name FOR SHARE',
            ['name' => $name],
            ['name' => ParameterType::STRING],
        );
        $id = is_numeric($rawId) ? (int) $rawId : 0;
        if ($id === 0) {
            throw new \RuntimeException(sprintf('No data table id for "%s"', $name));
        }

        return ['id' => $id, 'created' => $insertId !== null && $insertId === $id];
    }
}

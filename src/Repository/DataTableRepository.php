<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\DataTable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
}

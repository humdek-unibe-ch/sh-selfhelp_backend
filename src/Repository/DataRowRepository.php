<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DataRow;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DataRow>
 */
class DataRowRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DataRow::class);
    }

    /**
     * The internal id of a record named by its public id, or null when none exists.
     */
    public function findIdByPublicId(string $publicId): ?int
    {
        $id = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM data_rows WHERE public_id = :id',
            ['id' => $publicId],
        );

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * The public id of a record named by its internal id, or null when none exists.
     */
    public function findPublicIdById(int $id): ?string
    {
        $publicId = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT public_id FROM data_rows WHERE id = :id',
            ['id' => $id],
        );

        return is_string($publicId) && $publicId !== '' ? $publicId : null;
    }
}

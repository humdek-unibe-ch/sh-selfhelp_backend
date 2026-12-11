<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Field;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Queries on the field catalogue (`fields`): which fields declare where the texts of a structured property are.
 *
 * @extends ServiceEntityRepository<Field>
 */
class FieldRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Field::class);
    }

    /**
     * The `text_keys` declaration of every field that has one (`fields.config.text_keys`), as stored.
     *
     * @return array<string, mixed> field name => the decoded `text_keys` value
     */
    public function fetchTextKeyDeclarations(): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT name, JSON_EXTRACT(config, '$.text_keys') AS text_keys FROM fields"
            . " WHERE JSON_CONTAINS_PATH(config, 'one', '$.text_keys')"
        );

        $declarations = [];
        foreach ($rows as $row) {
            $decoded = is_string($row['text_keys'] ?? null) ? json_decode($row['text_keys'], true) : null;
            if (is_string($row['name'] ?? null) && $decoded !== null) {
                $declarations[$row['name']] = $decoded;
            }
        }

        return $declarations;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\PageKind;
use App\Entity\PageType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PageType>
 */
class PageTypeRepository extends ServiceEntityRepository
{
    /** @var array<string, list<int>> */
    private array $idsByKind = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PageType::class);
    }

    /**
     * Ids of page types with the given kind. Memoized per request.
     *
     * @return list<int>
     */
    public function findIdsByKind(PageKind $kind): array
    {
        $key = $kind->value;
        if (isset($this->idsByKind[$key])) {
            return $this->idsByKind[$key];
        }

        /** @var list<array{id: int}> $rows */
        $rows = $this->createQueryBuilder('pt')
            ->select('pt.id')
            ->andWhere('pt.kind = :kind')
            ->setParameter('kind', $kind)
            ->getQuery()
            ->getArrayResult();

        return $this->idsByKind[$key] = array_map(static fn (array $row): int => $row['id'], $rows);
    }

    /**
     * Ids of page types that may appear in a public menu (every kind except settings).
     *
     * @return list<int>
     */
    public function findPublicNavigableIds(): array
    {
        return [
            ...$this->findIdsByKind(PageKind::Content),
            ...$this->findIdsByKind(PageKind::System),
        ];
    }
}

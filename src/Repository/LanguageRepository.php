<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\Language;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Language>
 */
class LanguageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Language::class);
    }

    /**
     * Find all languages (every language is one a text is written in; ids start at 1).
     * 
     * @return Language[]
     */
    public function findAllLanguages(): array
    {
        /** @var list<Language> $result */
        $result = $this->createQueryBuilder('l')
            ->orderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Lowest language id, 0 when there is no language.
     */
    public function findLowestLanguageId(): int
    {
        $id = $this->createQueryBuilder('l')
            ->select('MIN(l.id)')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $id;
    }
}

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
     * Every language row, marked included, ordered by id.
     *
     * @return list<Language>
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
     * Live languages only (`deleted_at` is null), ordered by id.
     *
     * @return list<Language>
     */
    public function findLiveLanguages(): array
    {
        /** @var list<Language> $result */
        $result = $this->createQueryBuilder('l')
            ->andWhere('l.deletedAt IS NULL')
            ->orderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Languages marked deleted only, ordered by id.
     *
     * @return list<Language>
     */
    public function findMarkedLanguages(): array
    {
        /** @var list<Language> $result */
        $result = $this->createQueryBuilder('l')
            ->andWhere('l.deletedAt IS NOT NULL')
            ->orderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * One live language by id, or null when missing or marked.
     */
    public function findLive(int $id): ?Language
    {
        /** @var Language|null $language */
        $language = $this->createQueryBuilder('l')
            ->andWhere('l.id = :id')
            ->andWhere('l.deletedAt IS NULL')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();

        return $language;
    }

    /**
     * One live language by locale, or null when missing or marked.
     */
    public function findLiveByLocale(string $locale): ?Language
    {
        /** @var Language|null $language */
        $language = $this->createQueryBuilder('l')
            ->andWhere('l.locale = :locale')
            ->andWhere('l.deletedAt IS NULL')
            ->setParameter('locale', $locale)
            ->getQuery()
            ->getOneOrNullResult();

        return $language;
    }

    /**
     * Ids of every live language, ascending.
     *
     * @return list<int>
     */
    public function findLiveIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->createQueryBuilder('l')
            ->select('l.id')
            ->andWhere('l.deletedAt IS NULL')
            ->orderBy('l.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $id): int => (int) $id, $ids);
    }

    /**
     * Lowest live language id, 0 when there is no live language.
     */
    public function findLowestLiveLanguageId(): int
    {
        $id = $this->createQueryBuilder('l')
            ->select('MIN(l.id)')
            ->andWhere('l.deletedAt IS NULL')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $id;
    }
}

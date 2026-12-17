<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FirebaseApp;
use App\Util\DeletedFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FirebaseApp>
 */
class FirebaseAppRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FirebaseApp::class);
    }

    /**
     * Live Firebase apps, ordered by id.
     *
     * @return list<FirebaseApp>
     */
    public function findLive(): array
    {
        $qb = $this->createQueryBuilder('f')->orderBy('f.id', 'ASC');
        DeletedFilter::Exclude->applyTo($qb, 'f');

        /** @var list<FirebaseApp> $apps */
        $apps = $qb->getQuery()->getResult();

        return $apps;
    }

    public function findLiveById(int $id): ?FirebaseApp
    {
        $qb = $this->createQueryBuilder('f')
            ->andWhere('f.id = :id')
            ->setParameter('id', $id);
        DeletedFilter::Exclude->applyTo($qb, 'f');

        /** @var FirebaseApp|null $app */
        $app = $qb->getQuery()->getOneOrNullResult();

        return $app;
    }

    public function findMarkedById(int $id): ?FirebaseApp
    {
        $qb = $this->createQueryBuilder('f')
            ->andWhere('f.id = :id')
            ->setParameter('id', $id);
        DeletedFilter::Only->applyTo($qb, 'f');

        /** @var FirebaseApp|null $app */
        $app = $qb->getQuery()->getOneOrNullResult();

        return $app;
    }

    public function findById(int $id): ?FirebaseApp
    {
        /** @var FirebaseApp|null $app */
        $app = $this->find($id);

        return $app;
    }

    /**
     * The live row with this app id, or null. A marked row keeps its app id and does not hold it.
     */
    public function findLiveByAppId(string $appId): ?FirebaseApp
    {
        $qb = $this->createQueryBuilder('f')
            ->andWhere('f.appId = :appId')
            ->setParameter('appId', $appId);
        DeletedFilter::Exclude->applyTo($qb, 'f');

        /** @var FirebaseApp|null $app */
        $app = $qb->getQuery()->getOneOrNullResult();

        return $app;
    }
}

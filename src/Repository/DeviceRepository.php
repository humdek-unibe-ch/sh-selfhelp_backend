<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Device;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Device>
 */
class DeviceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Device::class);
    }

    public function findOneByToken(string $token): ?Device
    {
        /** @var Device|null $device */
        $device = $this->findOneBy(['token' => $token]);

        return $device;
    }

    /**
     * @return list<Device>
     */
    public function findByUserId(int $userId): array
    {
        /** @var list<Device> $devices */
        $devices = $this->createQueryBuilder('d')
            ->andWhere('IDENTITY(d.user) = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('d.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $devices;
    }
}

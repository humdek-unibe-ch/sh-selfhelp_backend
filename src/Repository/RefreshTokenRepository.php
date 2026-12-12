<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\RefreshToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RefreshToken>
 */
class RefreshTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RefreshToken::class);
    }

    /**
     * Remove expired refresh-token rows for one user (F653: cleanup on issue, no recurring job).
     *
     * @return int how many rows were deleted
     */
    public function deleteExpiredForUser(int $userId, \DateTimeInterface $now): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM refresh_tokens WHERE id_users = :user AND expires_at < :now',
            [
                'user' => $userId,
                'now' => $now->format('Y-m-d H:i:s'),
            ],
            [
                'user' => ParameterType::INTEGER,
                'now' => ParameterType::STRING,
            ]
        );
    }
}

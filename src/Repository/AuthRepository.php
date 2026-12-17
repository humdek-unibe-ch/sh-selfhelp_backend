<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use Doctrine\DBAL\Connection;
use App\Repository\User2faCodeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Exception;

class AuthRepository
{
    private Connection $connection;
    private User2faCodeRepository $user2faCodeRepository;
    private EntityManagerInterface $entityManager;


    public function __construct(
        Connection $connection,
        User2faCodeRepository $user2faCodeRepository,
        EntityManagerInterface $entityManager
    ) {
        $this->connection = $connection;
        $this->user2faCodeRepository = $user2faCodeRepository;
        $this->entityManager = $entityManager;
    }

    /**
     * Checks if 2FA is required for a given user.
     *
     * @param int $userId
     * @return bool
     * @throws \Doctrine\DBAL\Exception
     */
    public function is2faRequired(int $userId): bool
    {
        $sql = "SELECT SUM(g.requires_2fa) AS requires_2fa
                FROM users u
                INNER JOIN rel_groups_users ug ON (ug.id_users = u.id)
                INNER JOIN `groups` g ON (ug.id_groups = g.id AND g.deleted_at IS NULL)
                WHERE u.id = :user_id";
        $result = $this->connection->fetchAssociative($sql, ['user_id' => $userId]);
        return $result && $result['requires_2fa'] > 0;
    }

    /**
     * Generates and stores a 2FA code for the user.
     *
     * @param int $userId
     * @return \App\Entity\Users2faCode
     * @throws \Doctrine\DBAL\Exception
     * @throws Exception // For random_int
     */
    public function generateAndStore2faCode(int $userId, \DateTimeImmutable $now, string $challenge): \App\Entity\Users2faCode
    {
        $code = random_int(100000, 999999);
        $expiresAt = $now->modify('+10 minutes');

        return $this->user2faCodeRepository->insert($userId, (string) $code, $expiresAt, $now, $challenge);
    }

    public function verify2faChallenge(string $challenge, string $code, \DateTimeImmutable $now): ?\App\Entity\User
    {
        $row = $this->user2faCodeRepository->findByChallenge($challenge);
        if (!$row instanceof \App\Entity\Users2faCode) {
            return null;
        }

        $user = $row->getUser();
        if (!$user instanceof \App\Entity\User) {
            return null;
        }

        if ($row->isIsUsed() || $row->getExpiresAt() <= $now || $row->getCode() !== $code) {
            return null;
        }

        $row->setIsUsed(true);
        $user->setLastLogin($now);
        $this->entityManager->flush();

        return $user;
    }

    public function find2faByChallenge(string $challenge): ?\App\Entity\Users2faCode
    {
        return $this->user2faCodeRepository->findByChallenge($challenge);
    }
}

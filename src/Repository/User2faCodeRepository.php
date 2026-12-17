<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\User;
use App\Entity\Users2faCode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use App\Repository\UserRepository;
use DateTimeInterface;

/**
 * @extends ServiceEntityRepository<Users2faCode>
 */
class User2faCodeRepository extends ServiceEntityRepository
{
    private UserRepository $userRepository;

    public function __construct(ManagerRegistry $registry, UserRepository $userRepository)
    {
        parent::__construct($registry, Users2faCode::class);
        $this->userRepository = $userRepository;
    }

    /**
     * Inserts a new 2FA code for a user.
     */
    public function insert(int $userId, string $code, DateTimeInterface $expiresAt, \DateTimeImmutable $now, string $challenge): Users2faCode
    {
        $user = $this->userRepository->find($userId);
        if (!$user) {
            throw new \RuntimeException('Cannot store a two-factor code for an unknown user.');
        }

        $user2faCode = new Users2faCode($now, $challenge);
        $user2faCode->setUser($user);
        $user2faCode->setCode($code);
        $user2faCode->setCreatedAt($now);
        $user2faCode->setExpiresAt($expiresAt);
        $user2faCode->setIsUsed(false);

        $this->getEntityManager()->persist($user2faCode);
        $this->getEntityManager()->flush();

        return $user2faCode;
    }

    public function findByChallenge(string $challenge): ?Users2faCode
    {
        return $this->findOneBy(['challenge' => $challenge]);
    }

    /**
     * Finds a valid (non-expired, not used) 2FA code for a given user and code string.
     */
    public function findValidCodeForUser(User $user, string $code, \DateTimeImmutable $now): ?Users2faCode
    {
        /** @var Users2faCode|null $result */
        $result = $this->createQueryBuilder('u2c')
            ->andWhere('u2c.user = :user')
            ->andWhere('u2c.code = :code')
            ->andWhere('u2c.expiresAt > :now')
            ->andWhere('u2c.isUsed = :isUsed')
            ->setParameter('user', $user)
            ->setParameter('code', $code)
            ->setParameter('now', $now, 'datetime_immutable')
            ->setParameter('isUsed', false)
            ->getQuery()
            ->getOneOrNullResult();

        return $result;
    }
}

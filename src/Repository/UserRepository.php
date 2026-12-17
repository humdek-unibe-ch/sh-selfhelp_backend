<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Find one user by email
     *
     * @param string $email
     * @return User|null
     */
    public function findOneByEmail(string $email): ?User
    {
        return $this->findOneBy(['email' => $email]);
    }

    public function findOneByTokenHash(string $sha256): ?User
    {
        return $this->findOneBy(['token' => $sha256]);
    }

    public function findOneByPasswordResetTokenHash(string $sha256): ?User
    {
        return $this->findOneBy(['password_reset_token' => $sha256]);
    }

    public function findIdByPublicId(string $publicId): ?int
    {
        $id = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM users WHERE public_id = :id',
            ['id' => $publicId],
        );

        return is_numeric($id) ? (int) $id : null;
    }

    public function findPublicIdById(int $id): ?string
    {
        $publicId = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT public_id FROM users WHERE id = :id',
            ['id' => $id],
        );

        return is_string($publicId) && $publicId !== '' ? $publicId : null;
    }

    /**
     * Find one user by username
     *
     * @param string $username
     * @return User|null
     */
    public function findOneByUsername(string $username): ?User
    {
        return $this->findOneBy(['user_name' => $username]);
    }

    /**
     * Create query builder for active users (active status)
     *
     * @return QueryBuilder
     */
    public function createActiveUsersQueryBuilder(): QueryBuilder
    {
        return $this->createQueryBuilder('u')
            ->where('u.id_status > 0');
    }

    /**
     * Find users with pagination and search
     *
     * @param int $page
     * @param int $pageSize
     * @param string|null $search
     * @param string|null $sort
     * @param string $sortDirection
     * @return array<string, mixed>
     */
    public function findUsersWithPagination(
        int $page = 1,
        int $pageSize = 20,
        ?string $search = null,
        ?string $sort = null,
        string $sortDirection = 'asc'
    ): array {
        $qb = $this->createActiveUsersQueryBuilder();

        // Apply search filter
        if ($search) {
            $qb->andWhere('(u.email LIKE :search OR u.name LIKE :search OR u.user_name LIKE :search)')
               ->setParameter('search', '%' . $search . '%');
        }

        // Apply sorting
        $validSortFields = ['email', 'name', 'last_login', 'blocked'];
        if ($sort && in_array($sort, $validSortFields)) {
            $qb->orderBy('u.' . $sort, $sortDirection);
        } else {
            $qb->orderBy('u.email', 'asc');
        }

        // Get total count
        $countQb = clone $qb;
        $totalCount = (int) $countQb->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();

        // Apply pagination
        $offset = ($page - 1) * $pageSize;
        $qb->setFirstResult($offset)->setMaxResults($pageSize);

        $users = $qb->getQuery()->getResult();

        return [
            'users' => $users,
            'totalCount' => (int)$totalCount,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => (int)ceil($totalCount / $pageSize)
        ];
    }

    /**
     * Find users by group
     *
     * @param int $groupId
     * @return User[]
     */
    public function findByGroup(int $groupId): array
    {
        /** @var list<User> $result */
        $result = $this->createQueryBuilder('u')
            ->innerJoin('u.usersGroups', 'ug')
            ->innerJoin('ug.group', 'g')
            ->where('g.id = :groupId')
            ->setParameter('groupId', $groupId)
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Find users by role
     *
     * @param int $roleId
     * @return User[]
     */
    public function findByRole(int $roleId): array
    {
        /** @var list<User> $result */
        $result = $this->createQueryBuilder('u')
            ->innerJoin('u.roles', 'r')
            ->where('r.id = :roleId')
            ->setParameter('roleId', $roleId)
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Count active users
     *
     * @return int
     */
    public function countActiveUsers(): int
    {
        return (int) $this->createActiveUsersQueryBuilder()
            ->select('COUNT(u.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Find users with validation codes
     *
     * @param bool $consumed
     * @return User[]
     */
    public function findUsersWithValidationCodes(bool $consumed = false): array
    {
        $qb = $this->createQueryBuilder('u')
            ->innerJoin('u.validationCodes', 'vc');

        if ($consumed) {
            $qb->where('vc.consumed IS NOT NULL');
        } else {
            $qb->where('vc.consumed IS NULL');
        }

        /** @var list<User> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Get user's language ID
     *
     * @param int $userId
     * @return int|null
     */
    public function getUserLanguageId(int $userId): ?int
    {
        $user = $this->find($userId);
        return $user ? $user->getIdLanguages() : null;
    }

    /**
     * Get user's last login date
     *
     * @param int $userId
     * @return string|null
     */
    public function getUserLastLoginDate(int $userId): ?string
    {
        $user = $this->find($userId);
        if (!$user || !$user->getLastLogin()) {
            return null;
        }

        return $user->getLastLogin()->format('Y-m-d');
    }


    /**
     * Get all user's group ids
     *
     * @return list<int>
     */
    public function getUserGroupIds(int $userId): array
    {
        /** @var list<array{id: int|string}> $results */
        $results = $this->createQueryBuilder('u')
            ->select('g.id')
            ->innerJoin('u.usersGroups', 'ug')
            ->innerJoin('ug.group', 'g')
            ->where('u.id = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getScalarResult();

        return array_map('intval', array_column($results, 'id'));
    }

    /**
     * Get all user's group names
     *
     * @param int $userId
     * @return list<string>
     */
    public function getUserGroupNames(int $userId): array
    {
        /** @var list<array{name: string}> $results */
        $results = $this->createQueryBuilder('u')
            ->select('g.name')
            ->innerJoin('u.usersGroups', 'ug')
            ->innerJoin('ug.group', 'g')
            ->where('u.id = :userId')
            ->orderBy('g.id', 'ASC')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getScalarResult();

        return array_column($results, 'name');
    }

    /**
     * @param list<string> $groupNames
     * @return int[]
     *   Active (not blocked) user ids that belong to one of the given group names.
     */
    public function findIdsByGroupNames(array $groupNames): array
    {
        if ($groupNames === []) {
            return [];
        }

        /** @var list<array{id: int|string}> $results */
        $results = $this->createQueryBuilder('u')
            ->select('DISTINCT u.id AS id')
            ->innerJoin('u.usersGroups', 'ug')
            ->innerJoin('ug.group', 'g')
            ->andWhere('g.name IN (:groupNames)')
            ->andWhere('u.blocked = :blocked')
            ->setParameter('groupNames', $groupNames)
            ->setParameter('blocked', false)
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getScalarResult();

        return array_map(static fn(array $row): int => (int) $row['id'], $results);
    }

    /**
     * Resolve a user id from an active validation code.
     *
     * @param string $code
     *   The validation code submitted through overwrite variables.
     *
     * @return int|null
     *   The matching user id, or `null` when no active code exists.
     */
    public function findIdByValidationCode(string $code): ?int
    {
        /** @var array{id: int|string}|null $result */
        $result = $this->createQueryBuilder('u')
            ->select('u.id AS id')
            ->innerJoin('u.validationCodes', 'vc')
            ->andWhere('vc.code = :code')
            ->andWhere('vc.consumed IS NULL')
            ->setParameter('code', $code)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result ? (int) $result['id'] : null;
    }
}

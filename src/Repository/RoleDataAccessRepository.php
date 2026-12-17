<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\DataTable;
use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\Page;
use App\Entity\Role;
use App\Entity\RoleDataAccess;
use App\Entity\User;
use App\Entity\UsersGroup;
use App\Util\DeletedFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Role Data Access Repository
 *
 * Handles database operations for role-based data access permissions
 * Provides methods for permission checking and management
 *
 * @extends ServiceEntityRepository<RoleDataAccess>
 */
class RoleDataAccessRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoleDataAccess::class);
    }



    /**
     * Get permissions for a specific resource
     */
    public function getUserPermissionsForResource(int $userId, int $resourceTypeId, int $resourceId): ?int
    {
        // Get all role data access records for the specific resource
        $qb = $this->createQueryBuilder('rda')
            ->select('rda.crudPermissions')
            ->innerJoin('rda.role', 'r', 'WITH', 'r.deletedAt IS NULL')
            ->innerJoin('r.users', 'u')
            ->where('u.id = :userId')
            ->andWhere('rda.idResourceTypes = :resourceTypeId')
            ->andWhere('rda.resourceId = :resourceId')
            ->setParameter('userId', $userId)
            ->setParameter('resourceTypeId', $resourceTypeId)
            ->setParameter('resourceId', $resourceId);

        /** @var list<array{crudPermissions: int}> $results */
        $results = $qb->getQuery()->getResult();

        // Aggregate permissions using bitwise OR
        $unifiedPermissions = 0;
        foreach ($results as $result) {
            $unifiedPermissions |= $result['crudPermissions'];
        }

        return $results ? $unifiedPermissions : null;
    }

    /**
     * Get all permissions for a role
     *
     * @return list<RoleDataAccess>
     */
    public function getRolePermissions(int $roleId): array
    {
        /** @var list<RoleDataAccess> $result */
        $result = $this->createQueryBuilder('rda')
            ->leftJoin('rda.resourceType', 'rt')
            ->addSelect('rt')
            ->where('rda.idRoles = :roleId')
            ->setParameter('roleId', $roleId)
            ->orderBy('rda.idResourceTypes', 'ASC')
            ->addOrderBy('rda.resourceId', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * Find permission by role, resource type, and resource ID
     */
    public function findPermission(int $roleId, int $resourceTypeId, int $resourceId): ?RoleDataAccess
    {
        /** @var RoleDataAccess|null $result */
        $result = $this->createQueryBuilder('rda')
            ->where('rda.idRoles = :roleId')
            ->andWhere('rda.idResourceTypes = :resourceTypeId')
            ->andWhere('rda.resourceId = :resourceId')
            ->setParameter('roleId', $roleId)
            ->setParameter('resourceTypeId', $resourceTypeId)
            ->setParameter('resourceId', $resourceId)
            ->getQuery()
            ->getOneOrNullResult();

        return $result;
    }

    /**
     * The roles whose grant on one resource holds every bit of `$permission`
     * (for example {@see \App\Service\Security\DataAccessSecurityService::PERMISSION_UPDATE}).
     *
     * @return list<int>
     */
    public function findRoleIdsWithPermission(int $resourceTypeId, int $resourceId, int $permission): array
    {
        /** @var list<array{idRoles: int|string, crudPermissions: int|string}> $rows */
        $rows = $this->createQueryBuilder('rda')
            ->select('rda.idRoles', 'rda.crudPermissions')
            ->where('rda.idResourceTypes = :resourceTypeId')
            ->andWhere('rda.resourceId = :resourceId')
            ->setParameter('resourceTypeId', $resourceTypeId)
            ->setParameter('resourceId', $resourceId)
            ->getQuery()
            ->getArrayResult();

        $roleIds = [];
        foreach ($rows as $row) {
            if (((int) $row['crudPermissions'] & $permission) === $permission) {
                $roleIds[] = (int) $row['idRoles'];
            }
        }

        return $roleIds;
    }

    /**
     * Get all roles with their data access permissions
     *
     * @return list<array<string, mixed>>
     */
    public function getAllRolesWithPermissions(): array
    {
        $em = $this->getEntityManager();

        // Use QueryBuilder to query roles with their data access permissions
        $qb = $em->createQueryBuilder()
            ->select([
                'r.id as role_id',
                'r.name as role_name',
                'r.description as role_description',
                'rda.idResourceTypes',
                'rda.resourceId',
                'rda.crudPermissions',
                'rt.lookupValue as resource_type_name',
                'rda.createdAt',
                'rda.updatedAt'
            ])
            ->from(Role::class, 'r')
            ->leftJoin(RoleDataAccess::class, 'rda', 'WITH', 'rda.role = r')
            ->leftJoin(Lookup::class, 'rt', 'WITH', 'rt.id = rda.idResourceTypes AND rt.typeCode = :resourceTypes')
            ->setParameter('resourceTypes', 'resourceTypes')
            ->where('r.deletedAt IS NULL')
            ->orderBy('r.name', 'ASC')
            ->addOrderBy('rda.idResourceTypes', 'ASC')
            ->addOrderBy('rda.resourceId', 'ASC');

        /** @var list<array<string, mixed>> $results */
        $results = $qb->getQuery()->getResult();

        // Convert to the expected associative array format
        return array_map(function (array $result) {
            return [
                'role_id' => $result['role_id'],
                'role_name' => $result['role_name'],
                'role_description' => $result['role_description'],
                'id_resource_types' => $result['idResourceTypes'],
                'resource_id' => $result['resourceId'],
                'crud_permissions' => $result['crudPermissions'],
                'resource_type_name' => $result['resource_type_name'],
                'created_at' => $result['createdAt'], // Return DateTime object for timezone conversion
                'updated_at' => $result['updatedAt'], // Return DateTime object for timezone conversion
            ];
        }, $results);
    }




    /**
     * Get accessible pages for a user with permissions joined at SQL level
     * More efficient than fetching all pages and filtering in PHP
     *
     * @param int $userId User ID
     * @param int $resourceTypeId Resource type ID for pages
     * @param DeletedFilter $deleted live pages (default), the marked ones, or both; a role that is marked deleted grants nothing
     * @return list<array<string, mixed>> Array of pages with crud permissions in the expected format
     */
    public function getAccessiblePagesForUser(int $userId, int $resourceTypeId, DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        // Join pages with role_data_access - permission filtering done in service layer
        $qb = $this->createQueryBuilder('rda')
            ->select([
                'p.id as id_pages',
                'IDENTITY(p.parentPage) as id_parent_page',
                'p.keyword',
                'p.url',
                'p.is_headless as is_headless',
                'p.is_open_access as is_open_access',
                "CASE WHEN pt.kind = 'system' THEN true ELSE false END as is_system",
                "CASE WHEN pt.kind = 'settings' THEN true ELSE false END as is_settings",
                'pat.id as id_page_access_types',
                'pt.id as id_page_types',
                "COALESCE(psurf.lookupCode, 'public') as page_surface",
                'rda.crudPermissions as crud'
            ])
            ->innerJoin('rda.role', 'r', 'WITH', 'r.deletedAt IS NULL')
            ->innerJoin('r.users', 'u')
            ->innerJoin(Page::class, 'p', 'WITH', 'p.id = rda.resourceId')
            ->leftJoin('p.pageAccessType', 'pat')
            ->leftJoin('p.pageType', 'pt')
            ->leftJoin('p.pageSurface', 'psurf')
            ->where('u.id = :userId')
            ->andWhere('rda.idResourceTypes = :resourceTypeId')
            ->andWhere('rda.crudPermissions > 0')
            ->andWhere('r.deletedAt IS NULL')
            ->setParameter('userId', $userId)
            ->setParameter('resourceTypeId', $resourceTypeId)
            ->orderBy('p.id', 'ASC');
        $deleted->applyTo($qb, 'p');
        if ($deleted !== DeletedFilter::Exclude) {
            $qb->addSelect('p.deletedAt as deleted_at');
        }

        /** @var list<array<string, mixed>> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Get accessible dataTables for a user with permissions joined at SQL level
     * More efficient than fetching all dataTables and filtering in PHP
     *
     * @param int $userId User ID
     * @param int $resourceTypeId Resource type ID for dataTables
     * @param DeletedFilter $deleted live tables (default), the marked ones, or both
     * @return list<array<string, mixed>> Array of dataTables with crud permissions in the expected format
     */
    public function getAccessibleDataTablesForUser(int $userId, int $resourceTypeId, DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        // Join data_tables with role_data_access - permission filtering done in service layer
        $qb = $this->createQueryBuilder('rda')
            ->select([
                'dt.id',
                'dt.name',
                'dt.displayName',
                // Provenance FK (NULL => auto, non-null => admin-locked `manual`),
                // surfaced as `locked` to the Data browser (issue #56).
                'IDENTITY(dt.displayNameSource) as displayNameSourceId',
                'dt.timestamp as created',
                'rda.crudPermissions as crud'
            ])
            ->innerJoin('rda.role', 'r', 'WITH', 'r.deletedAt IS NULL')
            ->innerJoin('r.users', 'u')
            ->innerJoin(DataTable::class, 'dt', 'WITH', 'dt.id = rda.resourceId')
            ->where('u.id = :userId')
            ->andWhere('rda.idResourceTypes = :resourceTypeId')
            ->andWhere('rda.crudPermissions > 0')
            ->setParameter('userId', $userId)
            ->setParameter('resourceTypeId', $resourceTypeId)
            ->orderBy('dt.id', 'ASC');
        $deleted->applyTo($qb, 'dt');
        if ($deleted !== DeletedFilter::Exclude) {
            $qb->addSelect('dt.deletedAt as deleted_at');
        }

        /** @var list<array<string, mixed>> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Get all pages with full permissions for admin users
     * Admin users get access to all pages with full CRUD permissions
     *
     * @param DeletedFilter $deleted live pages (default), the marked ones, or both
     * @return list<array<string, mixed>> Array of all pages with full permissions (crud=15)
     */
    public function getAllPagesWithFullPermissions(DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        // Get all pages with full permissions for admin (no permission filtering)
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select([
                'p.id as id_pages',
                'IDENTITY(p.parentPage) as id_parent_page', // Use IDENTITY() to get foreign key value
                'p.keyword',
                'p.url',
                'p.is_headless as is_headless',
                'p.is_open_access as is_open_access',
                "CASE WHEN pt.kind = 'system' THEN true ELSE false END as is_system",
                "CASE WHEN pt.kind = 'settings' THEN true ELSE false END as is_settings",
                'IDENTITY(p.pageAccessType) as id_page_access_types',
                'IDENTITY(p.pageType) as id_page_types',
                "COALESCE(psurf.lookupCode, 'public') as page_surface",
                '15 as crud' // Full permissions for admin
            ])
            ->from(Page::class, 'p')
            ->leftJoin('p.pageType', 'pt')
            ->leftJoin('p.pageSurface', 'psurf')
            ->orderBy('p.id', 'ASC');
        $deleted->applyTo($qb, 'p');
        if ($deleted !== DeletedFilter::Exclude) {
            $qb->addSelect('p.deletedAt as deleted_at');
        }

        /** @var list<array<string, mixed>> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Get all dataTables with full permissions for admin users
     * Admin users get access to all dataTables with full CRUD permissions
     *
     * @param DeletedFilter $deleted live tables (default), the marked ones, or both
     * @return list<array<string, mixed>> Array of all dataTables with full permissions (crud=15)
     */
    public function getAllDataTablesWithFullPermissions(DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        // Get all dataTables with full permissions for admin (no permission filtering)
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select([
                'dt.id',
                'dt.name',
                'dt.displayName',
                'dt.timestamp as created',
                '15 as crud' // Full permissions for admin
            ])
            ->from(DataTable::class, 'dt')
            ->orderBy('dt.id', 'ASC');
        $deleted->applyTo($qb, 'dt');

        /** @var list<array<string, mixed>> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Resolve the group IDs a user may access (CRUD permissions > 0).
     *
     * @return list<int>
     */
    public function getAccessibleGroupIdsForUser(int $userId, int $resourceTypeId): array
    {
        $ids = $this->createQueryBuilder('rda')
            ->select('rda.resourceId')
            ->innerJoin('rda.role', 'r', 'WITH', 'r.deletedAt IS NULL')
            ->innerJoin('r.users', 'u')
            ->where('u.id = :userId')
            ->andWhere('rda.idResourceTypes = :resourceTypeId')
            ->andWhere('rda.crudPermissions > 0')
            ->setParameter('userId', $userId)
            ->setParameter('resourceTypeId', $resourceTypeId)
            ->getQuery()
            ->getSingleColumnResult();

        $groupIds = [];
        foreach ($ids as $id) {
            if (is_numeric($id)) {
                $groupIds[] = (int) $id;
            }
        }

        return $groupIds;
    }

    /**
     * Build the base "users visible in the admin list" query.
     *
     * Single source of truth for admin user visibility: the list, the CSV
     * export and the stats tiles all start here, so a tile can never count a
     * user the table would not show. Callers pass $accessibleGroupIds = null
     * for an admin (sees every user with an active status) or a list of group IDs for a
     * group-scoped admin.
     *
     * The caller is responsible for the SELECT clause.
     *
     * @param list<int>|null $accessibleGroupIds
     */
    private function createVisibleUsersQueryBuilder(?array $accessibleGroupIds, ?string $search, ?int $groupId = null, ?int $roleId = null): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->from(User::class, 'u')
            ->leftJoin('u.userType', 'ut')
            ->leftJoin('u.status', 'us')
            ->where('u.id_status > 0');

        // Group scoping: an admin passes null (no restriction); a group-scoped
        // admin is limited to users in the groups they can access.
        if ($accessibleGroupIds !== null) {
            $qb->innerJoin('u.usersGroups', 'ug')
                ->innerJoin('ug.group', 'g')
                ->andWhere('g.id IN (:groupIds)')
                ->setParameter('groupIds', $accessibleGroupIds);
        }

        // Explicit group filter (?id_groups=). Uses its own join alias so it
        // intersects with (rather than replaces) the access scoping above.
        if ($groupId !== null) {
            $qb->innerJoin('u.usersGroups', 'fug')
                ->innerJoin('fug.group', 'fg')
                ->andWhere('fg.id = :filterGroupId')
                ->setParameter('filterGroupId', $groupId);
        }

        // Explicit role filter (?id_roles=), same idea as the group filter.
        if ($roleId !== null) {
            $qb->innerJoin('u.roles', 'fr')
                ->andWhere('fr.id = :filterRoleId')
                ->setParameter('filterRoleId', $roleId);
        }

        if ($search) {
            $qb->leftJoin('u.validationCodes', 'vc')
                ->leftJoin('u.roles', 'ur');
        }

        $this->applyUserSearchFilter($qb, $search);

        return $qb;
    }

    /**
     * The one bucket derived from the `blocked` column rather than a status
     * lookup code. Shared with the service so a rename cannot desync the
     * filter from the counts.
     */
    public const STATUS_BUCKET_BLOCKED = 'blocked';

    /**
     * Apply a status bucket filter to a visible-users query.
     *
     * Buckets are mutually exclusive and `blocked` wins over any status, so a
     * blocked+invited user counts as blocked only. See
     * AdminUserReader::STATUS_BUCKETS for the contract.
     */
    private function applyUserStatusBucket(QueryBuilder $qb, string $bucket): void
    {
        if ($bucket === self::STATUS_BUCKET_BLOCKED) {
            $qb->andWhere('u.blocked = true');
            return;
        }

        $qb->andWhere('u.blocked = false')
            ->andWhere('us.lookupCode = :statusCode')
            ->setParameter('statusCode', $bucket);
    }

    /**
     * Count visible users per status bucket in a single aggregate query.
     *
     * Returns total plus one count per bucket. Because `blocked` wins over
     * status, the buckets are disjoint; they do NOT necessarily sum to total
     * (a user without a status — `users.id_status` is nullable — is in total
     * but no bucket).
     *
     * @param list<int>|null $accessibleGroupIds
     * @param list<string>   $buckets status lookup codes to count (excl. `blocked`)
     * @return array<string, int>
     */
    public function countVisibleUsersByStatusBucket(?array $accessibleGroupIds, array $buckets): array
    {
        // One grouped pass over the visible set: (blocked, status) -> count of
        // DISTINCT users. Grouping rather than conditional aggregates keeps the
        // DQL portable (DQL's CASE requires an explicit ELSE, which would make
        // COUNT/SUM over a fan-out join miscount) and lets the caller apply the
        // bucket precedence in one place below.
        $qb = $this->createVisibleUsersQueryBuilder($accessibleGroupIds, null);
        $qb->select('u.blocked AS blocked', 'us.lookupCode AS status_code', 'COUNT(DISTINCT u.id) AS n')
            ->groupBy('u.blocked')
            ->addGroupBy('us.lookupCode');

        /** @var list<array<string, mixed>> $rows */
        $rows = $qb->getQuery()->getResult();

        $counts = ['total' => 0, self::STATUS_BUCKET_BLOCKED => 0];
        foreach ($buckets as $bucket) {
            $counts[$bucket] = 0;
        }

        foreach ($rows as $row) {
            $n = is_numeric($row['n'] ?? null) ? (int) $row['n'] : 0;
            $counts['total'] += $n;

            // PRECEDENCE: blocked wins over status, so a blocked user is only
            // ever counted under `blocked`.
            if ((bool) ($row['blocked'] ?? false)) {
                $counts[self::STATUS_BUCKET_BLOCKED] += $n;
                continue;
            }

            $statusCode = $row['status_code'] ?? null;
            if (is_string($statusCode) && array_key_exists($statusCode, $counts)) {
                $counts[$statusCode] += $n;
            }
            // A user without a status counts toward `total` only — see the
            // contract on AdminUserReader::STATUS_BUCKETS.
        }

        return $counts;
    }

    /**
     * Fetch every visible user for CSV export (no pagination).
     *
     * Honours the same filters as the list so the export matches what the
     * admin sees on screen.
     *
     * @param list<int>|null $accessibleGroupIds
     * @return list<User>
     */
    public function findVisibleUsersForExport(?array $accessibleGroupIds, ?string $search, ?string $statusBucket, ?int $groupId, ?int $roleId = null): array
    {
        $idQb = $this->createVisibleUsersQueryBuilder($accessibleGroupIds, $search, $groupId, $roleId)
            ->select('DISTINCT u.id');

        if ($statusBucket !== null) {
            $this->applyUserStatusBucket($idQb, $statusBucket);
        }

        /** @var list<array{id: int|string}> $idRows */
        $idRows = $idQb->getQuery()->getScalarResult();
        $userIds = array_map(static fn(array $row): int => (int) $row['id'], $idRows);

        if (empty($userIds)) {
            return [];
        }

        /** @var list<User> $users */
        $users = $this->getEntityManager()->createQueryBuilder()
            ->select('u', 'ug', 'g', 'ur', 'us')
            ->from(User::class, 'u')
            ->leftJoin('u.usersGroups', 'ug')
            ->leftJoin('ug.group', 'g')
            ->leftJoin('u.roles', 'ur')
            ->leftJoin('u.status', 'us')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $userIds)
            ->orderBy('u.email', 'asc')
            ->getQuery()
            ->getResult();

        return $users;
    }

    /**
     * The users a caller may read in the admin, as a SQL fragment of user ids.
     * A superuser sees every user (`SELECT u.id FROM users u`). Anyone else sees
     * the users in groups they hold a grant on, the same condition
     * {@see getAccessibleUsersForUser()} uses.
     *
     * @return array{sql: string, params: array<string, mixed>}
     */
    public function accessibleUserIdsQuery(int $callerId): array
    {
        $superRaw = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM rel_roles_users ru INNER JOIN roles r ON r.id = ru.id_roles'
            . ' WHERE ru.id_users = :caller AND r.is_superuser = 1 AND r.deleted_at IS NULL',
            ['caller' => $callerId],
        );
        $super = is_numeric($superRaw) ? (int) $superRaw : 0;
        if ($super > 0) {
            return ['sql' => 'SELECT u.id FROM users u WHERE u.id_status > 0', 'params' => []];
        }

        return [
            'sql' => 'SELECT DISTINCT ug.id_users AS id FROM rel_groups_users ug'
                . ' INNER JOIN users vis ON vis.id = ug.id_users AND vis.id_status > 0'
                . ' INNER JOIN role_data_access rda ON rda.resource_id = ug.id_groups'
                . ' INNER JOIN lookups l ON l.id = rda.id_resource_types'
                . ' INNER JOIN rel_roles_users ru ON ru.id_roles = rda.id_roles'
                . ' INNER JOIN roles r ON r.id = ru.id_roles AND r.deleted_at IS NULL'
                . ' WHERE ru.id_users = :caller AND l.type_code = :type_code AND l.lookup_code = :lookup_code'
                . ' AND rda.crud_permissions > 0',
            'params' => [
                'caller' => $callerId,
                'type_code' => 'resourceTypes',
                'lookup_code' => 'group',
            ],
        ];
    }

    /**
     * Get accessible users for a user based on group permissions
     * Returns users who belong to groups that the current user can access
     *
     * @param int $userId User ID
     * @param int $resourceTypeId Resource type ID for groups
     * @return array{users: list<array<string, mixed>>, pagination: array<string, mixed>} Users with their group membership info
     */
    public function getAccessibleUsersForUser(int $userId, int $resourceTypeId, \DateTimeImmutable $now, int $page = 1, int $pageSize = 20, ?string $search = null, ?string $sort = null, string $sortDirection = 'asc', ?string $statusBucket = null, ?int $groupId = null, ?int $roleId = null): array
    {
        // First, get all groups that the user can access
        $accessibleGroupIds = $this->getAccessibleGroupIdsForUser($userId, $resourceTypeId);

        if (empty($accessibleGroupIds)) {
            return [
                'users' => [],
                'pagination' => $this->createPaginationInfo($page, $pageSize, 0),
            ];
        }

        // Step 1: Build a paginated query for DISTINCT user IDs.
        // No fetch-join of collections + setMaxResults — that would truncate the result.
        $idQb = $this->createVisibleUsersQueryBuilder($accessibleGroupIds, $search, $groupId, $roleId)
            ->select('DISTINCT u.id');

        if ($statusBucket !== null) {
            $this->applyUserStatusBucket($idQb, $statusBucket);
        }

        $this->applyUserSorting($idQb, $sort, $sortDirection);

        // Total count of distinct accessible users matching the filter
        $countQb = clone $idQb;
        $countQb->resetDQLPart('orderBy');
        $countQb->select('COUNT(DISTINCT u.id)');
        $totalCount = (int) $countQb->getQuery()->getSingleScalarResult();

        // Page of user IDs (sorted)
        $idQb->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize);

        /** @var list<array{id: int|string}> $idRows */
        $idRows = $idQb->getQuery()->getScalarResult();
        $userIds = array_map(static fn(array $row): int => (int) $row['id'], $idRows);

        if (empty($userIds)) {
            return [
                'users' => [],
                'pagination' => $this->createPaginationInfo($page, $pageSize, $totalCount),
            ];
        }

        // Step 2: Fetch the page of users together with their collections (safe, no LIMIT)
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('u', 'ug', 'g', 'ur', 'vc', 'us', 'ut')
            ->from(User::class, 'u')
            ->leftJoin('u.usersGroups', 'ug')
            ->leftJoin('ug.group', 'g')
            ->leftJoin('u.roles', 'ur')
            ->leftJoin('u.validationCodes', 'vc')
            ->leftJoin('u.status', 'us')
            ->leftJoin('u.userType', 'ut')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $userIds);

        $this->applyUserSorting($qb, $sort, $sortDirection);

        /** @var list<User> $users */
        $users = $qb->getQuery()->getResult();

        $formattedUsers = array_map(
            fn($user) => $this->formatUserForResponse($user, 15, $now),
            $users
        );

        return [
            'users' => $formattedUsers,
            'pagination' => $this->createPaginationInfo($page, $pageSize, $totalCount),
        ];
    }

    /**
     * Get all users for admin users (SQL-based, no pagination)
     * Returns all users formatted to match AdminUserReader output
     *
     * @return array{users: list<array<string, mixed>>, pagination: array<string, mixed>} Formatted users
     */
    public function getAllUsersForAdmin(\DateTimeImmutable $now, int $page = 1, int $pageSize = 20, ?string $search = null, ?string $sort = null, string $sortDirection = 'asc', ?string $statusBucket = null, ?int $groupId = null, ?int $roleId = null): array
    {
        // Step 1: Build a paginated query for DISTINCT user IDs.
        // We must NOT fetch-join collections here, otherwise setMaxResults() limits
        // the cartesian-product rows instead of the user rows.
        $idQb = $this->createVisibleUsersQueryBuilder(null, $search, $groupId, $roleId)
            ->select('DISTINCT u.id');

        if ($statusBucket !== null) {
            $this->applyUserStatusBucket($idQb, $statusBucket);
        }

        $this->applyUserSorting($idQb, $sort, $sortDirection);

        // Total count of distinct users matching the filter
        $countQb = clone $idQb;
        $countQb->resetDQLPart('orderBy');
        $countQb->select('COUNT(DISTINCT u.id)');
        $totalCount = (int) $countQb->getQuery()->getSingleScalarResult();

        // Page of user IDs (sorted)
        $idQb->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize);

        /** @var list<array{id: int|string}> $idRows */
        $idRows = $idQb->getQuery()->getScalarResult();
        $userIds = array_map(static fn(array $row): int => (int) $row['id'], $idRows);

        if (empty($userIds)) {
            return [
                'users' => [],
                'pagination' => $this->createPaginationInfo($page, $pageSize, $totalCount),
            ];
        }

        // Step 2: Fetch the page of users together with their collections.
        // No setMaxResults here, so fetch-joins are safe.
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('u', 'ut', 'ug', 'g', 'vc', 'ur', 'us')
            ->from(User::class, 'u')
            ->leftJoin('u.usersGroups', 'ug')
            ->leftJoin('u.roles', 'ur')
            ->leftJoin('u.userType', 'ut')
            ->leftJoin('ug.group', 'g')
            ->leftJoin('u.validationCodes', 'vc')
            ->leftJoin('u.status', 'us')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $userIds);

        // Re-apply sorting so the page preserves the requested order
        $this->applyUserSorting($qb, $sort, $sortDirection);

        /** @var list<User> $users */
        $users = $qb->getQuery()->getResult();

        // Format users (full CRUD permissions for admin)
        $formattedUsers = array_map(
            fn($user) => $this->formatUserForResponse($user, 15, $now),
            $users
        );

        return [
            'users' => $formattedUsers,
            'pagination' => $this->createPaginationInfo($page, $pageSize, $totalCount),
        ];
    }

    /**
     * Get groups that a user can access based on their role permissions
     * Returns groups with pagination and user count
     *
     * @param int $userId User ID performing the operation
     * @param int $resourceTypeId Resource type ID for groups
     * @param int $page Page number (1-based)
     * @param int $pageSize Number of groups per page
     * @param string|null $search Search term for name or description
     * @param string|null $sort Sort field
     * @param string $sortDirection Sort direction ('asc' or 'desc')
     * @param bool $isAdmin Whether the user is an admin (has access to all groups)
     * @param DeletedFilter $deleted live groups (default), the marked ones (`deleted_at` is added to each row), or both
     * @return array{groups: list<array<string, mixed>>, pagination: array<string, mixed>} Groups with pagination info
     */
    public function getAccessibleGroupsForUser(int $userId, int $resourceTypeId, int $page = 1, int $pageSize = 20, ?string $search = null, ?string $sort = null, string $sortDirection = 'asc', bool $isAdmin = false, DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        // Admin users get all groups
        if ($isAdmin) {
            $accessibleGroupIds = null; // Will query all groups below
        } else {
            // Get all groups that the user can access
            $accessibleGroupIds = $this->createQueryBuilder('rda')
                ->select('rda.resourceId')
                ->innerJoin('rda.role', 'r', 'WITH', 'r.deletedAt IS NULL')
                ->innerJoin('r.users', 'u')
                ->where('u.id = :userId')
                ->andWhere('rda.idResourceTypes = :resourceTypeId')
                ->andWhere('rda.crudPermissions > 0')
                ->setParameter('userId', $userId)
                ->setParameter('resourceTypeId', $resourceTypeId)
                ->getQuery()
                ->getSingleColumnResult();

            if (empty($accessibleGroupIds)) {
                return [
                    'groups' => [],
                    'pagination' => $this->createPaginationInfo($page, $pageSize, 0)
                ];
            }
        }

        // Get groups with their related data
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('g')
            ->from(Group::class, 'g')
            ->leftJoin('g.usersGroups', 'ug')
            ->leftJoin('ug.user', 'u')
            ->groupBy('g.id');

        // Apply group ID filter only for non-admin users
        if ($accessibleGroupIds !== null) {
            $qb->where('g.id IN (:groupIds)')
                ->setParameter('groupIds', $accessibleGroupIds);
        }
        $deleted->applyTo($qb, 'g');

        // Add user count subquery
        $userCountSubQuery = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(ug2.user)')
            ->from(UsersGroup::class, 'ug2')
            ->where('ug2.group = g.id')
            ->getDQL();

        $qb->addSelect("($userCountSubQuery) as users_count");

        // Apply search filter
        if ($search) {
            $qb->andWhere('(g.name LIKE :search OR g.description LIKE :search)')
                ->setParameter('search', '%' . $search . '%');
        }

        // Sorting
        $allowedEntityFields = ['id', 'name', 'description', 'requires2fa'];
        $allowedAliasFields = ['permissions_count'];

        if ($sort && in_array($sort, $allowedEntityFields)) {
            $qb->orderBy('g.' . $sort, $sortDirection);
        } elseif ($sort && in_array($sort, $allowedAliasFields)) {
            $qb->orderBy($sort, $sortDirection);
        } else {
            $qb->orderBy('g.name', 'asc');
        }

        // Get total count for pagination
        $countQb = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT g.id)')
            ->from(Group::class, 'g');

        // Apply group ID filter only for non-admin users
        if ($accessibleGroupIds !== null) {
            $countQb->where('g.id IN (:groupIds)')
                ->setParameter('groupIds', $accessibleGroupIds);
        }
        $deleted->applyTo($countQb, 'g');

        // Apply search filter
        if ($search) {
            $countQb->andWhere('(g.name LIKE :search OR g.description LIKE :search)')
                ->setParameter('search', '%' . $search . '%');
        }

        $totalCount = (int) $countQb->getQuery()->getSingleScalarResult();

        // Apply pagination
        $qb->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize);

        /** @var list<array{0: Group, users_count: int|string}> $groups */
        $groups = $qb->getQuery()->getResult();

        // Format groups for response
        $formattedGroups = [];
        foreach ($groups as $row) {
            $group = $row[0];
            $userCount = $row['users_count'];

            $formatted = [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription(),
                'requires_2fa' => $group->isRequires2fa(),
                'add_to_new_pages' => $group->isAddToNewPages(),
                'track_activity' => $group->isTrackActivity(),
                'users_count' => (int) $userCount,
                'crud' => 15 // Full permissions for accessible groups
            ];
            if ($deleted !== DeletedFilter::Exclude) {
                $formatted['deleted_at'] = $group->getDeletedAt()?->format(\DateTimeInterface::ATOM);
            }
            $formattedGroups[] = $formatted;
        }

        // Return paginated response
        return [
            'groups' => $formattedGroups,
            'pagination' => $this->createPaginationInfo($page, $pageSize, $totalCount)
        ];
    }

    /**
     * Get user permissions for multiple resources in batch
     * Returns array mapping resource IDs to permission bitmasks
     *
     * @param int $userId User ID
     * @param int $resourceTypeId Resource type ID
     * @param list<int>|null $resourceIds Specific resource IDs to check, null for all accessible
     * @return array<int, int> Array mapping resource IDs to permission values
     */
    public function getUserPermissionsForResources(int $userId, int $resourceTypeId, ?array $resourceIds = null): array
    {
        // DQL has no BIT_OR aggregate: OR the role rows together in PHP, as
        // getUserPermissionsForResource() does.
        $qb = $this->createQueryBuilder('rda')
            ->select('rda.resourceId, rda.crudPermissions as permissions')
            ->innerJoin('rda.role', 'r', 'WITH', 'r.deletedAt IS NULL')
            ->innerJoin('r.users', 'u')
            ->where('u.id = :userId')
            ->andWhere('rda.idResourceTypes = :resourceTypeId')
            ->andWhere('rda.crudPermissions > 0')
            ->setParameter('userId', $userId)
            ->setParameter('resourceTypeId', $resourceTypeId);

        if ($resourceIds !== null) {
            $qb->andWhere('rda.resourceId IN (:resourceIds)')
                ->setParameter('resourceIds', $resourceIds);
        }

        /** @var list<array{resourceId: int|string, permissions: int|string}> $results */
        $results = $qb->getQuery()->getResult();

        // Convert to associative array
        $permissions = [];
        foreach ($results as $result) {
            $resourceId = (int) $result['resourceId'];
            $permissions[$resourceId] = ($permissions[$resourceId] ?? 0) | (int) $result['permissions'];
        }

        return $permissions;
    }


    /**
     * Create pagination information array
     *
     * @param int $page Current page number
     * @param int $pageSize Page size
     * @param int $totalCount Total number of items
     * @return array{page: int, pageSize: int, totalCount: int, totalPages: int, hasNext: bool, hasPrevious: bool} Pagination information
     */
    private function createPaginationInfo(int $page, int $pageSize, int $totalCount): array
    {
        return [
            'page' => $page,
            'pageSize' => $pageSize,
            'totalCount' => $totalCount,
            'totalPages' => (int) ceil($totalCount / $pageSize),
            'hasNext' => $page < ceil($totalCount / $pageSize),
            'hasPrevious' => $page > 1
        ];
    }

    /**
     * Apply search filter to user query
     *
     * @param QueryBuilder $qb
     * @param string|null $search
     */
    private function applyUserSearchFilter(QueryBuilder $qb, ?string $search): void
    {
        if ($search) {
            $qb->andWhere('(u.email LIKE :search OR u.name LIKE :search OR u.user_name LIKE :search OR u.id LIKE :search OR vc.code LIKE :search OR ur.name LIKE :search)')
                ->setParameter('search', '%' . $search . '%');
        }
    }

    /**
     * Apply sorting to user query
     *
     * @param QueryBuilder $qb
     * @param string|null $sort
     * @param string $sortDirection
     */
    private function applyUserSorting(QueryBuilder $qb, ?string $sort, string $sortDirection): void
    {
        $validSortFields = ['email', 'name', 'last_login', 'created_at', 'activated_at', 'blocked', 'status', 'user_type', 'code', 'id'];

        if ($sort && in_array($sort, $validSortFields)) {
            switch ($sort) {
                case 'user_type':
                    $qb->orderBy('ut.lookupValue', $sortDirection);
                    break;
                case 'status':
                    $qb->orderBy('us.lookupValue', $sortDirection);
                    break;
                case 'last_login':
                    $qb->orderBy('u.last_login', $sortDirection);
                    break;
                case 'created_at':
                    $qb->orderBy('u.createdAt', $sortDirection);
                    break;
                case 'activated_at':
                    $qb->orderBy('u.activatedAt', $sortDirection);
                    break;
                default:
                    $qb->orderBy('u.' . $sort, $sortDirection);
                    break;
            }
        } else {
            $qb->orderBy('u.email', 'asc');
        }
    }

    /**
     * Format a user entity for API response
     *
     * @param User $user
     * @param int $crudPermissions
     * @return array<string, mixed>
     */
    private function formatUserForResponse(User $user, int $crudPermissions, \DateTimeImmutable $now): array
    {
        unset($now);
        $groups = array_map(fn($group) => $group->getName(), $user->getGroups()->toArray());
        $roles = array_map(fn($role) => $role->getName(), $user->getUserRoles()->toArray());

        $validationCode = '';
        $validationCodes = $user->getValidationCodes();
        if (!$validationCodes->isEmpty()) {
            $validationCode = $validationCodes->first()->getCode();
        }

        return [
            'id' => $user->getId(),
            'public_id' => $user->getPublicId(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'user_name' => $user->getUserName(),
            'created_at' => $this->isoUtc($user->getCreatedAt()),
            'activated_at' => $this->isoUtc($user->getActivatedAt()),
            'last_login' => $this->isoUtc($user->getLastLogin()),
            'status' => $user->getStatus()?->getLookupValue(),
            'blocked' => $user->isBlocked(),
            'is_test' => $user->isTest(),
            'test_clock_offset_seconds' => $user->getTestClockOffsetSeconds(),
            'receives_notifications' => $user->receivesNotifications(),
            'receives_emails' => $user->receivesEmails(),
            'code' => $validationCode,
            'groups' => implode('; ', $groups),
            'user_activity' => $user->getTransactions()->count(),
            'user_type_code' => $user->getUserType()?->getLookupCode(),
            'user_type' => $user->getUserType()?->getLookupValue(),
            'roles' => implode('; ', $roles),
            'crud' => $crudPermissions
        ];
    }

    private function isoUtc(?\DateTimeImmutable $at): ?string
    {
        if ($at === null) {
            return null;
        }

        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}

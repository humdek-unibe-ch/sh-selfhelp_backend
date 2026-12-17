<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Group;
use App\Entity\Role;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\RoleDataAccessRepository;
use App\Repository\UserRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\MembershipRevisionAdapter;
use App\Service\Revision\Kind\UserRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Core\UserClock;
use App\Service\Security\DataAccessSecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads users for the admin screens: the list the caller may see (with its status tiles and its rows for the CSV
 * export), one user with the groups and roles, and the history of a user's memberships. It shapes what it reads; the
 * writes are {@see AdminUserService} and {@see AdminUserMembershipService}.
 */
class AdminUserReader extends BaseService
{
    private const MAX_PAGE_SIZE = 100;
    private const DEFAULT_PAGE_SIZE = 20;

    /**
     * Status buckets exposed by getUserStats() and accepted by the `status`
     * filter on the user list / export.
     *
     * PRECEDENCE: `blocked` wins over every status. A blocked user is counted
     * as `blocked` regardless of their status lookup, so the buckets are
     * mutually exclusive — a blocked+invited user appears under `blocked`
     * only, never under `invited`. The buckets describe "what should the admin
     * do about this user", and for a blocked+invited user the answer is
     * "unblock them first".
     *
     * NOT EXHAUSTIVE: `users.id_status` is nullable, and a user without a
     * status is counted in `total` but in no bucket, so
     * `active + invited + imported + blocked <= total`. Do not present the
     * tiles as a breakdown that must sum. There is no `locked` status: the
     * constant LookupService::USER_STATUS_LOCKED has no seeded lookup row and
     * no writer, so it is deliberately not a bucket.
     */
    private const STATUS_BUCKETS = [
        LookupService::USER_STATUS_ACTIVE,
        LookupService::USER_STATUS_INVITED,
        LookupService::USER_STATUS_IMPORTED,
    ];

    /** Bucket that is derived from the `blocked` column rather than a status lookup. */
    private const STATUS_BUCKET_BLOCKED = RoleDataAccessRepository::STATUS_BUCKET_BLOCKED;

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly LookupService $lookupService,
        private readonly CacheService $cache,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly RoleDataAccessRepository $roleDataAccessRepository,
        private readonly RevisionHistoryService $revisionHistory,
        private readonly UserClock $userClock,
    ) {
    }

    /**
     * Get filtered users with permission-based access control
     * Includes proper caching with user scope
     * Uses RoleDataAccessRepository optimized methods
     *
     * @return array<string, mixed>
     */
    public function getFilteredUsers(int $userId, int $page = 1, int $pageSize = self::DEFAULT_PAGE_SIZE, ?string $search = null, ?string $sort = null, string $sortDirection = 'asc', ?string $status = null, ?int $groupId = null, ?int $roleId = null): array
    {
        [$page, $pageSize, $sortDirection] = $this->validatePaginationParams($page, $pageSize, $sortDirection);
        $status = $this->validateStatusBucket($status);

        // Create cache key based on user and parameters
        $cacheKey = $this->buildCacheKey('filtered_users', $userId, $page, $pageSize, $search, $sort, $sortDirection, $status, $groupId, $roleId);

        return $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getList(
                $cacheKey,
                fn() => $this->fetchFilteredUsersFromRepository($userId, $page, $pageSize, $search, $sort, $sortDirection, $status, $groupId, $roleId)
            );
    }

    /**
     * Population counts for the admin Users page tiles.
     *
     * Scoped to the caller's VISIBLE user set (same `id_status > 0` and
     * group-access rules as the list) so the tiles always
     * reconcile with the table underneath them: `total` equals the unfiltered
     * list's `totalCount` for the same admin. Deliberately ignores the current
     * search/status/group filters — the tiles describe the population the admin
     * can see, not the current page.
     *
     * See self::STATUS_BUCKETS for the precedence rule and why the buckets do
     * not necessarily sum to `total`.
     *
     * @return array<string, int>
     */
    public function getUserStats(int $userId): array
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getList(
                $this->buildCacheKey('user_stats', $userId, 0),
                fn() => $this->roleDataAccessRepository->countVisibleUsersByStatusBucket(
                    $this->resolveAccessibleGroupIds($userId),
                    self::STATUS_BUCKETS
                )
            );
    }

    /**
     * Rows for the CSV export, honouring the same filters as the list.
     *
     * Exports the full filtered set (no pagination) for the caller's visible
     * users.
     *
     * @return list<array<string, string>>
     */
    public function exportUsers(int $currentUserId, ?string $search = null, ?string $status = null, ?int $groupId = null, ?int $roleId = null): array
    {
        $status = $this->validateStatusBucket($status);

        $users = $this->roleDataAccessRepository->findVisibleUsersForExport(
            $this->resolveAccessibleGroupIds($currentUserId),
            $search,
            $status,
            $groupId,
            $roleId
        );

        return array_map(fn(User $user): array => $this->formatUserForExport($user), $users);
    }

    /**
     * Fetch filtered users from repository with permission checking
     * Uses RoleDataAccessRepository optimized SQL queries with pagination
     *
     * @return array<string, mixed>
     */
    private function fetchFilteredUsersFromRepository(int $userId, int $page, int $pageSize, ?string $search, ?string $sort, string $sortDirection, ?string $status = null, ?int $groupId = null, ?int $roleId = null): array
    {
        // Get resource type ID for groups (users are filtered via group access)
        $resourceTypeId = $this->lookupService->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_GROUP
        );

        if (!$resourceTypeId) {
            return [
                'users' => [],
                'pagination' => [
                    'page' => $page,
                    'pageSize' => $pageSize,
                    'totalCount' => 0,
                    'totalPages' => 0,
                    'hasNext' => false,
                    'hasPrevious' => false
                ]
            ];
        }

        // Check if user is admin - use repository method for all users
        $now = $this->userClock->now($userId);
        if ($this->dataAccessSecurityService->userHasAdminRole($userId)) {
            return $this->roleDataAccessRepository->getAllUsersForAdmin($now, $page, $pageSize, $search, $sort, $sortDirection, $status, $groupId, $roleId);
        } else {
            // Use repository method for accessible users (via group permissions)
            return $this->roleDataAccessRepository->getAccessibleUsersForUser($userId, $resourceTypeId, $now, $page, $pageSize, $search, $sort, $sortDirection, $status, $groupId, $roleId);
        }
    }

    /**
     * Resolve the group scope for a caller: null for an admin (sees every
     * user with an active status), otherwise the groups they have access to. Mirrors the
     * branch in fetchFilteredUsersFromRepository() so stats/export and the
     * list agree on who is visible.
     *
     * @return list<int>|null
     */
    private function resolveAccessibleGroupIds(int $userId): ?array
    {
        if ($this->dataAccessSecurityService->userHasAdminRole($userId)) {
            return null;
        }

        $resourceTypeId = $this->lookupService->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_GROUP
        );

        if (!$resourceTypeId) {
            return [];
        }

        return $this->roleDataAccessRepository->getAccessibleGroupIdsForUser($userId, $resourceTypeId);
    }

    /**
     * Validate a `status` filter value against the supported buckets.
     *
     * Unknown values are a caller error (400) rather than a silently ignored
     * filter, which would show the admin an unfiltered list that contradicts
     * their selection.
     */
    private function validateStatusBucket(?string $status): ?string
    {
        if ($status === null || $status === '') {
            return null;
        }

        $allowed = array_merge(self::STATUS_BUCKETS, [self::STATUS_BUCKET_BLOCKED]);
        if (!in_array($status, $allowed, true)) {
            throw ServiceException::withText(
                'invalid_status_filter',
                'Invalid status filter. Allowed values: ' . implode(', ', $allowed),
                Response::HTTP_BAD_REQUEST
            );
        }

        return $status;
    }

    /**
     * Format one user as a CSV export row.
     *
     * Group/role names are `;`-separated because `,` is the CSV delimiter.
     * `last_login` is ISO 8601 (empty when never), unlike the list view's
     * human-readable "N days ago" string, so the column stays machine-readable.
     *
     * @return array<string, string>
     */
    private function formatUserForExport(User $user): array
    {
        $groups = array_map(fn(Group $g): string => (string) $g->getName(), $user->getGroups()->toArray());
        $roles = array_map(fn(Role $r): string => (string) $r->getName(), $user->getUserRoles()->toArray());

        return [
            'id' => (string) $user->getId(),
            'email' => (string) $user->getEmail(),
            'name' => (string) $user->getName(),
            'user_name' => (string) $user->getUserName(),
            'status' => (string) $user->getStatus()?->getLookupCode(),
            'blocked' => $user->isBlocked() ? 'true' : 'false',
            'groups' => implode('; ', $groups),
            'roles' => implode('; ', $roles),
            'last_login' => $user->getLastLogin()?->format(\DateTimeInterface::ATOM) ?? '',
        ];
    }

    /**
     * Get single user by ID with full details
     *
     * @return array<string, mixed>
     */
    public function getUserById(int $userId): array
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getItem(
                "user_{$userId}",
                fn() => $this->formatUserForDetail($this->findUserOrThrow($userId))
            );
    }

    /**
     * Get user groups
     *
     * @return list<array<string, mixed>>
     */
    public function getUserGroups(int $userId): array
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getItem(
                "user_groups_{$userId}",
                fn() => $this->fetchUserGroups($userId)
            );
    }

    /**
     * Get user roles
     *
     * @return list<array<string, mixed>>
     */
    public function getUserRoles(int $userId): array
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getItem(
                "users_roles_{$userId}",
                fn() => $this->fetchUserRoles($userId)
            );
    }

    /**
     * The history of a user's groups and roles (kind `membership`): one revision per change, newest first, with the
     * door and the actor of each. The caller needs the right to read the user.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     * @throws ServiceException 404 when the user does not exist
     */
    public function getMembershipHistory(int $userId, int $page = 1, int $pageSize = 20): array
    {
        $this->findUserOrThrow($userId);

        return $this->revisionHistory->page(MembershipRevisionAdapter::KIND, $userId, $page, $pageSize);
    }

    /**
     * The history of a user's own fields (kind `user`).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     * @throws ServiceException 404 when the user does not exist
     */
    public function getUserHistory(int $userId, int $page = 1, int $pageSize = 20): array
    {
        $this->findUserOrThrow($userId);

        return $this->revisionHistory->page(UserRevisionAdapter::KIND, $userId, $page, $pageSize);
    }

    /**
     * Validate and normalize pagination parameters
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function validatePaginationParams(int $page, int $pageSize, string $sortDirection): array
    {
        $page = max(1, $page);
        // max(1, ...) is always >= 1, so the result is always truthy.
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $pageSize));
        $sortDirection = in_array($sortDirection, ['asc', 'desc']) ? $sortDirection : 'asc';

        return [$page, $pageSize, $sortDirection];
    }

    /**
     * Build cache key from parameters
     *
     * @param mixed ...$params
     */
    private function buildCacheKey(string $prefix, mixed ...$params): string
    {
        $hashableParams = array_slice($params, 2); // Skip page and pageSize for hash
        $hashable = array_map(fn (mixed $p): string => $this->asString($p), $hashableParams);
        return $prefix . '_' . $this->asString($params[0] ?? '') . '_' . $this->asString($params[1] ?? '') . '_' . md5(implode('_', $hashable));
    }

    /**
     * Find user by ID or throw exception
     */
    public function findUserOrThrow(int $userId): User
    {
        $user = $this->userRepository->find($userId);
        if (!$user) {
            throw ServiceException::withText('user_not_found', 'User not found', Response::HTTP_NOT_FOUND);
        }
        return $user;
    }

    /**
     * Fetch user groups
     *
     * @return list<array<string, mixed>>
     */
    private function fetchUserGroups(int $userId): array
    {
        $user = $this->findUserOrThrow($userId);

        return array_values(array_map(function (Group $group) {
            return [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription()
            ];
        }, $user->getGroups()->toArray()));
    }

    /**
     * Fetch user roles
     *
     * @return list<array<string, mixed>>
     */
    private function fetchUserRoles(int $userId): array
    {
        $user = $this->findUserOrThrow($userId);

        return array_values(array_map(function (Role $role) {
            return [
                'id' => $role->getId(),
                'name' => $role->getName(),
                'description' => $role->getDescription(),
                'is_superuser' => $role->isSuperuser(),
            ];
        }, $user->getUserRoles()->toArray()));
    }

    /**
     * Fetch user groups directly from entity (bypasses cache)
     *
     * @return list<array<string, mixed>>
     */
    public function fetchUserGroupsFromEntity(User $user): array
    {
        return array_values(array_map(function (Group $group) {
            return [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription()
            ];
        }, $user->getGroups()->toArray()));
    }

    /**
     * Fetch user roles directly from entity (bypasses cache)
     *
     * @return list<array<string, mixed>>
     */
    public function fetchUserRolesFromEntity(User $user): array
    {
        return array_values(array_map(function (Role $role) {
            return [
                'id' => $role->getId(),
                'name' => $role->getName(),
                'description' => $role->getDescription(),
                'is_superuser' => $role->isSuperuser(),
            ];
        }, $user->getUserRoles()->toArray()));
    }

    /**
     * Format user for list view
     *
     * @return array<string, mixed>
     */
    private function formatUserForList(User $user): array
    {
        $groups = array_map(fn(Group $g) => $g->getName(), $user->getGroups()->toArray());
        $roles = array_map(fn(Role $r) => $r->getName(), $user->getUserRoles()->toArray());

        // Get validation code
        $validationCode = $this->getValidationCode($user);

        return [
            'id' => $user->getId(),
            'public_id' => $user->getPublicId(),
            'email' => $user->getEmail(),
            'name' => $user->getName(),
            'created_at' => $this->isoUtc($user->getCreatedAt()),
            'activated_at' => $this->isoUtc($user->getActivatedAt()),
            'last_login' => $this->isoUtc($user->getLastLogin()),
            'status' => $user->getStatus()?->getLookupValue(),
            'blocked' => $user->isBlocked(),
            'is_system' => $user->isSystem(),
            'is_test' => $user->isTest(),
            'test_clock_offset_seconds' => $user->getTestClockOffsetSeconds(),
            'receives_notifications' => $user->receivesNotifications(),
            'receives_emails' => $user->receivesEmails(),
            'code' => $validationCode,
            'groups' => implode('; ', $groups),
            'user_activity' => $user->getTransactions()->count(),
            'user_type_code' => $user->getUserType()?->getLookupCode(),
            'user_type' => $user->getUserType()?->getLookupValue(),
            'roles' => implode('; ', $roles)
        ];
    }

    /**
     * Format user for detail view
     *
     * @return array<string, mixed>
     */
    public function formatUserForDetail(User $user, bool $fresh = false): array
    {
        $basic = $this->formatUserForList($user);

        return array_merge($basic, [
            'user_name' => $user->getUserName(),
            'id_languages' => $user->getLanguage()?->getId(),
            'id_user_types' => $user->getUserType()?->getId(),
            'groups' => $fresh ? $this->fetchUserGroupsFromEntity($user) : $this->getUserGroups((int) $user->getId()),
            'roles' => $fresh ? $this->fetchUserRolesFromEntity($user) : $this->getUserRoles((int) $user->getId())
        ]);
    }

    private function isoUtc(?\DateTimeImmutable $at): ?string
    {
        if ($at === null) {
            return null;
        }

        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Get validation code for user
     */
    private function getValidationCode(User $user): string
    {
        if ($user->isSystem()) {
            return $this->asString($user->getName());
        }

        $activeCode = $user->getValidationCodes()->filter(fn($vc) => $vc->getConsumed() === null)->first();
        return $activeCode ? $this->asString($activeCode->getCode()) : '-';
    }
}

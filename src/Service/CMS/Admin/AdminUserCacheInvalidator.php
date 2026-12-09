<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Service\Cache\Core\CacheService;
use App\Util\IdList;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a write on a user clears: the user's `acl_version` (the frontend navigation cache and the live-sync clients read
 * it), the user's entity scope, the user, permission, group and role lists. One invalidator for the users (rule 3), so a
 * caller cannot forget a scope.
 */
class AdminUserCacheInvalidator
{
    public function __construct(
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Invalidate user-related caches and bump the user's acl_version so the
     * frontend BFF can detect ACL/permission changes and surgically invalidate
     * its navigation cache.
     */
    public function invalidateUserCaches(int $userId): void
    {
        $this->bumpAclVersion($userId);

        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();

        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();

        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
    }

    /**
     * Rotate the user's acl_version column. Safe to call without an active
     * transaction: the caller's higher-level transaction covers persistence.
     */
    private function bumpAclVersion(int $userId): void
    {
        $user = $this->entityManager->getRepository(\App\Entity\User::class)->find($userId);
        if ($user !== null) {
            $user->bumpAclVersion();
            $this->entityManager->flush();
        }
    }

    /**
     * Invalidate user and group caches
     *
     * @param array<int, int> $groupIds
     */
    public function invalidateUserGroupCaches(int $userId, array $groupIds): void
    {
        // Groups decide which pages the user sees, so a membership change must
        // also rotate the user's acl_version for the frontend navigation cache.
        $this->bumpAclVersion($userId);

        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);

        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();

        if (!empty($groupIds)) {
            $groupCache = $this->cache->withCategory(CacheService::CATEGORY_GROUPS);
            $groupCache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $groupIds);
            $groupCache->invalidateAllListsInCategory();
        }
    }

    /**
     * Invalidate user and role caches
     *
     * @param array<int, int> $roleIds
     */
    public function invalidateUserRoleCaches(int $userId, array $roleIds): void
    {
        $this->invalidateUserCaches($userId);

        $this->cache
            ->withCategory(CacheService::CATEGORY_ROLES)
            ->invalidateAllListsInCategory();

        if (!empty($roleIds)) {
            $roleCache = $this->cache->withCategory(CacheService::CATEGORY_ROLES);
            $roleCache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_ROLE, $roleIds);
            $roleCache->invalidateAllListsInCategory();
        }
    }

    /**
     * After a user update that sent `group_ids` or `role_ids`: the entity scopes and the lists of the groups and roles
     * named in the request (the member counts and the member lists in them changed).
     *
     * @param array<string, mixed> $userData the request data of the update
     */
    public function invalidateRelatedLists(array $userData): void
    {
        // Only invalidate related caches if the relationships were actually updated
        if (isset($userData['group_ids']) && is_array($userData['group_ids']) && !empty($userData['group_ids'])) {
            $groupCache = $this->cache->withCategory(CacheService::CATEGORY_GROUPS);
            $groupCache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, IdList::normalize($userData['group_ids']));
            $groupCache->invalidateAllListsInCategory();
        }

        if (isset($userData['role_ids']) && is_array($userData['role_ids']) && !empty($userData['role_ids'])) {
            $roleCache = $this->cache->withCategory(CacheService::CATEGORY_ROLES);
            $roleCache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_ROLE, IdList::normalize($userData['role_ids']));
            $roleCache->invalidateAllListsInCategory();
        }
    }
}

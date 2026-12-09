<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Service\Cache\Core\CacheService;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a change of a role clears once it is committed (rule 3, one invalidator for the roles): the role's entity scope and
 * lists, the user scope of every holder, the user and permission lists, and the live-sync notice to the role topic.
 */
class AdminRoleCacheInvalidator
{
    public function __construct(
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly ChangeNoticeService $notices,
    ) {
    }

    /**
     * After a role's permissions changed (committed): clear the per-user caches
     * of its holders and tell the role (live sync).
     *
     * Each holder's user cache scope is still cleared (a cache rule). What no
     * longer happens is a `users.acl_version` bump and a write per holder: the
     * role's own `acl_version` was bumped in the transaction and one notice goes
     * to the role topic.
     *
     * @param int $roleId
     */
    public function invalidateUsersWithRole(int $roleId): void
    {
        $holderIds = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id_users FROM rel_roles_users WHERE id_roles = :role',
            ['role' => $roleId],
            ['role' => \Doctrine\DBAL\ParameterType::INTEGER],
        ));

        if ($holderIds !== []) {
            $this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_USER, $holderIds);
        }

        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();

        $this->notices->roleAclChanged($roleId);
    }

    /**
     * What a role that is marked deleted or restored changes for everyone: its caches and lists and the access of
     * every holder (permission lists, users, live-sync clients).
     *
     * @param list<int> $holderIds
     */
    public function invalidateAfterDeletedChange(int $roleId, array $holderIds): void
    {
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ROLE, $roleId);
        $this->cache
            ->withCategory(CacheService::CATEGORY_ROLES)
            ->invalidateAllListsInCategory();
        if ($holderIds !== []) {
            $this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_USER, $holderIds);
        }
        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();

        $this->notices->roleAclChanged($roleId);
    }

    /**
     * @return list<int>
     */
    public function holderIds(int $roleId): array
    {
        return array_map(
            static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
            $this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT id_users FROM rel_roles_users WHERE id_roles = :role',
                ['role' => $roleId],
                ['role' => \Doctrine\DBAL\ParameterType::INTEGER],
            ),
        );
    }
}

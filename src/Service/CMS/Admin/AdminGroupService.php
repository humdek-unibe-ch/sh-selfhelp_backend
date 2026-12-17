<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Group;
use App\Entity\UsersGroup;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Repository\RoleDataAccessRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\GroupRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\CreatorGrantService;
use App\Service\Security\DataAccessSecurityService;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Groups in the admin panel: list, read, create, update, mark deleted, restore and history. The pages a group sees are
 * {@see AdminGroupPageAccessService}.
 */
class AdminGroupService extends BaseService
{
    private const PERM_GROUP_UPDATE = 'admin.group.update';
    private const PERM_GROUP_DELETE = 'admin.group.delete';

    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly RoleDataAccessRepository $roleDataAccessRepository,
        private readonly LookupService $lookupService,
        private readonly CreatorGrantService $creatorGrants,
        private readonly CallerHoldingsService $callerHoldings,
        private readonly RevisionRecorder $recorder,
        private readonly GroupRevisionAdapter $groupAdapter,
        private readonly DeletedMarker $deletedMarker,
        private readonly RevisionHistoryService $revisionHistory,
        private readonly AdminGroupPageAccessService $pageAccess,
    ) {
    }

    /**
     * Get filtered groups with permission-based access control
     * Includes proper caching with user scope
     * Uses RoleDataAccessRepository optimized methods
     *
     * @return array<string, mixed>
     */
    public function getFilteredGroups(int $userId, int $page = 1, int $pageSize = 20, ?string $search = null, ?string $sort = null, string $sortDirection = 'asc', DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        if ($page < 1) $page = 1;
        if ($pageSize < 1 || $pageSize > 100) $pageSize = 20;
        if (!in_array($sortDirection, ['asc', 'desc'])) $sortDirection = 'asc';

        // Create cache key based on user and parameters
        $cacheKey = "filtered_groups_{$userId}_{$page}_{$pageSize}_" . md5(($search ?? '') . ($sort ?? '') . $sortDirection . $deleted->value);

        $result = $this->cache
            ->withCategory(CacheService::CATEGORY_GROUPS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getList(
                $cacheKey,
                fn() => $this->fetchFilteredGroupsFromRepository($userId, $page, $pageSize, $search, $sort, $sortDirection, $deleted)
            );

        return $this->withCallerGroupFlags($this->asAssocArray($result), $userId);
    }

    /**
     * Rule 4.11: tell the client per group what the caller may do, so a view-only
     * grant draws no Edit or Delete control. `can_update` / `can_delete` need the
     * route right (admin.group.update / admin.group.delete) and the matching grant
     * bit on this group; the superuser holds both. Read from the caller's holdings
     * (loaded once per request), after the cached list, so a grant change shows at once.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function withCallerGroupFlags(array $result, int $callerId): array
    {
        $resourceTypeId = $this->lookupService->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_GROUP
        );
        $mayUpdateByRoute = $this->callerHoldings->holdsPermission($callerId, self::PERM_GROUP_UPDATE);
        $mayDeleteByRoute = $this->callerHoldings->holdsPermission($callerId, self::PERM_GROUP_DELETE);

        $groups = [];
        foreach ($this->asArray($result['groups'] ?? null) as $row) {
            $group = $this->asAssocArray($row);
            $groupId = $this->asInt($group['id'] ?? 0);
            $group['can_update'] = $resourceTypeId !== null && $mayUpdateByRoute
                && $this->callerHoldings->holdsGrantBits(
                    $callerId,
                    $resourceTypeId,
                    $groupId,
                    DataAccessSecurityService::PERMISSION_UPDATE
                );
            $group['can_delete'] = $resourceTypeId !== null && $mayDeleteByRoute
                && $this->callerHoldings->holdsGrantBits(
                    $callerId,
                    $resourceTypeId,
                    $groupId,
                    DataAccessSecurityService::PERMISSION_DELETE
                );
            $groups[] = $group;
        }
        $result['groups'] = $groups;

        return $result;
    }

    /**
     * Check if user can access a specific group for a given permission
     */
    public function canAccessGroup(int $userId, int $groupId, int $permission): bool
    {
        return $this->dataAccessSecurityService->hasPermission(
            $userId,
            LookupService::RESOURCE_TYPES_GROUP,
            $groupId,
            $permission
        );
    }

    /**
     * Fetch filtered groups from repository with permission checking
     * Uses RoleDataAccessRepository optimized SQL queries with pagination
     *
     * @return array<string, mixed>
     */
    private function fetchFilteredGroupsFromRepository(int $userId, int $page, int $pageSize, ?string $search, ?string $sort, string $sortDirection, DeletedFilter $deleted): array
    {
        // Get resource type ID for groups
        $resourceTypeId = $this->lookupService->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_GROUP
        );

        if (!$resourceTypeId) {
            return [
                'groups' => [],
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

        // Check if user is admin
        $isAdmin = $this->dataAccessSecurityService->userHasAdminRole($userId);

        // Use repository method for accessible groups (admin or filtered)
        return $this->roleDataAccessRepository->getAccessibleGroupsForUser($userId, $resourceTypeId, $page, $pageSize, $search, $sort, $sortDirection, $isAdmin, $deleted);
    }

    /**
     * Get single group by ID with full details including ACLs and entity scope caching
     *
     * @return array<string, mixed>
     */
    public function getGroupById(int $groupId): array
    {
        $cacheKey = "group_{$groupId}";

        return $this->cache
            ->withCategory(CacheService::CATEGORY_GROUPS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_GROUP, $groupId)
            ->getItem($cacheKey, function () use ($groupId) {
                $group = $this->entityManager->getRepository(Group::class)->find($groupId);
                if (!$group || $group->isDeleted()) {
                    throw ServiceException::withText('group_not_found', 'Group not found', Response::HTTP_NOT_FOUND);
                }
                return $this->formatGroupForDetail($group);
            });
    }

    /**
     * Create new group
     *
     * @param array<string, mixed> $groupData
     * @return array<string, mixed>
     */
    public function createGroup(array $groupData): array
    {
        $changedPageIds = [];
        $groupScope = null;
        $this->entityManager->beginTransaction();

        try {
            $this->validateGroupData($groupData);

            $group = new Group();
            $group->setName($this->asString($groupData['name']));
            $group->setDescription($this->asString($groupData['description'] ?? ''));
            $group->setRequires2fa((bool) ($groupData['requires_2fa'] ?? false));
            $group->setAddToNewPages((bool) ($groupData['add_to_new_pages'] ?? false));
            $group->setTrackActivity((bool) ($groupData['track_activity'] ?? false));

            $this->entityManager->persist($group);
            $this->entityManager->flush();

            // The group's first state (settings and the pages it sees) is its first `group` revision.
            $groupScope = $this->recorder->begin($this->groupAdapter, (int) $group->getId(), []);

            // Create initial ACLs if provided
            if (isset($groupData['acls']) && is_array($groupData['acls'])) {
                $changedPageIds = $this->pageAccess->updateGroupAclsInternal($group, $groupData['acls']);
            }

            // Whoever creates an item can manage it (rule 6b): the caller's roles that
            // hold admin.group.create get full data-access on the new group (the
            // admin role is never stored), in the same transaction.
            $this->creatorGrants->grantCallerRolesHolding(
                'admin.group.create',
                LookupService::RESOURCE_TYPES_GROUP,
                (int) $group->getId(),
            );

            $this->recorder->finish($groupScope, new RevisionWrite());

            // Log transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'groups',
                $group->getId(),
                $group,
                'Group created: ' . $group->getName()
            );

            $this->entityManager->commit();

            // Invalidate cache after create
            $this->cache
                ->withCategory(CacheService::CATEGORY_GROUPS)
                ->invalidateAllListsInCategory();

            // If initial ACLs were assigned, invalidate per-user ACL caches for
            // any users in this group (usually none on create, but covered for
            // safety in case the group was pre-populated).
            if (isset($groupData['acls']) && is_array($groupData['acls'])) {
                $this->pageAccess->invalidateGroupAclCaches($group, $changedPageIds);
            }

            return $this->formatGroupForDetail($group);
        } catch (\Throwable $e) {
            if ($groupScope !== null) {
                $this->recorder->abandon($groupScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Update existing group
     *
     * @param array<string, mixed> $groupData
     * @return array<string, mixed>
     */
    public function updateGroup(int $userId, int $groupId, array $groupData): array
    {
        // Check permission before any operations
        if (!$this->canAccessGroup($userId, $groupId, DataAccessSecurityService::PERMISSION_UPDATE)) {
            throw ServiceException::withText('access_denied', 'Insufficient permissions to update group', Response::HTTP_FORBIDDEN);
        }

        $changedPageIds = [];
        $groupScope = null;
        $this->entityManager->beginTransaction();

        try {
            $group = $this->entityManager->getRepository(Group::class)->find($groupId);
            if (!$group || $group->isDeleted()) {
                throw ServiceException::withText('group_not_found', 'Group not found', Response::HTTP_NOT_FOUND);
            }

            $groupScope = $this->recorder->begin($this->groupAdapter, $groupId);

            if (isset($groupData['description'])) {
                $group->setDescription($this->asString($groupData['description']));
            }
            if (isset($groupData['requires_2fa'])) {
                $group->setRequires2fa((bool) $groupData['requires_2fa']);
            }
            if (isset($groupData['add_to_new_pages'])) {
                $group->setAddToNewPages((bool) $groupData['add_to_new_pages']);
            }
            if (isset($groupData['track_activity'])) {
                $group->setTrackActivity((bool) $groupData['track_activity']);
            }

            $this->entityManager->flush();

            // Update ACLs if provided
            if (isset($groupData['acls']) && is_array($groupData['acls'])) {
                $changedPageIds = $this->pageAccess->updateGroupAclsInternal($group, $groupData['acls']);
            }

            $this->recorder->finish($groupScope, new RevisionWrite());

            // Log transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'groups',
                $group->getId(),
                $group,
                'Group updated: ' . $group->getName()
            );

            $this->entityManager->commit();

            // Invalidate entity-scoped cache for this specific group
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_GROUP, $groupId);
            $this->cache
                ->withCategory(CacheService::CATEGORY_GROUPS)
                ->invalidateAllListsInCategory();
            
            $this->cache
                ->withCategory(CacheService::CATEGORY_PERMISSIONS)
                ->invalidateAllListsInCategory();

            // If ACLs were updated, also invalidate the per-user ACL caches
            // for every user in this group so page permissions reflect the
            // new rules immediately.
            if (isset($groupData['acls']) && is_array($groupData['acls'])) {
                $this->pageAccess->invalidateGroupAclCaches($group, $changedPageIds);
            }

            return $this->formatGroupForDetail($group);
        } catch (\Throwable $e) {
            if ($groupScope !== null) {
                $this->recorder->abandon($groupScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Delete a group: it is marked deleted, nothing is removed (rule 5.6c, contract C3).
     *
     * A marked group sees nothing (its page access is not read) and grants nothing; its members keep their
     * membership and the grants on the group stay, so {@see restoreGroup()} brings back exactly what it was. A group
     * with members can be deleted: the memberships are history, not a reason to refuse.
     *
     * @throws ServiceException 403 without the delete grant, 404 when the group does not exist or is marked already
     */
    public function deleteGroup(int $userId, int $groupId): void
    {
        // Check permission before any operations
        if (!$this->canAccessGroup($userId, $groupId, DataAccessSecurityService::PERMISSION_DELETE)) {
            throw ServiceException::withText('access_denied', 'Insufficient permissions to delete group', Response::HTTP_FORBIDDEN);
        }

        $groupScope = null;
        $this->entityManager->beginTransaction();

        try {
            $group = $this->entityManager->getRepository(Group::class)->find($groupId);
            if (!$group || $group->isDeleted()) {
                throw ServiceException::withText('group_not_found', 'Group not found', Response::HTTP_NOT_FOUND);
            }

            $groupScope = $this->recorder->begin($this->groupAdapter, $groupId);
            $seenPageIds = $this->pageAccess->currentSelectPageIds($group);
            $name = (string) $group->getName();

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'groups',
                $groupId,
                false,
                'Group marked deleted: ' . $name
            );

            $this->deletedMarker->mark('groups', $groupId, $userId);
            $this->recorder->finish($groupScope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED,
                transactionId: $transaction->getId(),
                force: true,
            ));
            $this->entityManager->refresh($group);

            $this->entityManager->commit();

            $this->invalidateAfterDeletedChange($group, $seenPageIds);
        } catch (\Throwable $e) {
            if ($groupScope !== null) {
                $this->recorder->abandon($groupScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Restore a group that was marked deleted: it sees and grants again, with its members.
     *
     * Needs the delete grant on the group (the grants stayed while it was marked). A live group that holds the
     * name blocks it: `409 name_taken`.
     *
     * @throws ServiceException 403 without the delete grant, 404 when the group does not exist or is not deleted
     * @throws NameTakenException when a live group holds the name
     */
    public function restoreGroup(int $userId, int $groupId): void
    {
        if (!$this->canAccessGroup($userId, $groupId, DataAccessSecurityService::PERMISSION_DELETE)) {
            throw ServiceException::withText('access_denied', 'Insufficient permissions to restore group', Response::HTTP_FORBIDDEN);
        }

        $groupScope = null;
        $this->entityManager->beginTransaction();

        try {
            $group = $this->entityManager->getRepository(Group::class)->find($groupId);
            if (!$group || !$group->isDeleted()) {
                throw ServiceException::withText('group_not_found', 'Group not found', Response::HTTP_NOT_FOUND);
            }

            $name = (string) $group->getName();
            if ($this->liveGroupIdByName($name, $groupId) !== null) {
                throw new NameTakenException('group', $name);
            }

            $groupScope = $this->recorder->begin($this->groupAdapter, $groupId);
            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'groups',
                $groupId,
                false,
                'Group restored: ' . $name
            );

            $this->deletedMarker->restore('groups', $groupId);
            $this->recorder->finish($groupScope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_RESTORE,
                transactionId: $transaction->getId(),
                force: true,
            ));
            $this->entityManager->refresh($group);

            $this->entityManager->commit();

            $this->invalidateAfterDeletedChange($group, $this->pageAccess->currentSelectPageIds($group));
        } catch (\Throwable $e) {
            if ($groupScope !== null) {
                $this->recorder->abandon($groupScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * The history of a group (kind `group`: name, description, flags and the pages it sees), newest first. A group
     * marked deleted keeps its history.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     * @throws ServiceException 404 when the group does not exist
     */
    public function getGroupHistory(int $groupId, int $page = 1, int $pageSize = 20): array
    {
        if (!$this->entityManager->getRepository(Group::class)->find($groupId)) {
            throw ServiceException::withText('group_not_found', 'Group not found', Response::HTTP_NOT_FOUND);
        }

        return $this->revisionHistory->page(GroupRevisionAdapter::KIND, $groupId, $page, $pageSize);
    }

    /**
     * The id of the live group with this name (other than `$exceptId`), null when the name is free.
     */
    private function liveGroupIdByName(string $name, ?int $exceptId = null): ?int
    {
        $id = $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM `groups` WHERE name = :name AND deleted_at IS NULL AND id <> :except LIMIT 1',
            ['name' => $name, 'except' => $exceptId ?? 0],
        );

        return $id === false ? null : $this->asInt($id);
    }

    /**
     * What a group that is marked deleted or restored changes for everyone: the entity cache, the lists, the
     * permission lists, the members' access and the live-sync clients.
     *
     * @param list<int> $pageIds the pages the group sees
     */
    private function invalidateAfterDeletedChange(Group $group, array $pageIds): void
    {
        $groupId = (int) $group->getId();
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_GROUP, $groupId);
        $this->cache
            ->withCategory(CacheService::CATEGORY_GROUPS)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();
        $this->pageAccess->invalidateGroupAclCaches($group, $pageIds);
    }

    /**
     * Format group for detail view
     *
     * @return array<string, mixed>
     */
    private function formatGroupForDetail(Group $group): array
    {
        $acls = $this->pageAccess->getGroupAcls((int) $group->getId());

        return [
            'id' => $group->getId(),
            'name' => $group->getName(),
            'description' => $group->getDescription(),
            'requires_2fa' => $group->isRequires2fa(),
            'add_to_new_pages' => $group->isAddToNewPages(),
            'track_activity' => $group->isTrackActivity(),
            'users_count' => $group->getUsersGroups()->count(),
            'users' => array_map(function (UsersGroup $ug) {
                $user = $ug->getUser();
                return [
                    'id' => $user?->getId(),
                    'email' => $user?->getEmail(),
                    'name' => $user?->getName()
                ];
            }, $group->getUsersGroups()->toArray()),
            'acls' => $acls
        ];
    }

    /**
     * Validate group data
     *
     * @param array<string, mixed> $data
     */
    private function validateGroupData(array $data): void
    {
        if (empty($data['name'])) {
            throw ServiceException::withText('group_name_required', 'Group name is required', Response::HTTP_BAD_REQUEST);
        }

        // Check for duplicate name: a group marked deleted does not hold its name
        if ($this->liveGroupIdByName($this->asString($data['name'])) !== null) {
            throw ServiceException::withText('group_name_taken', 'Group name already exists', Response::HTTP_CONFLICT);
        }
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\Group;
use App\Entity\PageAclGroup;
use App\Entity\Page;
use App\Entity\UsersGroup;
use App\Repository\RoleDataAccessRepository;
use App\Exception\NameTakenException;
use App\Service\Core\DeletedFilter;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\BaseService;
use App\Service\Core\TransactionService;
use App\Service\Cache\Core\CacheService;
use App\Service\Revision\Kind\GroupRevisionAdapter;
use App\Service\Revision\Kind\PageAccessRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionScope;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\CreatorGrantService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNoticeService;
use App\Exception\ServiceException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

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
        private readonly ChangeNoticeService $notices,
        private readonly RevisionRecorder $recorder,
        private readonly GroupRevisionAdapter $groupAdapter,
        private readonly PageAccessRevisionAdapter $pageAccessAdapter,
        private readonly DeletedMarker $deletedMarker,
        private readonly RevisionHistoryService $revisionHistory,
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
                    throw new ServiceException('Group not found', Response::HTTP_NOT_FOUND);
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

            $this->entityManager->persist($group);
            $this->entityManager->flush();

            // The group's first state (settings and the pages it sees) is its first `group` revision.
            $groupScope = $this->recorder->begin($this->groupAdapter, (int) $group->getId(), []);

            // Create initial ACLs if provided
            if (isset($groupData['acls']) && is_array($groupData['acls'])) {
                $changedPageIds = $this->updateGroupAclsInternal($group, $groupData['acls']);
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
                $this->invalidateGroupAclCaches($group, $changedPageIds);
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
            throw new ServiceException('Insufficient permissions to update group', Response::HTTP_FORBIDDEN);
        }

        $changedPageIds = [];
        $groupScope = null;
        $this->entityManager->beginTransaction();

        try {
            $group = $this->entityManager->getRepository(Group::class)->find($groupId);
            if (!$group || $group->isDeleted()) {
                throw new ServiceException('Group not found', Response::HTTP_NOT_FOUND);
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

            $this->entityManager->flush();

            // Update ACLs if provided
            if (isset($groupData['acls']) && is_array($groupData['acls'])) {
                $changedPageIds = $this->updateGroupAclsInternal($group, $groupData['acls']);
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
                $this->invalidateGroupAclCaches($group, $changedPageIds);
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
            throw new ServiceException('Insufficient permissions to delete group', Response::HTTP_FORBIDDEN);
        }

        $groupScope = null;
        $this->entityManager->beginTransaction();

        try {
            $group = $this->entityManager->getRepository(Group::class)->find($groupId);
            if (!$group || $group->isDeleted()) {
                throw new ServiceException('Group not found', Response::HTTP_NOT_FOUND);
            }

            $groupScope = $this->recorder->begin($this->groupAdapter, $groupId);
            $seenPageIds = $this->currentSelectPageIds($group);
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
            throw new ServiceException('Insufficient permissions to restore group', Response::HTTP_FORBIDDEN);
        }

        $groupScope = null;
        $this->entityManager->beginTransaction();

        try {
            $group = $this->entityManager->getRepository(Group::class)->find($groupId);
            if (!$group || !$group->isDeleted()) {
                throw new ServiceException('Group not found', Response::HTTP_NOT_FOUND);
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

            $this->invalidateAfterDeletedChange($group, $this->currentSelectPageIds($group));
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
            throw new ServiceException('Group not found', Response::HTTP_NOT_FOUND);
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
        $this->invalidateGroupAclCaches($group, $pageIds);
    }

    /**
     * Get group ACLs with entity scope caching
     *
     * @return list<array<string, mixed>>
     */
    public function getGroupAcls(int $groupId): array
    {
        $cacheKey = "group_acls_{$groupId}";

        return $this->cache
            ->withCategory(CacheService::CATEGORY_GROUPS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_GROUP, $groupId)
            ->getItem($cacheKey, function () use ($groupId) {
                $group = $this->entityManager->getRepository(Group::class)->find($groupId);
                if (!$group || $group->isDeleted()) {
                    throw new ServiceException('Group not found', Response::HTTP_NOT_FOUND);
                }

                /** @var list<PageAclGroup> $acls */
                $acls = $this->entityManager->getRepository(PageAclGroup::class)
                    ->createQueryBuilder('ag')
                    ->select('ag, p')
                    ->leftJoin('ag.page', 'p')
                    ->where('ag.group = :group')
                    ->setParameter('group', $group)
                    ->orderBy('p.keyword', 'asc')
                    ->getQuery()
                    ->getResult();

                return array_map([$this, 'formatAclForResponse'], $acls);
            });
    }

    /**
     * Update group ACLs (bulk update).
     *
     * Rule 4.6g: a non-superuser needs update on the group and on every page
     * whose visibility is added or removed; unchanged rows need nothing.
     * Checks run before the write transaction.
     *
     * @param list<array<string, mixed>> $aclsData
     * @return list<array<string, mixed>>
     */
    public function updateGroupAcls(int $callerUserId, int $groupId, array $aclsData): array
    {
        $group = $this->entityManager->getRepository(Group::class)->find($groupId);
        if (!$group || $group->isDeleted()) {
            throw new ServiceException('Group not found', Response::HTTP_NOT_FOUND);
        }

        $this->assertMayChangeGroupPageVisibility($callerUserId, $group, $aclsData);

        $groupScope = null;
        $this->entityManager->beginTransaction();

        try {
            $groupScope = $this->recorder->begin($this->groupAdapter, $groupId);
            $changedPageIds = $this->updateGroupAclsInternal($group, $aclsData);
            $this->recorder->finish($groupScope, new RevisionWrite());

            // Log transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'page_acl_groups',
                $group->getId(),
                false,
                'Group ACLs updated: ' . $group->getName() . ' (' . count($aclsData) . ' ACLs)'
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

            // Invalidate per-user ACL caches for every member of this group.
            // ACLService::hasAccess caches under ENTITY_SCOPE_USER, so bumping
            // only the group scope is not enough to refresh member permissions.
            $this->invalidateGroupAclCaches($group, $changedPageIds);

            return $this->getGroupAcls($groupId);
        } catch (\Throwable $e) {
            if ($groupScope !== null) {
                $this->recorder->abandon($groupScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }


    /**
     * Format group for detail view
     *
     * @return array<string, mixed>
     */
    private function formatGroupForDetail(Group $group): array
    {
        $acls = $this->getGroupAcls((int) $group->getId());

        return [
            'id' => $group->getId(),
            'name' => $group->getName(),
            'description' => $group->getDescription(),
            'requires_2fa' => $group->isRequires2fa(),
            'add_to_new_pages' => $group->isAddToNewPages(),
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
     * Format ACL for response
     *
     * @return array<string, mixed>
     */
    private function formatAclForResponse(PageAclGroup $acl): array
    {
        return [
            'page_id' => $acl->getPage()?->getId(),
            'page_keyword' => $acl->getPage()?->getKeyword(),
            'page_url' => $acl->getPage()?->getUrl(),
            'acl_select' => $acl->getAclSelect(),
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
            throw new ServiceException('Group name is required', Response::HTTP_BAD_REQUEST);
        }

        // Check for duplicate name: a group marked deleted does not hold its name
        if ($this->liveGroupIdByName($this->asString($data['name'])) !== null) {
            throw new ServiceException('Group name already exists', Response::HTTP_CONFLICT);
        }
    }

    /**
     * Validate ACL data
     */
    private function validateAclData(mixed $data): void
    {
        if (!is_array($data) || !isset($data['page_id']) || !is_numeric($data['page_id'])) {
            throw new ServiceException('Valid page_id is required for ACL', Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Rule 4.6g: changing which pages a group sees needs update on the group
     * and update on every page whose visibility is added or removed.
     *
     * @param list<array<string, mixed>> $aclsData
     */
    private function assertMayChangeGroupPageVisibility(int $callerUserId, Group $group, array $aclsData): void
    {
        if ($this->dataAccessSecurityService->userHasAdminRole($callerUserId)) {
            return;
        }

        $groupId = (int) $group->getId();
        if (!$this->dataAccessSecurityService->hasPermission(
            $callerUserId,
            LookupService::RESOURCE_TYPES_GROUP,
            $groupId,
            DataAccessSecurityService::PERMISSION_UPDATE
        )) {
            throw new ServiceException(
                'Access denied: you need update on group ' . $groupId . '.',
                Response::HTTP_FORBIDDEN
            );
        }

        foreach ($aclsData as $aclData) {
            $this->validateAclData($aclData);
        }

        $currentSelectIds = $this->currentSelectPageIds($group);
        $desiredSelectIds = $this->desiredSelectPageIds($aclsData);
        $changedPageIds = array_values(array_unique(array_merge(
            array_diff($desiredSelectIds, $currentSelectIds),
            array_diff($currentSelectIds, $desiredSelectIds)
        )));
        sort($changedPageIds);

        $missingPageIds = [];
        foreach ($changedPageIds as $pageId) {
            if (!$this->dataAccessSecurityService->hasPermission(
                $callerUserId,
                LookupService::RESOURCE_TYPES_PAGES,
                $pageId,
                DataAccessSecurityService::PERMISSION_UPDATE
            )) {
                $missingPageIds[] = $pageId;
            }
        }

        if ($missingPageIds !== []) {
            throw new ServiceException(
                'Access denied: you need update on page ' . implode(', ', $missingPageIds) . ' to change who sees it.',
                Response::HTTP_FORBIDDEN
            );
        }
    }

    /**
     * Page ids this group can currently see (acl_select true).
     *
     * @return list<int>
     */
    private function currentSelectPageIds(Group $group): array
    {
        /** @var list<PageAclGroup> $acls */
        $acls = $this->entityManager->getRepository(PageAclGroup::class)->findBy(['group' => $group]);
        $ids = [];
        foreach ($acls as $acl) {
            if (!$acl->getAclSelect()) {
                continue;
            }
            $page = $acl->getPage();
            if ($page === null || $page->getId() === null) {
                continue;
            }
            $ids[] = (int) $page->getId();
        }

        return $ids;
    }

    /**
     * Page ids the request would leave visible (acl_select true; false omitted).
     *
     * @param array<array-key, mixed> $aclsData
     * @return list<int>
     */
    private function desiredSelectPageIds(array $aclsData): array
    {
        $ids = [];
        foreach ($aclsData as $aclData) {
            if (!is_array($aclData)) {
                // validateAclData has already refused such a row; nothing to count here.
                continue;
            }
            // Same rule as updateGroupAclsInternal: false means omit.
            if (!(bool) ($aclData['acl_select'] ?? true)) {
                continue;
            }
            $ids[] = $this->asInt($aclData['page_id']);
        }

        return $ids;
    }

    /**
     * Internal method to update group ACLs (without transaction handling)
     *
     * Bumps the group's `acl_version` in the same transaction, once, instead of
     * every member's `users.acl_version` (the access stamp folds the group's
     * value in).
     *
     * @param array<array-key, mixed> $aclsData
     * @return list<int> the pages whose visibility for the group was added or removed
     */
    private function updateGroupAclsInternal(Group $group, array $aclsData): array
    {
        foreach ($aclsData as $aclData) {
            $this->validateAclData($aclData);
        }

        // Every page whose visibility for the group changes is one `page_access` revision of that page (F43); the
        // scopes open before the first row changes and close after the last one.
        $currentSelectIds = $this->currentSelectPageIds($group);
        $desiredSelectIds = $this->desiredSelectPageIds($aclsData);
        $touchedPageIds = array_values(array_unique(array_merge(
            array_diff($desiredSelectIds, $currentSelectIds),
            array_diff($currentSelectIds, $desiredSelectIds),
        )));
        sort($touchedPageIds);

        /** @var array<int, RevisionScope> $pageScopes */
        $pageScopes = [];
        try {
            foreach ($touchedPageIds as $touchedPageId) {
                $pageScopes[$touchedPageId] = $this->recorder->begin($this->pageAccessAdapter, $touchedPageId);
            }

            $changed = $this->applyGroupAcls($group, $aclsData);

            foreach ($pageScopes as $pageScope) {
                $this->recorder->finish($pageScope, new RevisionWrite());
            }
        } catch (\Throwable $e) {
            foreach ($pageScopes as $pageScope) {
                $this->recorder->abandon($pageScope);
            }
            throw $e;
        }

        return $changed;
    }

    /**
     * @param array<array-key, mixed> $aclsData
     * @return list<int> the pages whose visibility for the group was added or removed
     */
    private function applyGroupAcls(Group $group, array $aclsData): array
    {
        // First, remove all existing ACL permissions for this group
        $existingAcls = $this->entityManager->getRepository(PageAclGroup::class)
            ->findBy(['group' => $group]);

        $before = [];
        foreach ($existingAcls as $existingAcl) {
            $existingPageId = $existingAcl->getPage()?->getId();
            if ($existingAcl->getAclSelect() && $existingPageId !== null) {
                $before[$existingPageId] = true;
            }
            $this->entityManager->remove($existingAcl);
        }
        $after = [];

        // Flush the deletions first to avoid constraint violations
        $this->entityManager->flush();

        // Then, add only the ACL permissions that are passed in the request
        if (!empty($aclsData)) {
            // Validate all ACL data first
            foreach ($aclsData as $aclData) {
                $this->validateAclData($aclData);
            }

            // Batch load all pages in one query to avoid N+1.
            // All rows are arrays at this point (validateAclData enforces it).
            $pageIds = [];
            foreach ($aclsData as $aclData) {
                if (is_array($aclData)) {
                    $pageIds[] = $aclData['page_id'] ?? null;
                }
            }
            /** @var list<Page> $pages */
            $pages = $this->entityManager->getRepository(Page::class)
                ->createQueryBuilder('p')
                ->where('p.id IN (:pageIds)')
                ->setParameter('pageIds', $pageIds)
                ->getQuery()
                ->getResult();

            // Create a map for quick lookup
            $pageMap = [];
            foreach ($pages as $page) {
                $pageMap[(int) $page->getId()] = $page;
            }

            // Create ACLs
            foreach ($aclsData as $aclData) {
                if (!is_array($aclData)) {
                    continue;
                }
                $pageId = $this->asInt($aclData['page_id']);
                if (!isset($pageMap[$pageId])) {
                    throw new ServiceException('Page not found: ' . $pageId, Response::HTTP_NOT_FOUND);
                }

                // A row means "can see". Omitting the page from the list removes
                // access; acl_select:false is treated the same as omitting.
                if (!(bool) ($aclData['acl_select'] ?? true)) {
                    continue;
                }

                $acl = new PageAclGroup();
                $acl->setGroup($group);
                $acl->setPage($pageMap[$pageId]);
                $acl->setAclSelect(true);
                $after[$pageId] = true;

                $this->entityManager->persist($acl);
            }
        }

        // One bump for the whole group (live sync): members notice through the
        // access stamp, not through a write per member.
        $group->bumpAclVersion();

        // Flush the insertions
        $this->entityManager->flush();

        $changed = array_keys(array_diff_key($before, $after) + array_diff_key($after, $before));
        sort($changed);

        return $changed;
    }

    /**
     * After a group's page ACL changed (committed): clear the per-user ACL
     * caches of its members and tell the group (live sync).
     *
     * ACLService::hasAccess reads ACL rows cached under ENTITY_SCOPE_USER in the
     * PERMISSIONS category, so each member's user scope is still cleared (a cache
     * rule). What no longer happens is a `users.acl_version` bump and a write
     * per member: the group's own `acl_version` was bumped in the transaction and
     * one notice goes to the group topic.
     *
     * @param list<int> $changedPageIds pages whose visibility for the group changed
     */
    private function invalidateGroupAclCaches(Group $group, array $changedPageIds = []): void
    {
        $groupId = (int) $group->getId();

        $memberUserIds = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id_users FROM rel_groups_users WHERE id_groups = :group',
            ['group' => $groupId],
            ['group' => \Doctrine\DBAL\ParameterType::INTEGER],
        ));

        if ($memberUserIds !== []) {
            // Clearing the user entity scope invalidates every cache entry scoped
            // to that user across all categories (ACLService::hasAccess keys its
            // results under ENTITY_SCOPE_USER, so this is the key step).
            $this->cache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_USER, $memberUserIds);
        }

        // Lists in the users/permissions categories may also be stale.
        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();
        $this->cache
            ->withCategory(CacheService::CATEGORY_PERMISSIONS)
            ->invalidateAllListsInCategory();

        $this->notices->groupAclChanged($groupId, $changedPageIds);
    }
}
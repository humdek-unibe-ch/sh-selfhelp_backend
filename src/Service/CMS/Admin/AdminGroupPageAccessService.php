<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Group;
use App\Entity\Page;
use App\Entity\PageAclGroup;
use App\Exception\ServiceException;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\GroupRevisionAdapter;
use App\Service\Revision\Kind\PageAccessRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionScope;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pages a group sees (rule 4.6g): read the page ACLs of a group, replace them, and clear the caches of its members
 * afterwards. Changing them needs update on the group and on every page whose visibility is added or removed; the check
 * runs before the write transaction opens. Each page whose visibility changes is one `page_access` revision of that
 * page (F43). {@see AdminGroupService} uses the same steps when a group is created or updated with page ACLs.
 */
class AdminGroupPageAccessService extends BaseService
{
    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly ChangeNoticeService $notices,
        private readonly RevisionRecorder $recorder,
        private readonly GroupRevisionAdapter $groupAdapter,
        private readonly PageAccessRevisionAdapter $pageAccessAdapter,
    ) {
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
                    throw ServiceException::withText('group_not_found', 'Group not found', Response::HTTP_NOT_FOUND);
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
            throw ServiceException::withText('group_not_found', 'Group not found', Response::HTTP_NOT_FOUND);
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
     * Validate ACL data
     */
    private function validateAclData(mixed $data): void
    {
        if (!is_array($data) || !isset($data['page_id']) || !is_numeric($data['page_id'])) {
            throw ServiceException::withText('page_id_required', 'Valid page_id is required for ACL', Response::HTTP_BAD_REQUEST);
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
            throw ServiceException::withText(
                'access_denied',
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
            throw ServiceException::withText(
                'access_denied',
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
    public function currentSelectPageIds(Group $group): array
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
    public function updateGroupAclsInternal(Group $group, array $aclsData): array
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
                    throw ServiceException::withText('page_not_found', 'Page not found: ' . $pageId, Response::HTTP_NOT_FOUND);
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
    public function invalidateGroupAclCaches(Group $group, array $changedPageIds = []): void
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

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Permission;
use App\Entity\Role;
use App\Exception\ServiceException;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\RoleRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\CallerHoldingsService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The permissions of one role (rule 4.6f): read them, add, remove or replace them. Every write checks first that the caller
 * holds what it gives ({@see AdminRoleGuard}), runs in one transaction with the role's revision and its transaction-log
 * row, and clears the holders' caches after the commit ({@see AdminRoleCacheInvalidator}). {@see AdminRoleService} uses
 * the same steps when a role is created or updated with a permission list.
 */
class AdminRolePermissionService extends BaseService
{
    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly CallerHoldingsService $callerHoldings,
        private readonly RevisionRecorder $recorder,
        private readonly RoleRevisionAdapter $roleAdapter,
        private readonly AdminRoleGuard $guard,
        private readonly AdminRoleCacheInvalidator $invalidator,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getRolePermissions(int $roleId): array
    {
        $cacheKey = "role_permissions_{$roleId}";
        return $this->cache
            ->withCategory(CacheService::CATEGORY_ROLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_ROLE, $roleId)
            ->getItem($cacheKey, function () use ($roleId) {
                $role = $this->entityManager->getRepository(Role::class)->find($roleId);
                if (!$role || $role->isDeleted()) {
                    throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
                }

                return array_map(AdminPermissionCatalogService::formatPermissionForResponse(...), $role->getPermissions()->toArray());
            });
    }

    /**
     * @param list<int> $permissionIds
     * @return array<int, array<string, mixed>>
     */
    public function addPermissionsToRole(int $callerId, int $roleId, array $permissionIds): array
    {
        $roleScope = null;
        $this->entityManager->beginTransaction();

        try {
            $role = $this->entityManager->getRepository(Role::class)->find($roleId);
            if (!$role || $role->isDeleted()) {
                throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
            }

            $this->guard->assertMayMutateRole($callerId, $role);
            $roleScope = $this->recorder->begin($this->roleAdapter, $roleId);

            $merged = array_values(array_unique(array_merge(
                $this->currentPermissionIds($role),
                $permissionIds
            )));
            $normalized = $this->normalizePermissionIdsForWrite($merged, $this->currentPermissionIds($role), false);
            $this->guard->assertMayGivePermissions($callerId, $this->namesOfPermissionIds($normalized));
            $this->guard->assertMayGiveGrants($callerId, $this->callerHoldings->roleGrantSnapshots($roleId));

            $this->replaceRolePermissionsInternal($role, $normalized);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'roles',
                $role->getId(),
                false,
                'Permissions added to role: ' . $role->getName() . ' (Permission IDs: ' . implode(', ', $permissionIds) . ')'
            );
            $this->recorder->finish($roleScope, new RevisionWrite(transactionId: $transaction->getId()));

            $this->entityManager->commit();

            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ROLE, $roleId);
            $this->cache
                ->withCategory(CacheService::CATEGORY_ROLES)
                ->invalidateAllListsInCategory();
            $this->invalidator->invalidateUsersWithRole($roleId);

            return $this->getRolePermissions($roleId);
        } catch (\Throwable $e) {
            if ($roleScope !== null) {
                $this->recorder->abandon($roleScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * @param list<int> $permissionIds
     * @return array<int, array<string, mixed>>
     */
    public function removePermissionsFromRole(int $callerId, int $roleId, array $permissionIds): array
    {
        $roleScope = null;
        $this->entityManager->beginTransaction();

        try {
            $role = $this->entityManager->getRepository(Role::class)->find($roleId);
            if (!$role || $role->isDeleted()) {
                throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
            }

            $this->guard->assertMayMutateRole($callerId, $role);
            $roleScope = $this->recorder->begin($this->roleAdapter, $roleId);

            $removeIds = $this->expandReadRemovals($role, $permissionIds);
            $remaining = array_values(array_diff($this->currentPermissionIds($role), $removeIds));
            $normalized = $this->normalizePermissionIdsForWrite($remaining, $this->currentPermissionIds($role), false);
            $this->guard->assertMayGivePermissions($callerId, $this->namesOfPermissionIds($normalized));
            $this->guard->assertMayGiveGrants($callerId, $this->callerHoldings->roleGrantSnapshots($roleId));

            $this->replaceRolePermissionsInternal($role, $normalized);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'roles',
                $role->getId(),
                false,
                'Permissions removed from role: ' . $role->getName() . ' (Permission IDs: ' . implode(', ', $permissionIds) . ')'
            );
            $this->recorder->finish($roleScope, new RevisionWrite(transactionId: $transaction->getId()));

            $this->entityManager->commit();

            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ROLE, $roleId);
            $this->cache
                ->withCategory(CacheService::CATEGORY_ROLES)
                ->invalidateAllListsInCategory();
            $this->invalidator->invalidateUsersWithRole($roleId);

            return $this->getRolePermissions($roleId);
        } catch (\Throwable $e) {
            if ($roleScope !== null) {
                $this->recorder->abandon($roleScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Replace a role's permissions with `$permissionIds` (normalized), after checking that the caller may give each
     * permission and every grant the role holds. Runs inside the caller's transaction.
     *
     * @param list<int> $permissionIds
     */
    public function replacePermissionsAsCaller(int $callerId, int $roleId, Role $role, array $permissionIds): void
    {
        $normalized = $this->normalizePermissionIdsForWrite($permissionIds, $this->currentPermissionIds($role), true);
        $this->guard->assertMayGivePermissions($callerId, $this->namesOfPermissionIds($normalized));
        $this->guard->assertMayGiveGrants($callerId, $this->callerHoldings->roleGrantSnapshots($roleId));
        $this->replaceRolePermissionsInternal($role, $normalized);
    }

    /**
     * @param list<int> $permissionIds
     * @return array<int, array<string, mixed>>
     */
    public function updateRolePermissions(int $callerId, int $roleId, array $permissionIds): array
    {
        $roleScope = null;
        $this->entityManager->beginTransaction();

        try {
            $role = $this->entityManager->getRepository(Role::class)->find($roleId);
            if (!$role || $role->isDeleted()) {
                throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
            }

            $this->guard->assertMayMutateRole($callerId, $role);
            $roleScope = $this->recorder->begin($this->roleAdapter, $roleId);

            $this->replacePermissionsAsCaller($callerId, $roleId, $role, $permissionIds);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'roles',
                $role->getId(),
                false,
                'Role permissions updated: ' . $role->getName() . ' (Permission IDs: ' . implode(', ', $permissionIds) . ')'
            );
            $this->recorder->finish($roleScope, new RevisionWrite(transactionId: $transaction->getId()));

            $this->entityManager->commit();

            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ROLE, $roleId);
            $this->cache
                ->withCategory(CacheService::CATEGORY_ROLES)
                ->invalidateAllListsInCategory();
            $this->invalidator->invalidateUsersWithRole($roleId);

            return $this->getRolePermissions($roleId);
        } catch (\Throwable $e) {
            if ($roleScope !== null) {
                $this->recorder->abandon($roleScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * C2 normaliser: add implied reads; for a replace list that keeps area
     * rights, implied read wins over an omitted `.read`.
     *
     * @param list<int> $permissionIds
     * @param list<int> $previousIds unused for add/create; kept for clarity at call sites
     * @return list<int>
     */
    public function normalizePermissionIdsForWrite(array $permissionIds, array $previousIds, bool $isReplace): array
    {
        unset($previousIds, $isReplace);

        $ids = [];
        foreach ($permissionIds as $id) {
            $permission = $this->callerHoldings->findPermissionById($id);
            if (!$permission instanceof Permission) {
                throw ServiceException::withText('permission_not_found', 'Permission not found: ' . $id, Response::HTTP_NOT_FOUND);
            }
            $ids[$id] = true;
            $implied = $this->callerHoldings->impliedReadOf($permission->getName());
            if ($implied !== null) {
                $impliedPermission = $this->callerHoldings->findPermissionByName($implied);
                if ($impliedPermission instanceof Permission && $impliedPermission->getId() !== null) {
                    $ids[(int) $impliedPermission->getId()] = true;
                }
            }
        }

        return array_map('intval', array_keys($ids));
    }

    /**
     * When removing an area's `.read`, also remove every other right of the area
     * the role holds, that is every permission whose implied read (rule 4.13) is
     * the one being removed: `admin.<area>.*` for core, `<prefix>.<area>.*` of the
     * same plugin for a plugin.
     *
     * @param list<int> $permissionIds
     * @return list<int>
     */
    private function expandReadRemovals(Role $role, array $permissionIds): array
    {
        $remove = [];
        foreach ($permissionIds as $id) {
            $remove[$id] = true;
        }

        $readsToClear = [];
        foreach ($permissionIds as $id) {
            $permission = $this->callerHoldings->findPermissionById($id);
            if (!$permission instanceof Permission) {
                throw ServiceException::withText('permission_not_found', 'Permission not found: ' . $id, Response::HTTP_NOT_FOUND);
            }
            $name = $permission->getName();
            $parts = explode('.', $name);
            if (count($parts) === 3 && $parts[2] === 'read') {
                $readsToClear[$name] = true;
            }
        }

        if ($readsToClear !== []) {
            foreach ($role->getPermissions() as $held) {
                $impliedRead = $this->callerHoldings->impliedReadOf($held->getName());
                if ($impliedRead !== null && isset($readsToClear[$impliedRead]) && $held->getId() !== null) {
                    $remove[(int) $held->getId()] = true;
                }
            }
        }

        return array_map('intval', array_keys($remove));
    }

    /**
     * @return list<int>
     */
    private function currentPermissionIds(Role $role): array
    {
        $ids = [];
        foreach ($role->getPermissions() as $permission) {
            if ($permission->getId() !== null) {
                $ids[] = (int) $permission->getId();
            }
        }

        return $ids;
    }

    /**
     * @param list<int> $permissionIds
     * @return list<string>
     */
    public function namesOfPermissionIds(array $permissionIds): array
    {
        $names = [];
        foreach ($permissionIds as $id) {
            $permission = $this->callerHoldings->findPermissionById($id);
            if ($permission instanceof Permission) {
                $names[] = $permission->getName();
            }
        }

        return $names;
    }

    /**
     * @param list<int> $permissionIds
     */
    public function replaceRolePermissionsInternal(Role $role, array $permissionIds): void
    {
        foreach ($role->getPermissions() as $permission) {
            $role->removePermission($permission);
        }

        foreach ($permissionIds as $permissionId) {
            $permission = $this->callerHoldings->findPermissionById($permissionId);
            if (!$permission instanceof Permission) {
                throw ServiceException::withText('permission_not_found', 'Permission not found: ' . $permissionId, Response::HTTP_NOT_FOUND);
            }
            $role->addPermission($permission);
        }

        // One bump for the whole role (live sync): holders notice through the
        // access stamp, not through a write per holder. Same transaction as the change.
        $role->bumpAclVersion();

        $this->entityManager->flush();
    }

    /**
     * @param array<array-key, mixed> $ids
     * @return list<int>
     */
    public function toIntIdList(array $ids): array
    {
        $result = [];
        foreach ($ids as $id) {
            $result[] = $this->asInt($id);
        }

        return $result;
    }
}

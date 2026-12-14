<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Role;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\RoleRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\CallerHoldingsService;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Roles in the admin panel: list, read, create, update, mark deleted, restore and history. The permissions of a role are
 * {@see AdminRolePermissionService}; the rights checks are {@see AdminRoleGuard}; the caches are
 * {@see AdminRoleCacheInvalidator}; the permission and route catalogs are {@see AdminPermissionCatalogService}.
 */
class AdminRoleService extends BaseService
{
    private const PERM_ROLE_UPDATE = 'admin.role.update';
    private const PERM_ROLE_DELETE = 'admin.role.delete';

    public function __construct(
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly CallerHoldingsService $callerHoldings,
        private readonly RevisionRecorder $recorder,
        private readonly RoleRevisionAdapter $roleAdapter,
        private readonly RevisionHistoryService $revisionHistory,
        private readonly DeletedMarker $deletedMarker,
        private readonly AdminRoleGuard $guard,
        private readonly AdminRoleCacheInvalidator $invalidator,
        private readonly AdminRolePermissionService $permissions,
    ) {
    }

    /**
     * Get roles with pagination, search, and sorting
     *
     * @return array<string, mixed>
     */
    public function getRoles(
        int $callerId,
        int $page = 1,
        int $pageSize = 20,
        ?string $search = null,
        ?string $sort = null,
        ?string $sortDirection = 'asc',
        DeletedFilter $deleted = DeletedFilter::Exclude,
    ): array {
        if ($page < 1) {
            $page = 1;
        }
        if ($pageSize < 1 || $pageSize > 100) {
            $pageSize = 20;
        }
        $sortDirection = in_array($sortDirection, ['asc', 'desc'], true) ? $sortDirection : 'asc';

        $result = $this->fetchRolesFromDatabase($page, $pageSize, $search, $sort, $sortDirection, $deleted);
        $roles = [];
        foreach ($this->asArray($result['roles'] ?? null) as $role) {
            $roles[] = $this->withCallerRoleFlags($this->asAssocArray($role), $callerId);
        }
        $result['roles'] = $roles;

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRolesFromDatabase(int $page, int $pageSize, ?string $search, ?string $sort, string $sortDirection, DeletedFilter $deleted): array
    {
        $cacheKey = "roles_list_{$page}_{$pageSize}_" . md5(($search ?? '') . ($sort ?? '') . $sortDirection . $deleted->value);

        return $this->cache
            ->withCategory(CacheService::CATEGORY_ROLES)
            ->getList(
                $cacheKey,
                function () use ($page, $pageSize, $search, $sort, $sortDirection, $deleted) {
                    $qb = $this->entityManager->getRepository(Role::class)->createQueryBuilder('r');
                    $deleted->applyTo($qb, 'r');

                    $qb->leftJoin('r.permissions', 'p')
                    ->leftJoin('r.users', 'u')
                    ->addSelect('COUNT(DISTINCT p.id) AS HIDDEN permissions_count')
                    ->addSelect('COUNT(DISTINCT u.id) AS HIDDEN users_count')
                    ->groupBy('r.id');

                    if ($search) {
                        $qb->andWhere('(r.name LIKE :search OR r.description LIKE :search)')
                            ->setParameter('search', '%' . $search . '%');
                    }

                    $allowedEntityFields = ['id', 'name', 'description'];
                    $allowedAliasFields = ['permissions_count', 'users_count'];

                    if ($sort && in_array($sort, $allowedEntityFields)) {
                        $qb->orderBy('r.' . $sort, $sortDirection);
                    } elseif ($sort && in_array($sort, $allowedAliasFields)) {
                        $qb->orderBy($sort, $sortDirection);
                    } else {
                        $qb->orderBy('r.name', 'asc');
                    }

                    $countQb = $this->entityManager->getRepository(Role::class)->createQueryBuilder('r');
                    $deleted->applyTo($countQb, 'r');
                    if ($search) {
                        $countQb->andWhere('(r.name LIKE :search OR r.description LIKE :search)')
                            ->setParameter('search', '%' . $search . '%');
                    }
                    $totalCount = (int) $countQb->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();

                    $qb->setFirstResult(($page - 1) * $pageSize)
                        ->setMaxResults($pageSize);

                    /** @var list<Role> $roles */
                    $roles = $qb->getQuery()->getResult();

                    return [
                        'roles' => array_map(fn (Role $role): array => $this->formatRoleForList($role, $deleted), $roles),
                        'pagination' => [
                            'page' => $page,
                            'pageSize' => $pageSize,
                            'totalCount' => $totalCount,
                            'totalPages' => (int) ceil($totalCount / $pageSize),
                            'hasNext' => $page < ceil($totalCount / $pageSize),
                            'hasPrevious' => $page > 1
                        ]
                    ];
                }
            );
    }

    /**
     * @return array<string, mixed>
     */
    public function getRoleById(int $callerId, int $roleId): array
    {
        $cached = $this->fetchRoleDetailCached($roleId);

        return $this->withCallerRoleFlags($cached, $callerId);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRoleDetailCached(int $roleId): array
    {
        $cacheKey = "role_{$roleId}";
        return $this->cache
            ->withCategory(CacheService::CATEGORY_ROLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_ROLE, $roleId)
            ->getItem($cacheKey, function () use ($roleId) {
                $role = $this->entityManager->getRepository(Role::class)->find($roleId);
                if (!$role || $role->isDeleted()) {
                    throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
                }

                return $this->formatRoleForDetail($role);
            });
    }

    /**
     * @param array<string, mixed> $roleData
     * @return array<string, mixed>
     */
    public function createRole(int $callerId, array $roleData): array
    {
        $roleScope = null;
        $this->entityManager->beginTransaction();

        try {
            if (array_key_exists('is_superuser', $roleData)) {
                throw ServiceException::withText(
                    'superuser_flag_read_only',
                    'The is_superuser flag cannot be changed through the API.',
                    Response::HTTP_BAD_REQUEST
                );
            }

            $this->validateRoleData($roleData);

            $permissionIds = null;
            if (isset($roleData['permission_ids']) && is_array($roleData['permission_ids'])) {
                $this->guard->assertMayChangePermissionList($callerId);
                $permissionIds = $this->permissions->normalizePermissionIdsForWrite(
                    $this->permissions->toIntIdList($roleData['permission_ids']),
                    [],
                    false
                );
                $this->guard->assertMayGivePermissions($callerId, $this->permissions->namesOfPermissionIds($permissionIds));
            }

            $role = new Role();
            $role->setName($this->asString($roleData['name']));
            $role->setDescription($this->asStringOrNull($roleData['description'] ?? null));

            $this->entityManager->persist($role);
            $this->entityManager->flush();
            $roleScope = $this->recorder->begin($this->roleAdapter, (int) $role->getId(), []);

            if ($permissionIds !== null) {
                $this->permissions->replaceRolePermissionsInternal($role, $permissionIds);
            }

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'roles',
                $role->getId(),
                $role,
                'Role created: ' . $role->getName()
            );
            $this->recorder->finish($roleScope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_CREATE,
                transactionId: $transaction->getId(),
            ));

            $this->entityManager->commit();

            $this->cache
                ->withCategory(CacheService::CATEGORY_ROLES)
                ->invalidateAllListsInCategory();

            return $this->withCallerRoleFlags($this->formatRoleForDetail($role), $callerId);
        } catch (\Throwable $e) {
            if ($roleScope !== null) {
                $this->recorder->abandon($roleScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $roleData
     * @return array<string, mixed>
     */
    public function updateRole(int $callerId, int $roleId, array $roleData): array
    {
        $roleScope = null;
        $this->entityManager->beginTransaction();

        try {
            $role = $this->entityManager->getRepository(Role::class)->find($roleId);
            if (!$role || $role->isDeleted()) {
                throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
            }

            if (array_key_exists('is_superuser', $roleData)) {
                throw ServiceException::withText(
                    'superuser_flag_read_only',
                    'The is_superuser flag cannot be changed through the API.',
                    Response::HTTP_BAD_REQUEST
                );
            }

            $this->guard->assertMayMutateRole($callerId, $role);
            $roleScope = $this->recorder->begin($this->roleAdapter, $roleId);

            $changingPermissions = isset($roleData['permission_ids']) && is_array($roleData['permission_ids']);
            if ($changingPermissions) {
                $this->guard->assertMayChangePermissionList($callerId);
            }

            if (isset($roleData['name'])) {
                $newName = $this->asString($roleData['name']);
                if ($newName !== $role->getName()) {
                    $existing = $this->entityManager->getRepository(Role::class)->findOneBy(['name' => $newName, 'deletedAt' => null]);
                    if ($existing instanceof Role && $existing->getId() !== $role->getId()) {
                        throw ServiceException::withText('role_name_taken', 'Role name already exists', Response::HTTP_CONFLICT);
                    }
                    $role->setName($newName);
                }
            }

            if (isset($roleData['description'])) {
                $role->setDescription($this->asStringOrNull($roleData['description']));
            }

            $this->entityManager->flush();

            if ($changingPermissions) {
                $this->permissions->replacePermissionsAsCaller($callerId, $roleId, $role, $this->permissions->toIntIdList($roleData['permission_ids']));
            }

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'roles',
                $role->getId(),
                $role,
                'Role updated: ' . $role->getName()
            );
            $this->recorder->finish($roleScope, new RevisionWrite(transactionId: $transaction->getId()));

            $this->entityManager->commit();

            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ROLE, $roleId);
            $this->cache
                ->withCategory(CacheService::CATEGORY_ROLES)
                ->invalidateAllListsInCategory();

            if ($changingPermissions) {
                $this->invalidator->invalidateUsersWithRole($roleId);
            }

            return $this->withCallerRoleFlags($this->formatRoleForDetail($role), $callerId);
        } catch (\Throwable $e) {
            if ($roleScope !== null) {
                $this->recorder->abandon($roleScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Delete a role: it is marked deleted, nothing is removed (rule 5.6c, contract C3).
     *
     * A marked role grants nothing (its permissions and data-access grants are not read) while the memberships and
     * the grants stay, so {@see restoreRole()} brings back exactly what it was. A role with holders can be deleted:
     * the memberships are history, not a reason to refuse.
     *
     * @throws ServiceException 403 when the caller does not hold every right of the role, 404 when the role does not
     *                          exist or is marked already, 409 for the full-access role
     */
    public function deleteRole(int $callerId, int $roleId): void
    {
        $roleScope = null;
        $this->entityManager->beginTransaction();

        try {
            $role = $this->entityManager->getRepository(Role::class)->find($roleId);
            if (!$role || $role->isDeleted()) {
                throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
            }

            if ($role->isSuperuser()) {
                throw ServiceException::withText(
                    'role_full_access',
                    'This role holds full access and cannot be deleted.',
                    Response::HTTP_CONFLICT
                );
            }

            $this->guard->assertMayMutateRole($callerId, $role);
            $roleScope = $this->recorder->begin($this->roleAdapter, $roleId);
            $holderIds = $this->invalidator->holderIds($roleId);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'roles',
                $role->getId(),
                false,
                'Role marked deleted: ' . $role->getName()
            );

            $this->deletedMarker->mark('roles', $roleId, $callerId);
            $this->recorder->finish($roleScope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED,
                transactionId: $transaction->getId(),
                force: true,
            ));
            $this->entityManager->refresh($role);
            $role->bumpAclVersion();
            $this->entityManager->flush();

            $this->entityManager->commit();

            $this->invalidator->invalidateAfterDeletedChange($roleId, $holderIds);
        } catch (\Throwable $e) {
            if ($roleScope !== null) {
                $this->recorder->abandon($roleScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Restore a role that was marked deleted: it grants again, to the holders it kept.
     *
     * The caller must hold every right of the role, as for any change of it (rule 4.6f). A live role that holds the
     * name blocks it: `409 name_taken`.
     *
     * @throws ServiceException 403 when the caller does not hold every right of the role, 404 when the role does not
     *                          exist or is not deleted
     * @throws NameTakenException when a live role holds the name
     */
    public function restoreRole(int $callerId, int $roleId): void
    {
        $roleScope = null;
        $this->entityManager->beginTransaction();

        try {
            $role = $this->entityManager->getRepository(Role::class)->find($roleId);
            if (!$role || !$role->isDeleted()) {
                throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
            }

            $this->guard->assertMayMutateRole($callerId, $role);

            $name = (string) $role->getName();
            $live = $this->entityManager->getRepository(Role::class)->findOneBy(['name' => $name, 'deletedAt' => null]);
            if ($live instanceof Role) {
                throw new NameTakenException('role', $name);
            }

            $roleScope = $this->recorder->begin($this->roleAdapter, $roleId);
            $holderIds = $this->invalidator->holderIds($roleId);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'roles',
                $roleId,
                false,
                'Role restored: ' . $name
            );

            $this->deletedMarker->restore('roles', $roleId);
            $this->recorder->finish($roleScope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_RESTORE,
                transactionId: $transaction->getId(),
                force: true,
            ));
            $this->entityManager->refresh($role);
            $role->bumpAclVersion();
            $this->entityManager->flush();

            $this->entityManager->commit();

            $this->invalidator->invalidateAfterDeletedChange($roleId, $holderIds);
        } catch (\Throwable $e) {
            if ($roleScope !== null) {
                $this->recorder->abandon($roleScope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * The history of a role (kind `role`: name, description, permissions and data-access grants), newest first.
     * A role marked deleted keeps its history.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     * @throws ServiceException 404 when the role does not exist
     */
    public function getRoleHistory(int $roleId, int $page = 1, int $pageSize = 20): array
    {
        if (!$this->entityManager->getRepository(Role::class)->find($roleId)) {
            throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
        }

        return $this->revisionHistory->page(RoleRevisionAdapter::KIND, $roleId, $page, $pageSize);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRoleForList(Role $role, DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        $row = [
            'id' => $role->getId(),
            'name' => $role->getName(),
            'description' => $role->getDescription(),
            'is_superuser' => $role->isSuperuser(),
            'permissions_count' => $role->getPermissions()->count(),
            'users_count' => $role->getUsers()->count()
        ];
        if ($deleted !== DeletedFilter::Exclude) {
            $row['deleted_at'] = $role->getDeletedAt()?->format(\DateTimeInterface::ATOM);
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRoleForDetail(Role $role): array
    {
        return [
            'id' => $role->getId(),
            'name' => $role->getName(),
            'description' => $role->getDescription(),
            'is_superuser' => $role->isSuperuser(),
            'permissions_count' => $role->getPermissions()->count(),
            'users_count' => $role->getUsers()->count(),
            'permissions' => array_map(AdminPermissionCatalogService::formatPermissionForResponse(...), $role->getPermissions()->toArray()),
            'users' => array_map(function ($user) {
                return [
                    'id' => $user->getId(),
                    'email' => $user->getEmail(),
                    'name' => $user->getName()
                ];
            }, $role->getUsers()->toArray())
        ];
    }

    /**
     * C3 flags after the shared cache read (rule 3 reading 8).
     *
     * @param array<string, mixed> $role
     * @return array<string, mixed>
     */
    private function withCallerRoleFlags(array $role, int $callerId): array
    {
        $roleId = $this->asInt($role['id'] ?? 0);
        $entity = $this->entityManager->getRepository(Role::class)->find($roleId);
        $isSuperuserRole = (bool) ($role['is_superuser'] ?? false);

        $fullyHeld = $entity instanceof Role
            ? $this->callerHoldings->fullyHoldsRole($callerId, $entity)
            : false;

        $canUpdate = $fullyHeld && $this->callerHoldings->holdsPermission($callerId, self::PERM_ROLE_UPDATE);
        $canDelete = $fullyHeld
            && !$isSuperuserRole
            && $this->callerHoldings->holdsPermission($callerId, self::PERM_ROLE_DELETE);

        $role['can_update'] = $canUpdate;
        $role['can_delete'] = $canDelete;
        // F219: lets pickers (asset managing roles) show which roles the caller may hand out.
        $role['fully_held'] = $fullyHeld;

        return $role;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function validateRoleData(array $data): void
    {
        if (empty($data['name'])) {
            throw ServiceException::withText('role_name_required', 'Role name is required', Response::HTTP_BAD_REQUEST);
        }

        $existingRole = $this->entityManager->getRepository(Role::class)
            ->findOneBy(['name' => $data['name'], 'deletedAt' => null]);
        if ($existingRole) {
            throw ServiceException::withText('role_name_taken', 'Role name already exists', Response::HTTP_CONFLICT);
        }
    }
}

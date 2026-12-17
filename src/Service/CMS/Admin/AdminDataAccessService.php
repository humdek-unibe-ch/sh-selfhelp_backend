<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\RoleDataAccess;
use App\Entity\Role;
use App\Entity\Lookup;
use App\Repository\RoleDataAccessRepository;
use App\Repository\UserRepository;
use App\Service\Core\LookupService;
use App\Service\Core\BaseService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\RoleRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\DataAccessSecurityService;
use App\Exception\ServiceException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for handling data access permission operations in the admin panel
 * ENTITY RULE
 */
class AdminDataAccessService extends BaseService
{
    private const MSG_GIVE_RIGHTS = 'You can only give a role rights you hold yourself: ';
    private const MSG_CHANGE_OR_DELETE = 'You can only change or delete a role whose rights you all hold.';

    public function __construct(
        private readonly RoleDataAccessRepository $roleDataAccessRepository,
        private readonly UserRepository $userRepository,
        private readonly TransactionService $transactionService,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly CallerHoldingsService $callerHoldings,
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionRecorder $recorder,
        private readonly RoleRevisionAdapter $roleAdapter,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Add or update a custom permission to a role (upsert operation).
     *
     * @param bool $enforceHoldings When false, skips rule 4.6f (F14 creator grant
     *        on a brand-new resource the caller cannot yet hold). Admin UI paths
     *        and {@see setRolePermissions()} always enforce.
     * @param list<array{resource_type_id: int, resource_id: int}> $heldResources Resources the
     *        caller counts as holding in full for this write (an asset the caller uploads or
     *        manages). Unlike `$enforceHoldings = false`, the target role is still checked
     *        (rule 4.6f): only the bits on those resources are never missing.
     */
    public function addRolePermission(
        int $callerId,
        int $roleId,
        \stdClass $permissionData,
        bool $enforceHoldings = true,
        array $heldResources = []
    ): RoleDataAccess {
        return $this->executeInTransaction($roleId, function () use ($callerId, $roleId, $permissionData, $enforceHoldings, $heldResources) {
            $role = $this->requireRole($roleId);
            if ($enforceHoldings) {
                $this->assertMayMutateRole($callerId, $role, $heldResources);
            }

            $resourceTypeId = $this->asInt($permissionData->resource_type_id);
            $resourceId = $this->asInt($permissionData->resource_id);
            $crudPermissions = $this->asInt($permissionData->crud_permissions);

            if ($enforceHoldings) {
                $afterGrants = $this->mergeGrantIntoSnapshots(
                    $this->callerHoldings->roleGrantSnapshots($roleId),
                    $resourceTypeId,
                    $resourceId,
                    $crudPermissions
                );
                $this->assertMayGiveGrants($callerId, $afterGrants, $heldResources);
                $this->assertMayGiveRolePermissions($callerId, $role);
            }

            // Check if permission already exists
            $existingPermission = $this->roleDataAccessRepository->findPermission(
                $roleId,
                $resourceTypeId,
                $resourceId
            );

            if ($existingPermission) {
                // Update existing permission
                $existingPermission->setCrudPermissions($crudPermissions);
                $existingPermission->setUpdatedAt($this->clock->now());

                $this->entityManager->flush();

                // Invalidate caches
                $this->dataAccessSecurityService->invalidateRolePermissions($roleId);

                // Log transaction as update
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'role_data_access',
                    $existingPermission->getId(),
                    true,
                    json_encode([[
                        'role_id' => $roleId,
                        'resource_type_id' => $resourceTypeId,
                        'resource_id' => $resourceId,
                        'crud_permissions' => $crudPermissions
                    ]]) ?: null,
                );

                return $existingPermission;
            }

            // Create new permission
            $permission = new RoleDataAccess(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));

            // Get Role and Lookup entities
            $resourceTypeLookup = $this->entityManager->getReference(Lookup::class, $resourceTypeId);
            assert($resourceTypeLookup instanceof Lookup);

            $permission->setRole($role);
            $permission->setResourceType($resourceTypeLookup);
            $permission->setResourceId($resourceId);
            $permission->setCrudPermissions($crudPermissions);

            $this->entityManager->persist($permission);
            $this->entityManager->flush();

            // Invalidate caches
            $this->dataAccessSecurityService->invalidateRolePermissions($roleId);

            // Log transaction as insert
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'role_data_access',
                $permission->getId(),
                true,
                json_encode([[
                    'role_id' => $roleId,
                    'resource_type_id' => $resourceTypeId,
                    'resource_id' => $resourceId,
                    'crud_permissions' => $crudPermissions
                ]]) ?: null,
            );

            return $permission;
        });
    }

    /**
     * Remove a permission from a role
     *
     * @param list<array{resource_type_id: int, resource_id: int}> $heldResources see {@see addRolePermission()}
     */
    public function deleteRolePermission(
        int $callerId,
        int $roleId,
        int $permissionId,
        bool $enforceHoldings = true,
        array $heldResources = []
    ): void {
        $this->executeInTransaction($roleId, function () use ($callerId, $roleId, $permissionId, $enforceHoldings, $heldResources) {
            $role = $this->requireRole($roleId);
            if ($enforceHoldings) {
                $this->assertMayMutateRole($callerId, $role, $heldResources);
            }

            // Find permission
            $permission = $this->roleDataAccessRepository->find($permissionId);

            if (!$permission || $permission->getRole()->getId() !== $roleId) {
                throw ServiceException::withText(
                    'permission_not_found',
                    'Permission not found or does not belong to this role',
                    Response::HTTP_NOT_FOUND
                );
            }

            if ($enforceHoldings) {
                $afterGrants = [];
                foreach ($this->callerHoldings->roleGrantSnapshots($roleId) as $grant) {
                    if ($grant['resource_type_id'] === (int) $permission->getResourceType()->getId()
                        && $grant['resource_id'] === $permission->getResourceId()
                    ) {
                        continue;
                    }
                    $afterGrants[] = $grant;
                }
                $this->assertMayGiveGrants($callerId, $afterGrants, $heldResources);
                $this->assertMayGiveRolePermissions($callerId, $role);
            }

            $this->entityManager->remove($permission);
            $this->entityManager->flush();

            // Invalidate caches
            $this->dataAccessSecurityService->invalidateRolePermissions($roleId);

            // Log transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'role_data_access',
                $permissionId,
                true,
                json_encode([[
                    'role_id' => $roleId,
                    'permission_id' => $permissionId
                ]]) ?: null,
            );
        });
    }

    /**
     * Set multiple permissions for a role (replaces all existing permissions)
     *
     * @param list<\stdClass> $permissions
     * @return array<string, int>
     */
    public function setRolePermissions(int $callerId, int $roleId, array $permissions): array
    {
        return $this->executeInTransaction($roleId, function () use ($callerId, $roleId, $permissions) {
            $role = $this->requireRole($roleId);
            $this->assertMayMutateRole($callerId, $role);

            $afterGrants = [];
            foreach ($permissions as $permissionData) {
                $resourceTypeId = $this->asInt($permissionData->resource_type_id);
                $resourceId = $this->asInt($permissionData->resource_id);
                $crudPermissions = $this->asInt($permissionData->crud_permissions);
                $resourceType = $this->entityManager->getRepository(Lookup::class)->find($resourceTypeId);
                if (!$resourceType instanceof Lookup) {
                    throw ServiceException::withText('resource_type_not_found', 'Resource type not found: ' . $resourceTypeId, Response::HTTP_NOT_FOUND);
                }
                $afterGrants[] = [
                    'resource_type_id' => $resourceTypeId,
                    'resource_type_name' => (string) $resourceType->getLookupValue(),
                    'resource_id' => $resourceId,
                    'crud_permissions' => $crudPermissions,
                ];
            }
            $this->assertMayGiveGrants($callerId, $afterGrants);
            $this->assertMayGiveRolePermissions($callerId, $role);

            // Get existing permissions for this role
            $existingPermissions = $this->roleDataAccessRepository->getRolePermissions($roleId);

            // Create a map of existing permissions for easy lookup
            $existingMap = [];
            foreach ($existingPermissions as $existing) {
                $key = $existing->getIdResourceTypes() . '_' . $existing->getResourceId();
                $existingMap[$key] = $existing;
            }

            // Track what we want to keep/update
            $toKeep = [];
            $added = [];
            $updated = [];

            // Process new permissions
            foreach ($permissions as $permissionData) {
                $resourceTypeId = $this->asInt($permissionData->resource_type_id);
                $resourceId = $this->asInt($permissionData->resource_id);
                $crudPermissions = $this->asInt($permissionData->crud_permissions);
                $key = $resourceTypeId . '_' . $resourceId;

                if (isset($existingMap[$key])) {
                    // Permission exists, check if it needs updating
                    $existing = $existingMap[$key];
                    if ($existing->getCrudPermissions() !== $crudPermissions) {
                        $existing->setCrudPermissions($crudPermissions);
                        $existing->setUpdatedAt($this->clock->now());
                        $updated[] = $existing;

                        // Log update
                        $this->transactionService->logTransaction(
                            LookupService::TRANSACTION_TYPES_UPDATE,
                            LookupService::TRANSACTION_BY_BY_USER,
                            'role_data_access',
                            $existing->getId(),
                            true,
                            json_encode([[
                                'role_id' => $roleId,
                                'resource_type_id' => $resourceTypeId,
                                'resource_id' => $resourceId,
                                'crud_permissions' => $crudPermissions
                            ]]) ?: null
                        );
                    }
                    $toKeep[$key] = true;
                } else {
                    // Create new permission
                    $permission = new RoleDataAccess(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
                    $role = $this->entityManager->getReference(Role::class, $roleId);
                    assert($role instanceof Role);
                    $resourceTypeLookup = $this->entityManager->getReference(Lookup::class, $resourceTypeId);
                    assert($resourceTypeLookup instanceof Lookup);

                    $permission->setRole($role);
                    $permission->setResourceType($resourceTypeLookup);
                    $permission->setResourceId($resourceId);
                    $permission->setCrudPermissions($crudPermissions);

                    $this->entityManager->persist($permission);
                    $added[] = $permission;

                    // Log creation
                    $this->transactionService->logTransaction(
                        LookupService::TRANSACTION_TYPES_INSERT,
                        LookupService::TRANSACTION_BY_BY_USER,
                        'role_data_access',
                        $permission->getId(),
                        true,
                        json_encode([[
                            'role_id' => $roleId,
                            'resource_type_id' => $resourceTypeId,
                            'resource_id' => $resourceId,
                            'crud_permissions' => $crudPermissions
                        ]]) ?: null
                    );

                    $toKeep[$key] = true;
                }
            }

            // Remove permissions that are no longer needed
            $removed = [];
            foreach ($existingMap as $key => $existing) {
                if (!isset($toKeep[$key])) {
                    $this->entityManager->remove($existing);
                    $removed[] = $existing;

                    // Log deletion
                    $this->transactionService->logTransaction(
                        LookupService::TRANSACTION_TYPES_DELETE,
                        LookupService::TRANSACTION_BY_BY_USER,
                        'role_data_access',
                        $existing->getId(),
                        true,
                        json_encode([[
                            'role_id' => $roleId,
                            'resource_type_id' => $existing->getIdResourceTypes(),
                            'resource_id' => $existing->getResourceId(),
                            'crud_permissions' => $existing->getCrudPermissions()
                        ]]) ?: null
                    );
                }
            }

            $this->entityManager->flush();

            // Invalidate caches
            $this->dataAccessSecurityService->invalidateRolePermissions($roleId);

            return [
                'added' => count($added),
                'updated' => count($updated),
                'removed' => count($removed),
                'total' => count($permissions)
            ];
        });
    }

    /**
     * Every role with the custom data access permissions it holds, one entry per role.
     *
     * @return list<array<string, mixed>>
     */
    public function getRolesWithPermissions(): array
    {
        $rolesWithPermissions = $this->roleDataAccessRepository->getAllRolesWithPermissions();

        // Group by role for better structure
        $grouped = [];
        foreach ($rolesWithPermissions as $row) {
            $roleIdRaw = $row['role_id'];
            $roleId = is_numeric($roleIdRaw) ? (int) $roleIdRaw : 0;

            if (!isset($grouped[$roleId])) {
                $grouped[$roleId] = [
                    'role_id' => $row['role_id'],
                    'role_name' => $row['role_name'],
                    'role_description' => $row['role_description'],
                    'permissions' => []
                ];
            }

            if ($row['id_resource_types']) {
                $grouped[$roleId]['permissions'][] = [
                    'resource_type_id' => $row['id_resource_types'],
                    'resource_type_name' => $row['resource_type_name'],
                    'resource_id' => $row['resource_id'],
                    'crud_permissions' => $row['crud_permissions'],
                    'created_at' => $row['created_at'],
                    'updated_at' => $row['updated_at']
                ];
            }
        }

        return array_values($grouped);
    }

    /**
     * Get effective permissions for a role (permissions defined for the role)
     *
     * @return array<string, mixed>
     */
    public function getRoleEffectivePermissions(int $roleId): array
    {
        // Get users who have this role
        $users = $this->userRepository->findByRole($roleId);

        // Get permissions directly defined for this role
        $rolePermissions = $this->roleDataAccessRepository->getRolePermissions($roleId);

        // Format permissions for response
        $formattedPermissions = [];
        foreach ($rolePermissions as $permission) {
            $formattedPermissions[] = [
                'id_roles' => $permission->getIdRoles(),
                'role_name' => $permission->getRole()->getName(),
                'id_resource_types' => $permission->getIdResourceTypes(),
                'resource_id' => $permission->getResourceId(),
                'resource_type_name' => $permission->getResourceType()->getLookupValue(),
                'unified_permissions' => $permission->getCrudPermissions(),
                'individual_permissions' => (string)$permission->getCrudPermissions()
            ];
        }

        return [
            'role_id' => $roleId,
            'users_with_role' => count($users),
            'effective_permissions' => $formattedPermissions
        ];
    }

    /**
     * One change of the role's grants in one transaction; the change is one `role` revision of the role (F292
     * family: what a role held at a moment), recorded in the same transaction.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function executeInTransaction(int $roleId, callable $operation): mixed
    {
        $this->entityManager->beginTransaction();

        try {
            $result = $this->recorder->around($this->roleAdapter, $roleId, new RevisionWrite(), $operation);
            $this->entityManager->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    private function requireRole(int $roleId): Role
    {
        $role = $this->entityManager->getRepository(Role::class)->find($roleId);
        if (!$role instanceof Role) {
            throw ServiceException::withText('role_not_found', 'Role not found', Response::HTTP_NOT_FOUND);
        }

        return $role;
    }

    /**
     * @param list<array{resource_type_id: int, resource_id: int}> $heldResources
     */
    private function assertMayMutateRole(int $callerId, Role $role, array $heldResources = []): void
    {
        if ($this->callerHoldings->isSuperuser($callerId)) {
            return;
        }

        if ($role->isSuperuser() || !$this->callerHoldings->fullyHoldsRole($callerId, $role, $heldResources)) {
            throw ServiceException::withText('role_not_fully_held', self::MSG_CHANGE_OR_DELETE, Response::HTTP_FORBIDDEN);
        }
    }

    private function assertMayGiveRolePermissions(int $callerId, Role $role): void
    {
        $names = [];
        foreach ($role->getPermissions() as $permission) {
            $names[] = $permission->getName();
        }
        $missing = $this->callerHoldings->missingPermissions($callerId, $names);
        if ($missing === []) {
            return;
        }

        throw ServiceException::withText(
            'rights_not_held',
            self::MSG_GIVE_RIGHTS . implode(', ', $missing),
            Response::HTTP_FORBIDDEN
        );
    }

    /**
     * @param list<array{resource_type_id: int, resource_type_name: string, resource_id: int, crud_permissions: int}> $grants
     * @param list<array{resource_type_id: int, resource_id: int}> $heldResources
     */
    private function assertMayGiveGrants(int $callerId, array $grants, array $heldResources = []): void
    {
        $missing = $this->callerHoldings->missingGrantLabels($callerId, $grants, $heldResources);
        if ($missing === []) {
            return;
        }

        throw ServiceException::withText(
            'rights_not_held',
            self::MSG_GIVE_RIGHTS . implode(', ', $missing),
            Response::HTTP_FORBIDDEN
        );
    }

    /**
     * @param list<array{resource_type_id: int, resource_type_name: string, resource_id: int, crud_permissions: int}> $grants
     * @return list<array{resource_type_id: int, resource_type_name: string, resource_id: int, crud_permissions: int}>
     */
    private function mergeGrantIntoSnapshots(
        array $grants,
        int $resourceTypeId,
        int $resourceId,
        int $crudPermissions
    ): array {
        $resourceType = $this->entityManager->getRepository(Lookup::class)->find($resourceTypeId);
        $typeName = $resourceType instanceof Lookup
            ? (string) $resourceType->getLookupValue()
            : (string) $resourceTypeId;

        $replaced = false;
        $result = [];
        foreach ($grants as $grant) {
            if ($grant['resource_type_id'] === $resourceTypeId && $grant['resource_id'] === $resourceId) {
                $result[] = [
                    'resource_type_id' => $resourceTypeId,
                    'resource_type_name' => $typeName,
                    'resource_id' => $resourceId,
                    'crud_permissions' => $crudPermissions,
                ];
                $replaced = true;
                continue;
            }
            $result[] = $grant;
        }
        if (!$replaced) {
            $result[] = [
                'resource_type_id' => $resourceTypeId,
                'resource_type_name' => $typeName,
                'resource_id' => $resourceId,
                'crud_permissions' => $crudPermissions,
            ];
        }

        return $result;
    }
}

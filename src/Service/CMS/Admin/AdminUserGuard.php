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
use App\Repository\UserRepository;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Util\IdList;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rights checks of the user admin: who may act on which user, who may put people into a group (groups say who
 * sees), who may hand out which role (roles edit). The checks run before a write opens its transaction, so a refusal is
 * audited and not rolled back with it (rule 4.6d).
 */
class AdminUserGuard
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
    ) {
    }

    /**
     * Groups say who sees, so changing who is in a group needs the right to
     * update THAT group, on top of the right to update the user. A grant on one
     * group never lets a caller move people in or out of another group. The
     * admin role passes (hasPermission() short-circuits for it).
     *
     * @param list<int> $groupIds groups a user is added to or removed from
     */
    public function assertMayChangeGroupMembership(int $currentUserId, array $groupIds): void
    {
        foreach (array_values(array_unique($groupIds)) as $groupId) {
            if (!$this->dataAccessSecurityService->hasPermission(
                $currentUserId,
                LookupService::RESOURCE_TYPES_GROUP,
                $groupId,
                DataAccessSecurityService::PERMISSION_UPDATE
            )) {
                throw ServiceException::withText(
                    'access_denied',
                    'Access denied: cannot change the membership of group ' . $groupId,
                    Response::HTTP_FORBIDDEN
                );
            }
        }
    }

    /**
     * A new user in a group needs the CREATE right on that group.
     *
     * @param list<int> $groupIds
     */
    public function assertMayCreateUsersInGroups(int $currentUserId, array $groupIds): void
    {
        foreach (array_values(array_unique($groupIds)) as $groupId) {
            if (!$this->dataAccessSecurityService->hasPermission(
                $currentUserId,
                LookupService::RESOURCE_TYPES_GROUP,
                $groupId,
                DataAccessSecurityService::PERMISSION_CREATE
            )) {
                throw ServiceException::withText(
                    'access_denied',
                    'Access denied: cannot create users in group ' . $groupId,
                    Response::HTTP_FORBIDDEN
                );
            }
        }
    }

    /**
     * Roles edit, so handing out a role hands out its rights. A non-admin may
     * add or remove only roles it holds itself; the admin role may assign any.
     * This stops a scoped admin from granting more than it has (and from
     * granting `admin`) by way of the user endpoints.
     *
     * @param list<int> $roleIds roles that are added to or removed from a user
     */
    public function assertMayAssignRoles(int $currentUserId, array $roleIds): void
    {
        if ($roleIds === [] || $this->dataAccessSecurityService->userHasAdminRole($currentUserId)) {
            return;
        }

        $ownRoleIds = [];
        $actor = $this->userRepository->find($currentUserId);
        if ($actor !== null) {
            foreach ($actor->getUserRoles() as $role) {
                $ownRoleIds[(int) $role->getId()] = true;
            }
        }

        foreach (array_values(array_unique($roleIds)) as $roleId) {
            if (!isset($ownRoleIds[$roleId])) {
                throw ServiceException::withText(
                    'role_not_held',
                    'Access denied: you can only assign roles you hold yourself (role ' . $roleId . ')',
                    Response::HTTP_FORBIDDEN
                );
            }
        }
    }

    /**
     * The caller must be allowed to update this user (UPDATE on any of the
     * user's groups, or the admin role).
     */
    public function assertMayUpdateUser(int $currentUserId, int $userId): void
    {
        if (!$this->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_UPDATE)) {
            throw ServiceException::withText('access_denied', 'Insufficient permissions to update user', Response::HTTP_FORBIDDEN);
        }
    }

    /**
     * `group_ids` and `role_ids` on an update replace the whole set, so what
     * the caller needs a right for is the difference: the groups and roles that
     * are added or dropped. Entries that stay as they are need no right, which
     * lets a scoped admin edit a user who also holds things outside their reach.
     *
     * @param array<string, mixed> $userData
     */
    public function assertRelationshipChangesAllowed(int $currentUserId, User $user, array $userData): void
    {
        if (isset($userData['group_ids']) && is_array($userData['group_ids'])) {
            $wanted = IdList::normalize($userData['group_ids']);
            $current = array_map(static fn(Group $group): int => (int) $group->getId(), $user->getGroups()->toArray());
            $this->assertMayChangeGroupMembership(
                $currentUserId,
                array_merge(array_diff($wanted, $current), array_diff($current, $wanted))
            );
        }

        if (isset($userData['role_ids']) && is_array($userData['role_ids'])) {
            $wanted = IdList::normalize($userData['role_ids']);
            $current = array_map(static fn(Role $role): int => (int) $role->getId(), $user->getUserRoles()->toArray());
            $this->assertMayAssignRoles(
                $currentUserId,
                array_merge(array_diff($wanted, $current), array_diff($current, $wanted))
            );
        }
    }

    /**
     * Check if user can access a specific user for a given permission
     */
    public function canAccessUser(int $userId, int $targetUserId, int $permission): bool
    {
        // Admin users bypass permission checks
        if ($this->dataAccessSecurityService->userHasAdminRole($userId)) {
            return true;
        }

        // Get the target user and check all their groups
        $user = $this->entityManager->getRepository(User::class)->find($targetUserId);
        if (!$user) {
            return false;
        }

        // Check if user has permission to access ANY of the target user's groups
        foreach ($user->getUsersGroups() as $userGroup) {
            $groupId = $userGroup->getGroup()?->getId();
            if (
                $groupId !== null
                && $this->dataAccessSecurityService->hasPermission(
                    $userId,
                    LookupService::RESOURCE_TYPES_GROUP,
                    $groupId,
                    $permission
                )
            ) {
                return true; // Access granted if permission exists for any group
            }
        }

        return false; // No permission found for any of the user's groups
    }
}

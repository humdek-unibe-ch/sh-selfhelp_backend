<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Group;
use App\Entity\Role;
use App\Entity\User;
use App\Entity\UsersGroup;
use App\Exception\ServiceException;
use App\Service\Core\LookupService;
use App\Service\Membership\MembershipRecorder;
use App\Util\IdList;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The groups and roles of a user: add and remove them one request at a time, and set them from a create or an update.
 * Each change is one `membership` revision (the door and the actor are kept), clears the user's caches and is logged.
 * The rights are {@see AdminUserGuard}.
 */
class AdminUserMembershipService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MembershipRecorder $membershipRecorder,
        private readonly AdminUserGuard $guard,
        private readonly AdminUserReader $reader,
        private readonly AdminUserCacheInvalidator $invalidator,
        private readonly AdminUserWriteRunner $writes,
    ) {
    }

    /**
     * Fail the request when any group ID does not exist.
     *
     * @param list<int> $groupIds
     */
    public function assertGroupsExist(array $groupIds): void
    {
        if (empty($groupIds)) {
            throw ServiceException::withText('group_ids_required', 'group_ids must not be empty', Response::HTTP_BAD_REQUEST);
        }

        $found = $this->batchLoadGroups($groupIds);
        $missing = array_values(array_diff($groupIds, array_keys($found)));

        if (!empty($missing)) {
            throw ServiceException::withText(
                'unknown_group_ids',
                'Unknown group_ids: ' . implode(', ', $missing),
                Response::HTTP_BAD_REQUEST
            );
        }
    }

    /**
     * Add groups to user.
     *
     * Needs the right to update the user AND to update each group being added
     * (the admin role passes). The checks run before the transaction opens, so
     * a refusal is audited and not rolled back with it.
     *
     * @param array<mixed> $groupIds
     * @return list<array<string, mixed>>
     */
    public function addGroupsToUser(int $currentUserId, int $userId, array $groupIds): array
    {
        $groupIds = IdList::normalize($groupIds);
        $this->guard->assertMayUpdateUser($currentUserId, $userId);
        $this->guard->assertMayChangeGroupMembership($currentUserId, $groupIds);

        return $this->writes->run(function () use ($userId, $groupIds) {
            $user = $this->reader->findUserOrThrow($userId);

            $this->membershipRecorder->around(
                $userId,
                LookupService::DATA_REVISION_SOURCES_ADMIN,
                fn () => $this->assignGroupsToUser($user, $groupIds, false),
            );
            $this->entityManager->flush();

            // Log transaction
            $this->writes->log(
                LookupService::TRANSACTION_TYPES_UPDATE,
                $user,
                'Groups added to user: ' . $user->getEmail() . ' (Group IDs: ' . implode(', ', $groupIds) . ')',
                'rel_groups_users'
            );

            // Get fresh data before invalidating caches
            $result = $this->reader->fetchUserGroupsFromEntity($user);

            // Invalidate caches
            $this->invalidator->invalidateUserGroupCaches($userId, $groupIds);

            return $result;
        });
    }

    /**
     * Remove groups from user.
     *
     * Same rights as adding: update on the user and on each group.
     *
     * @param array<mixed> $groupIds
     * @return list<array<string, mixed>>
     */
    public function removeGroupsFromUser(int $currentUserId, int $userId, array $groupIds): array
    {
        $groupIds = IdList::normalize($groupIds);
        $this->guard->assertMayUpdateUser($currentUserId, $userId);
        $this->guard->assertMayChangeGroupMembership($currentUserId, $groupIds);

        return $this->writes->run(function () use ($userId, $groupIds) {
            $user = $this->reader->findUserOrThrow($userId);

            if (!empty($groupIds)) {
                $this->membershipRecorder->around(
                    $userId,
                    LookupService::DATA_REVISION_SOURCES_ADMIN,
                    fn () => $this->removeUserGroupRelationships($user, $groupIds),
                );
            }

            $this->entityManager->flush();

            // Log transaction
            $this->writes->log(
                LookupService::TRANSACTION_TYPES_DELETE,
                $user,
                'Groups removed from user: ' . $user->getEmail() . ' (Group IDs: ' . implode(', ', $groupIds) . ')',
                'rel_groups_users'
            );

            // Get fresh data before invalidating caches
            $result = $this->reader->fetchUserGroupsFromEntity($user);

            // Invalidate caches
            $this->invalidator->invalidateUserGroupCaches($userId, $groupIds);

            return $result;
        });
    }

    /**
     * Add roles to user.
     *
     * Needs the right to update the user, and (unless admin) the caller must
     * hold every role they add.
     *
     * @param array<mixed> $roleIds
     * @return list<array<string, mixed>>
     */
    public function addRolesToUser(int $currentUserId, int $userId, array $roleIds): array
    {
        $roleIds = IdList::normalize($roleIds);
        $this->guard->assertMayUpdateUser($currentUserId, $userId);
        $this->guard->assertMayAssignRoles($currentUserId, $roleIds);

        return $this->writes->run(function () use ($userId, $roleIds) {
            $user = $this->reader->findUserOrThrow($userId);

            $this->membershipRecorder->around(
                $userId,
                LookupService::DATA_REVISION_SOURCES_ADMIN,
                fn () => $this->assignRolesToUser($user, $roleIds, false),
            );
            $this->entityManager->flush();

            // Log transaction
            $this->writes->log(
                LookupService::TRANSACTION_TYPES_UPDATE,
                $user,
                'Roles added to user: ' . $user->getEmail() . ' (Role IDs: ' . implode(', ', $roleIds) . ')'
            );

            // Get fresh data before invalidating caches
            $result = $this->reader->fetchUserRolesFromEntity($user);

            // Invalidate caches
            $this->invalidator->invalidateUserRoleCaches($userId, $roleIds);

            return $result;
        });
    }

    /**
     * Remove roles from user.
     *
     * Same rights as adding: update on the user, and (unless admin) the caller
     * must hold every role they remove.
     *
     * @param array<mixed> $roleIds
     * @return list<array<string, mixed>>
     */
    public function removeRolesFromUser(int $currentUserId, int $userId, array $roleIds): array
    {
        $roleIds = IdList::normalize($roleIds);
        $this->guard->assertMayUpdateUser($currentUserId, $userId);
        $this->guard->assertMayAssignRoles($currentUserId, $roleIds);

        return $this->writes->run(function () use ($userId, $roleIds) {
            $user = $this->reader->findUserOrThrow($userId);

            if (!empty($roleIds)) {
                $this->membershipRecorder->around(
                    $userId,
                    LookupService::DATA_REVISION_SOURCES_ADMIN,
                    fn () => $this->removeUserRoleRelationships($user, $roleIds),
                );
            }

            $this->entityManager->flush();

            // Log transaction
            $this->writes->log(
                LookupService::TRANSACTION_TYPES_DELETE,
                $user,
                'Roles removed from user: ' . $user->getEmail() . ' (Role IDs: ' . implode(', ', $roleIds) . ')'
            );

            // Get fresh data before invalidating caches
            $result = $this->reader->fetchUserRolesFromEntity($user);

            // Invalidate caches
            $this->invalidator->invalidateUserRoleCaches($userId, $roleIds);

            return $result;
        });
    }

    /**
     * Set the groups and roles of a user from `group_ids` and `role_ids` of a create or an update. A key that is not
     * sent leaves that side as it is; an empty list removes all of it. Runs inside the caller's transaction.
     *
     * @param array<string, mixed> $userData
     */
    public function syncRelationships(User $user, array $userData): void
    {
        if (isset($userData['group_ids']) && is_array($userData['group_ids'])) {
            $this->syncUserGroups($user, IdList::normalize($userData['group_ids']));
        }

        if (isset($userData['role_ids']) && is_array($userData['role_ids'])) {
            $this->syncUserRoles($user, IdList::normalize($userData['role_ids']));
        }
    }

    /**
     * Synchronize user groups - handles both creation and updates intelligently
     *
     * @param array<int, int> $groupIds
     */
    private function syncUserGroups(User $user, array $groupIds): void
    {
        if (empty($groupIds)) {
            // If no groups provided, remove all existing groups
            $this->removeAllUserGroups($user);
            return;
        }

        // Get current group IDs
        $currentGroupIds = array_map(fn($ug) => (int) $ug->getGroup()?->getId(), $user->getUsersGroups()->toArray());

        // Determine what needs to be added and removed
        $groupIdsToAdd = array_diff($groupIds, $currentGroupIds);
        $groupIdsToRemove = array_diff($currentGroupIds, $groupIds);

        // Remove groups that are no longer needed
        if (!empty($groupIdsToRemove)) {
            $this->removeUserGroupsByIds($user, $groupIdsToRemove);
        }

        // Add new groups
        if (!empty($groupIdsToAdd)) {
            $this->addUserGroupsByIds($user, $groupIdsToAdd);
        }
    }

    /**
     * Assign groups to user with optimized batch operations
     *
     * @param array<int, int> $groupIds
     */
    private function assignGroupsToUser(User $user, array $groupIds, bool $replace = true): void
    {
        if ($replace) {
            $this->removeAllUserGroups($user);
        }

        if (empty($groupIds)) {
            return;
        }

        $groups = $this->batchLoadGroups($groupIds);
        $existingUserGroups = $replace ? [] : $this->getExistingUserGroups($user, $groupIds);

        foreach ($groupIds as $groupId) {
            if (isset($groups[$groupId]) && !isset($existingUserGroups[$groupId])) {
                $userGroup = new UsersGroup();
                $userGroup->setUser($user);
                $userGroup->setGroup($groups[$groupId]);
                $this->entityManager->persist($userGroup);
            }
        }
    }

    /**
     * Remove all user groups
     */
    private function removeAllUserGroups(User $user): void
    {
        foreach ($user->getUsersGroups() as $userGroup) {
            $this->entityManager->remove($userGroup);
        }
        $user->getUsersGroups()->clear();
    }

    /**
     * Batch load groups to avoid N+1 queries
     *
     * @param array<int, int> $groupIds
     * @return array<int, Group>
     */
    private function batchLoadGroups(array $groupIds): array
    {
        /** @var list<Group> $groups */
        $groups = $this->entityManager->getRepository(Group::class)
            ->createQueryBuilder('g')
            ->where('g.id IN (:groupIds)')
            ->andWhere('g.deletedAt IS NULL')
            ->setParameter('groupIds', $groupIds)
            ->getQuery()
            ->getResult();

        $groupMap = [];
        foreach ($groups as $group) {
            $groupMap[(int) $group->getId()] = $group;
        }

        return $groupMap;
    }

    /**
     * Get existing user groups to avoid duplicates
     *
     * @param array<int, int> $groupIds
     * @return array<int, true>
     */
    private function getExistingUserGroups(User $user, array $groupIds): array
    {
        /** @var list<UsersGroup> $existingUserGroupEntities */
        $existingUserGroupEntities = $this->entityManager->getRepository(UsersGroup::class)
            ->createQueryBuilder('ug')
            ->where('ug.user = :user')
            ->andWhere('ug.group IN (:groupIds)')
            ->setParameter('user', $user)
            ->setParameter('groupIds', $groupIds)
            ->getQuery()
            ->getResult();

        $existingUserGroups = [];
        foreach ($existingUserGroupEntities as $existingUg) {
            $existingUserGroups[(int) $existingUg->getGroup()?->getId()] = true;
        }

        return $existingUserGroups;
    }

    /**
     * Add user groups by IDs
     *
     * @param array<int, int> $groupIds
     */
    private function addUserGroupsByIds(User $user, array $groupIds): void
    {
        $groups = $this->batchLoadGroups($groupIds);

        foreach ($groupIds as $groupId) {
            if (isset($groups[$groupId])) {
                $userGroup = new UsersGroup();
                $userGroup->setUser($user);
                $userGroup->setGroup($groups[$groupId]);
                $this->entityManager->persist($userGroup);
            }
        }
    }

    /**
     * Remove user groups by IDs
     *
     * @param array<int, int> $groupIds
     */
    private function removeUserGroupsByIds(User $user, array $groupIds): void
    {
        /** @var list<UsersGroup> $userGroups */
        $userGroups = $this->entityManager->getRepository(UsersGroup::class)
            ->createQueryBuilder('ug')
            ->where('ug.user = :user')
            ->andWhere('ug.group IN (:groupIds)')
            ->setParameter('user', $user)
            ->setParameter('groupIds', $groupIds)
            ->getQuery()
            ->getResult();

        foreach ($userGroups as $userGroup) {
            $this->entityManager->remove($userGroup);
        }
    }

    /**
     * Remove user group relationships
     *
     * @param array<int, int> $groupIds
     */
    private function removeUserGroupRelationships(User $user, array $groupIds): void
    {
        $this->removeUserGroupsByIds($user, $groupIds);
    }

    /**
     * Synchronize user roles - handles both creation and updates intelligently
     *
     * @param array<int, int> $roleIds
     */
    private function syncUserRoles(User $user, array $roleIds): void
    {
        if (empty($roleIds)) {
            // If no roles provided, remove all existing roles
            foreach ($user->getUserRoles() as $role) {
                $user->removeRole($role);
            }
            return;
        }

        // Get current role IDs
        $currentRoleIds = array_map(fn($role) => (int) $role->getId(), $user->getUserRoles()->toArray());

        // Determine what needs to be added and removed
        $roleIdsToAdd = array_diff($roleIds, $currentRoleIds);
        $roleIdsToRemove = array_diff($currentRoleIds, $roleIds);

        // Remove roles that are no longer needed
        if (!empty($roleIdsToRemove)) {
            $rolesToRemove = $this->batchLoadRoles($roleIdsToRemove);
            foreach ($rolesToRemove as $role) {
                $user->removeRole($role);
            }
        }

        // Add new roles
        if (!empty($roleIdsToAdd)) {
            $rolesToAdd = $this->batchLoadRoles($roleIdsToAdd);
            foreach ($rolesToAdd as $role) {
                $user->addRole($role);
            }
        }
    }

    /**
     * Assign roles to user with optimized batch operations
     *
     * @param array<int, int> $roleIds
     */
    private function assignRolesToUser(User $user, array $roleIds, bool $replace = true): void
    {
        if ($replace) {
            foreach ($user->getUserRoles() as $role) {
                $user->removeRole($role);
            }
        }

        if (empty($roleIds)) {
            return;
        }

        $roles = $this->batchLoadRoles($roleIds);
        $existingRoleIds = $replace ? [] : $this->getExistingRoleIds($user);

        foreach ($roles as $role) {
            $roleId = $role->getId();
            if ($roleId === null || isset($existingRoleIds[$roleId])) {
                continue;
            }
            $user->addRole($role);
        }
    }

    /**
     * Batch load roles to avoid N+1 queries
     *
     * @param array<int, int> $roleIds
     * @return list<Role>
     */
    private function batchLoadRoles(array $roleIds): array
    {
        /** @var list<Role> $roles */
        $roles = $this->entityManager->getRepository(Role::class)
            ->createQueryBuilder('r')
            ->where('r.id IN (:roleIds)')
            ->andWhere('r.deletedAt IS NULL')
            ->setParameter('roleIds', $roleIds)
            ->getQuery()
            ->getResult();

        return $roles;
    }

    /**
     * Get existing role IDs for user
     *
     * @return array<int, true>
     */
    private function getExistingRoleIds(User $user): array
    {
        $existingRoleIds = [];
        foreach ($user->getUserRoles() as $role) {
            $existingRoleIds[(int) $role->getId()] = true;
        }
        return $existingRoleIds;
    }

    /**
     * Remove user role relationships
     *
     * @param array<int, int> $roleIds
     */
    private function removeUserRoleRelationships(User $user, array $roleIds): void
    {
        $roles = $this->batchLoadRoles($roleIds);

        foreach ($roles as $role) {
            $user->removeRole($role);
        }
    }
}

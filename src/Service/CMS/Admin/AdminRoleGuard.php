<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Role;
use App\Exception\ServiceException;
use App\Service\Security\CallerHoldingsService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rights checks of the role admin (rule 4.6f): a caller who is not superuser changes or deletes a role only when it
 * holds everything in it, gives a permission or a data-access grant only when it holds it itself, and puts a list of
 * permissions into a role only with `admin.role.permissions`. The superuser role is changed only by a superuser.
 */
class AdminRoleGuard
{
    private const MSG_GIVE_RIGHTS = 'You can only give a role rights you hold yourself: ';
    private const MSG_CHANGE_OR_DELETE = 'You can only change or delete a role whose rights you all hold.';
    private const MSG_NEEDS_PERMISSIONS = 'Changing a role\'s permissions needs admin.role.permissions.';
    private const PERM_ROLE_PERMISSIONS = 'admin.role.permissions';

    public function __construct(
        private readonly CallerHoldingsService $callerHoldings,
    ) {
    }

    public function assertMayChangePermissionList(int $callerId): void
    {
        if (!$this->callerHoldings->holdsPermission($callerId, self::PERM_ROLE_PERMISSIONS)) {
            throw ServiceException::withText('role_permissions_required', self::MSG_NEEDS_PERMISSIONS, Response::HTTP_FORBIDDEN);
        }
    }

    public function assertMayMutateRole(int $callerId, Role $role): void
    {
        if ($this->callerHoldings->isSuperuser($callerId)) {
            return;
        }

        if ($role->isSuperuser() || !$this->callerHoldings->fullyHoldsRole($callerId, $role)) {
            throw ServiceException::withText('role_not_fully_held', self::MSG_CHANGE_OR_DELETE, Response::HTTP_FORBIDDEN);
        }
    }

    /**
     * @param list<string> $permissionNames
     */
    public function assertMayGivePermissions(int $callerId, array $permissionNames): void
    {
        $missing = $this->callerHoldings->missingPermissions($callerId, $permissionNames);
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
     */
    public function assertMayGiveGrants(int $callerId, array $grants): void
    {
        $missing = $this->callerHoldings->missingGrantLabels($callerId, $grants);
        if ($missing === []) {
            return;
        }

        throw ServiceException::withText(
            'rights_not_held',
            self::MSG_GIVE_RIGHTS . implode(', ', $missing),
            Response::HTTP_FORBIDDEN
        );
    }
}

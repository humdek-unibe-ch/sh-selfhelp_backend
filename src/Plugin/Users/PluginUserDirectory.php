<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Users;

use App\Service\Auth\UserContextService;
use App\Service\CMS\UserPermissionService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * {@see PluginUserDirectoryInterface} on the user table. The email is released
 * by the same test the admin user routes use for their `admin.user.read`
 * route permission: the permission list of the calling user (the impersonated
 * one during an impersonation, like {@see \App\Plugin\Access\PluginCaller}),
 * the superuser holding every permission.
 */
final class PluginUserDirectory implements PluginUserDirectoryInterface
{
    private const EMAIL_PERMISSION = 'admin.user.read';

    public function __construct(
        private readonly Connection $connection,
        private readonly UserContextService $userContext,
        private readonly UserPermissionService $permissions,
        private readonly DataAccessSecurityService $dataAccess,
    ) {
    }

    public function describe(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        if (count($ids) > self::MAX_IDS) {
            throw new \InvalidArgumentException(sprintf('At most %d users can be described at once, %d given.', self::MAX_IDS, count($ids)));
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, name, email FROM users WHERE id IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $withEmail = $this->callerMayReadEmails();
        $people = [];
        foreach ($rows as $row) {
            $rawId = $row['id'];
            if (!is_int($rawId) && !(is_string($rawId) && ctype_digit($rawId))) {
                continue;
            }
            $id = (int) $rawId;
            $people[$id] = [
                'id' => $id,
                'name' => is_string($row['name']) ? $row['name'] : '',
                'email' => $withEmail && is_string($row['email']) ? $row['email'] : null,
            ];
        }

        return $people;
    }

    private function callerMayReadEmails(): bool
    {
        $user = $this->userContext->getCurrentUser();
        $userId = $user?->getId();
        if ($user === null || $userId === null) {
            return false;
        }

        return $this->dataAccess->userIsSuperuser($userId)
            || in_array(self::EMAIL_PERMISSION, $this->permissions->getUserPermissions($user), true);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Users;

use App\Service\Auth\UserContextService;
use App\Service\Security\CallerHoldingsService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * {@see PluginUserDirectoryInterface} on the user table. The email is released
 * when the calling user holds `admin.user.read` in the core's caller holdings
 * ({@see \App\Service\Security\CallerHoldingsService}; the impersonated user during
 * an impersonation, like {@see \App\Plugin\Access\PluginCaller}; the superuser
 * holds every permission).
 */
final class PluginUserDirectory implements PluginUserDirectoryInterface
{
    private const EMAIL_PERMISSION = 'admin.user.read';

    public function __construct(
        private readonly Connection $connection,
        private readonly UserContextService $userContext,
        private readonly CallerHoldingsService $holdings,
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
        $userId = $this->userContext->getCurrentUser()?->getId();

        return $userId !== null && $this->holdings->holdsPermission($userId, self::EMAIL_PERMISSION);
    }
}

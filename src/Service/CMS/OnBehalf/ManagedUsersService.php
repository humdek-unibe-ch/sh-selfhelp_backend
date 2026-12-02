<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\OnBehalf;

use App\Plugin\Users\PluginUserScope;
use App\Plugin\Users\PluginUserScopeInterface;
use App\Service\Security\CallerHoldingsService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The picker of "enter this form for a participant" (contract C6): the users the signed-in person manages, one page
 * at a time, as an id and a label.
 *
 * Who is managed is decided by {@see PluginUserScopeInterface} (the update bit on a group the user belongs to, through
 * any role; the superuser manages everyone): this class never repeats that rule, it only pages and searches inside the
 * answer. A person who manages more than {@see PluginUserScope::MAX_LIMIT} users reaches the first ones by id; the
 * `group_ids` filter narrows the set before that limit applies. The superuser is not limited: everybody but the
 * built-in system accounts is listed.
 *
 * The label is the display name of the user ({@see UserLabel}): never the e-mail address and never a code. A search
 * matches the name, the user name and the e-mail address, but only among the users that are
 * managed, so it tells nobody anything about a user outside the scope.
 *
 * A listing is not a decision about one user, so it writes no audit row (like the admin user list).
 */
final class ManagedUsersService
{
    public const DEFAULT_PAGE_SIZE = 20;
    public const MAX_PAGE_SIZE = 50;

    public function __construct(
        private readonly Connection $connection,
        private readonly PluginUserScopeInterface $userScope,
        private readonly CallerHoldingsService $holdings,
    ) {
    }

    /**
     * @param string|null $search a part of the name, the user name or the e-mail address; null or blank: no search
     * @param list<int>|null $groupIds only users of these groups; null: every managed user; an empty list: nobody
     * @param int $page 1 or more
     * @param int $pageSize 1 to {@see self::MAX_PAGE_SIZE}; a larger value is cut to the maximum
     * @return array{items: list<array{id: int, label: string}>, total: int, page: int, page_size: int}
     */
    public function search(int $callerId, ?string $search, ?array $groupIds, int $page, int $pageSize): array
    {
        $page = max(1, $page);
        $pageSize = min(self::MAX_PAGE_SIZE, max(1, $pageSize));
        $empty = ['items' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];

        if ($callerId < 1 || $groupIds === []) {
            return $empty;
        }

        $where = ['u.is_system = 0'];
        $params = [];
        $types = [];

        if ($this->holdings->isSuperuser($callerId)) {
            if ($groupIds !== null) {
                $where[] = 'EXISTS (SELECT 1 FROM rel_groups_users ug WHERE ug.id_users = u.id AND ug.id_groups IN (:groups))';
                $params['groups'] = $groupIds;
                $types['groups'] = ArrayParameterType::INTEGER;
            }
        } else {
            $ids = $this->userScope->managedUserIds($callerId, $groupIds, PluginUserScope::MAX_LIMIT);
            if ($ids === []) {
                return $empty;
            }
            $where[] = 'u.id IN (:ids)';
            $params['ids'] = $ids;
            $types['ids'] = ArrayParameterType::INTEGER;
        }

        $needle = $search === null ? '' : trim($search);
        if ($needle !== '') {
            $where[] = '(u.name LIKE :needle OR u.user_name LIKE :needle OR u.email LIKE :needle)';
            $params['needle'] = '%' . addcslashes($needle, '%_\\') . '%';
        }

        $whereSql = implode(' AND ', $where);
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM users u WHERE ' . $whereSql, $params, $types);
        $total = is_numeric($count) ? (int) $count : 0;
        if ($total === 0) {
            return $empty;
        }

        $rows = $this->connection->fetchAllAssociative(
            sprintf(
                'SELECT u.id, %s AS label FROM users u WHERE %s ORDER BY label ASC, u.id ASC LIMIT %d OFFSET %d',
                UserLabel::sql('u'),
                $whereSql,
                $pageSize,
                ($page - 1) * $pageSize,
            ),
            $params,
            $types,
        );

        $items = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $label = $row['label'] ?? null;
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && is_string($label)) {
                $items[] = ['id' => (int) $id, 'label' => $label];
            }
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }
}

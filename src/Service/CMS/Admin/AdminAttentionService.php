<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\AttentionItem;
use App\Exception\ServiceException;
use App\Service\Action\ActionAccessService;
use App\Service\Action\ActionBlinding;
use App\Service\Core\AttentionService;
use App\Service\Core\BaseService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "needs attention" list for the people who run actions and jobs (contract C13).
 *
 * The list shows the items of the actions the caller may view; an item without an action (a job a plugin queued) is
 * shown to everybody who may read the list. Items of participants marked as test users are left out unless asked for.
 * For a randomized action a caller who may not see arms gets the item without its details (C10, C19).
 */
final class AdminAttentionService extends BaseService
{
    private const STATUS_OPEN = 'open';
    private const STATUS_RESOLVED = 'resolved';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ActionAccessService $access,
        private readonly ActionBlinding $blinding,
        private readonly AttentionService $attention,
    ) {
    }

    /**
     * One page of the list, newest first, with the number of open items the caller can see (for the dashboard badge).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, open_count: int}
     */
    public function list(string $status, ?string $kind, bool $includeTest, int $page, int $pageSize): array
    {
        if (!in_array($status, [self::STATUS_OPEN, self::STATUS_RESOLVED], true)) {
            $this->throwBadRequest('status must be open or resolved');
        }
        if ($kind !== null && !in_array($kind, AttentionItem::KINDS, true)) {
            $this->throwBadRequest('Unknown kind');
        }
        $page = max(1, $page);
        $pageSize = min(100, max(1, $pageSize));

        [$visible, $params, $types] = $this->visibility($includeTest);
        $filter = $visible . ($status === self::STATUS_OPEN ? ' AND ai.resolved_at IS NULL' : ' AND ai.resolved_at IS NOT NULL');
        if ($kind !== null) {
            $filter .= ' AND ai.kind = :kind';
            $params['kind'] = $kind;
        }

        $total = $this->asInt($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM attention_items ai LEFT JOIN users u ON u.id = ai.id_users WHERE ' . $filter,
            $params,
            $types,
        ));
        $openCount = $this->asInt($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM attention_items ai LEFT JOIN users u ON u.id = ai.id_users WHERE ' . $visible . ' AND ai.resolved_at IS NULL',
            $params,
            $types,
        ));

        $rows = $this->connection()->fetchAllAssociative(
            $this->select() . ' WHERE ' . $filter . ' ORDER BY ai.created_at DESC, ai.id DESC LIMIT :limit OFFSET :offset',
            $params + ['limit' => $pageSize, 'offset' => ($page - 1) * $pageSize],
            $types + ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return [
            'items' => $this->present($rows),
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'open_count' => $openCount,
        ];
    }

    /**
     * Close an item by hand with a note (resolution `handled`).
     *
     * @return array<string, mixed> the item as it is now
     * @throws ServiceException 404 no such item or one the caller may not see; 409 `already_resolved`
     */
    public function resolve(int $itemId, string $note): array
    {
        $row = $this->connection()->fetchAssociative($this->select() . ' WHERE ai.id = :id', ['id' => $itemId]);
        $actionId = $row === false || $row['id_actions'] === null ? null : $this->asInt($row['id_actions']);
        if ($row === false || ($actionId !== null && !$this->access->can($actionId, DataAccessSecurityService::PERMISSION_READ))) {
            throw ServiceException::withText('attention_item_not_found', 'Attention item not found', Response::HTTP_NOT_FOUND);
        }
        if (!$this->attention->resolve($itemId, $this->access->callerId(), $note)) {
            throw new ServiceException('already_resolved', Response::HTTP_CONFLICT, ['code' => 'already_resolved']);
        }

        $fresh = $this->connection()->fetchAssociative($this->select() . ' WHERE ai.id = :id', ['id' => $itemId]);
        if ($fresh === false) {
            throw ServiceException::withText('attention_item_not_found', 'Attention item not found', Response::HTTP_NOT_FOUND);
        }

        return $this->present([$fresh])[0];
    }

    /**
     * The where clause that limits the list to what the caller may see, with its parameters.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, ArrayParameterType|ParameterType>}
     */
    private function visibility(bool $includeTest): array
    {
        $clauses = ['1 = 1'];
        $params = [];
        $types = [];

        $viewable = $this->access->viewableIdsOrNull();
        if ($viewable !== null) {
            if ($viewable === []) {
                $clauses[] = 'ai.id_actions IS NULL';
            } else {
                $clauses[] = '(ai.id_actions IS NULL OR ai.id_actions IN (:viewable))';
                $params['viewable'] = $viewable;
                $types['viewable'] = ArrayParameterType::INTEGER;
            }
        }
        if (!$includeTest) {
            $clauses[] = '(u.id IS NULL OR u.is_test = 0)';
        }

        return [implode(' AND ', $clauses), $params, $types];
    }

    private function select(): string
    {
        return 'SELECT ai.id, ai.kind, ai.action_ref, ai.id_actions, a.name AS action_name, ai.record_ref, ai.id_users,
                       ai.id_scheduled_jobs, ai.detail, ai.created_at, ai.resolved_at, ai.id_resolved_by_users, ai.resolution, ai.note
                  FROM attention_items ai
                  LEFT JOIN actions a ON a.id = ai.id_actions
                  LEFT JOIN users u ON u.id = ai.id_users';
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(array $rows): array
    {
        $actionIds = [];
        foreach ($rows as $row) {
            if ($row['id_actions'] !== null) {
                $actionIds[] = $this->asInt($row['id_actions']);
            }
        }
        $randomized = $this->blinding->applies() ? $this->blinding->randomizedAmong($actionIds) : [];

        $items = [];
        foreach ($rows as $row) {
            $actionId = $row['id_actions'] === null ? null : $this->asInt($row['id_actions']);
            $blind = $actionId !== null && isset($randomized[$actionId]);
            $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : null;
            $items[] = [
                'id' => $this->asInt($row['id']),
                'kind' => $this->asString($row['kind']),
                'action_id' => $actionId,
                'action_name' => $row['action_name'] === null ? null : $this->asString($row['action_name']),
                'action_ref' => $row['action_ref'] === null ? null : $this->asString($row['action_ref']),
                'record_ref' => $row['record_ref'] === null ? null : $this->asString($row['record_ref']),
                'user_id' => $row['id_users'] === null ? null : $this->asInt($row['id_users']),
                'job_id' => $row['id_scheduled_jobs'] === null ? null : $this->asInt($row['id_scheduled_jobs']),
                'detail' => $blind || !is_array($detail) ? new \stdClass() : $detail,
                'detail_hidden' => $blind,
                'created_at' => $this->utc($row['created_at']),
                'resolved_at' => $row['resolved_at'] === null ? null : $this->utc($row['resolved_at']),
                'resolved_by_user_id' => $row['id_resolved_by_users'] === null ? null : $this->asInt($row['id_resolved_by_users']),
                'resolution' => $row['resolution'] === null ? null : $this->asString($row['resolution']),
                'note' => $row['note'] === null ? null : $this->asString($row['note']),
            ];
        }

        return $items;
    }

    private function utc(mixed $value): string
    {
        return (new \DateTimeImmutable($this->asString($value), new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

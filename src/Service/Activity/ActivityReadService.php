<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Activity;

use App\Exception\ServiceException;
use App\Repository\RoleDataAccessRepository;
use App\Service\CMS\DeliveredFile;
use App\Service\CMS\OnBehalf\UserLabel;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads participant activity for an admin caller (D321): settings, a paged list
 * and a CSV of the same filters. Only users the caller may read are listed.
 */
final class ActivityReadService
{
    public const CSV_HEADER = 'event_id,user_public_id,kind,client_type,client_version,page_keyword,page_ref,section_id,started_at,ended_at,visible_ms,job_id,is_test';

    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_PAGE_SIZE = 100;
    private const BATCH = 500;

    public function __construct(
        private readonly ActivitySettingsService $settings,
        private readonly RoleDataAccessRepository $roleAccess,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return array<string, mixed> the eight settings plus `pages`
     */
    public function settings(int $callerId): array
    {
        return $this->settings->current()->toArray() + ['pages' => $this->settings->pagesForSetup($callerId)];
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    public function updateSettings(array $changes, int $callerId): array
    {
        $this->settings->update($changes, $callerId);

        return $this->settings($callerId);
    }

    /**
     * @return array<string, mixed>
     */
    public function settingsHistory(int $page, int $pageSize): array
    {
        return $this->settings->history($page, $pageSize);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{events: list<array<string, mixed>>, pagination: array<string, int|bool>}
     */
    public function list(int $callerId, array $query): array
    {
        $filters = $this->filters($query);
        $page = max(1, $this->intOf($query['page'] ?? 1, 1));
        $pageSize = min(self::MAX_PAGE_SIZE, max(1, $this->intOf($query['page_size'] ?? self::DEFAULT_PAGE_SIZE, self::DEFAULT_PAGE_SIZE)));

        [$where, $params] = $this->where($callerId, $filters);
        $totalRaw = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM activity_events e' . $where,
            $params,
        );
        $total = is_numeric($totalRaw) ? (int) $totalRaw : 0;

        $rows = $this->connection->fetchAllAssociative(
            $this->selectSql() . $where . ' ORDER BY e.started_at DESC, e.id DESC LIMIT ' . $pageSize
            . ' OFFSET ' . (($page - 1) * $pageSize),
            $params,
        );

        $events = [];
        foreach ($rows as $row) {
            $events[] = $this->eventOf($row);
        }

        $totalPages = (int) ceil($total / $pageSize);

        return [
            'events' => $events,
            'pagination' => [
                'page' => $page,
                'pageSize' => $pageSize,
                'totalCount' => $total,
                'totalPages' => $totalPages,
                'hasNext' => $page < $totalPages,
                'hasPrevious' => $page > 1,
            ],
        ];
    }

    /**
     * A CSV of the events the caller may see, with the same filters as {@see list()}.
     *
     * @param array<string, mixed> $query
     */
    public function export(int $callerId, array $query): DeliveredFile
    {
        $filters = $this->filters($query);
        [$where, $params] = $this->where($callerId, $filters);

        $tmp = tempnam(sys_get_temp_dir(), 'act');
        if ($tmp === false) {
            throw ServiceException::withText('activity_export_failed', 'Could not write the activity export.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
        $path = $tmp . '.csv';
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw ServiceException::withText('activity_export_failed', 'Could not write the activity export.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $stream = fopen($path, 'w');
        if ($stream === false) {
            @unlink($path);
            throw ServiceException::withText('activity_export_failed', 'Could not write the activity export.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        fputcsv($stream, explode(',', self::CSV_HEADER), escape: '');
        $offset = 0;
        do {
            $rows = $this->connection->fetchAllAssociative(
                $this->selectSql() . $where . ' ORDER BY e.started_at DESC, e.id DESC LIMIT ' . self::BATCH
                . ' OFFSET ' . $offset,
                $params,
            );
            foreach ($rows as $row) {
                $event = $this->eventOf($row);
                fputcsv($stream, [
                    (string) $event['id'],
                    $event['user']['public_id'],
                    $event['kind'],
                    $event['client_type'],
                    $event['client_version'] ?? '',
                    $event['page']['keyword'],
                    $event['page_ref'],
                    $event['section_id'] === null ? '' : (string) $event['section_id'],
                    $event['started_at'],
                    $event['ended_at'] ?? '',
                    $event['visible_ms'] === null ? '' : (string) $event['visible_ms'],
                    $event['job_id'] === null ? '' : (string) $event['job_id'],
                    (is_numeric($row['is_test'] ?? null) && (int) $row['is_test'] === 1) ? '1' : '0',
                ], escape: '');
            }
            $offset += self::BATCH;
        } while (count($rows) === self::BATCH);

        fclose($stream);

        return new DeliveredFile($path, 'activity-events.csv', 'text/csv', DeliveredFile::DISPOSITION_ATTACHMENT);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{user_id: int|null, group_id: int|null, page_id: int|null, kind: string|null, from: string|null, to: string|null, client_type: string|null, include_test: bool}
     */
    private function filters(array $query): array
    {
        $kind = $this->stringOrNull($query['kind'] ?? null);
        if ($kind !== null && !in_array($kind, ['page_view', 'click'], true)) {
            throw ServiceException::withText('activity_query_invalid', 'kind must be page_view or click.', Response::HTTP_BAD_REQUEST);
        }
        $clientType = $this->stringOrNull($query['client_type'] ?? null);
        if ($clientType !== null && !in_array($clientType, ['web', 'mobile'], true)) {
            throw ServiceException::withText('activity_query_invalid', 'client_type must be web or mobile.', Response::HTTP_BAD_REQUEST);
        }

        return [
            'user_id' => $this->positiveIntOrNull($query['user_id'] ?? null),
            'group_id' => $this->positiveIntOrNull($query['group_id'] ?? null),
            'page_id' => $this->positiveIntOrNull($query['page_id'] ?? null),
            'kind' => $kind,
            'from' => $this->bound($query['from'] ?? null, false),
            'to' => $this->bound($query['to'] ?? null, true),
            'client_type' => $clientType,
            'include_test' => $this->flag($query['include_test'] ?? 0),
        ];
    }

    /**
     * @param array{user_id: int|null, group_id: int|null, page_id: int|null, kind: string|null, from: string|null, to: string|null, client_type: string|null, include_test: bool} $filters
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function where(int $callerId, array $filters): array
    {
        $scope = $this->roleAccess->accessibleUserIdsQuery($callerId);
        $params = $scope['params'];
        $clauses = ['e.id_users IN (' . $scope['sql'] . ')'];

        if (!$filters['include_test']) {
            $clauses[] = 'e.is_test = 0';
        }
        if ($filters['user_id'] !== null) {
            $clauses[] = 'e.id_users = :user_id';
            $params['user_id'] = $filters['user_id'];
        }
        if ($filters['group_id'] !== null) {
            $clauses[] = 'EXISTS (SELECT 1 FROM rel_groups_users rug WHERE rug.id_users = e.id_users AND rug.id_groups = :group_id)';
            $params['group_id'] = $filters['group_id'];
        }
        if ($filters['page_id'] !== null) {
            $clauses[] = 'e.id_pages = :page_id';
            $params['page_id'] = $filters['page_id'];
        }
        if ($filters['kind'] !== null) {
            $clauses[] = 'e.kind = :kind';
            $params['kind'] = $filters['kind'];
        }
        if ($filters['client_type'] !== null) {
            $clauses[] = 'e.client_type = :client_type';
            $params['client_type'] = $filters['client_type'];
        }
        if ($filters['from'] !== null) {
            $clauses[] = 'e.started_at >= :from_at';
            $params['from_at'] = $filters['from'];
        }
        if ($filters['to'] !== null) {
            $clauses[] = 'e.started_at <= :to_at';
            $params['to_at'] = $filters['to'];
        }

        return [' WHERE ' . implode(' AND ', $clauses), $params];
    }

    private function selectSql(): string
    {
        return 'SELECT e.id, e.id_users, u.public_id, ' . UserLabel::sql('u') . ' AS user_label,'
            . ' e.kind, e.client_type, e.client_version, e.id_pages, p.keyword AS page_keyword,'
            . ' e.page_ref, e.id_sections, e.started_at, e.ended_at, e.visible_ms, e.id_scheduled_jobs, e.is_test'
            . ' FROM activity_events e'
            . ' INNER JOIN users u ON u.id = e.id_users'
            . ' INNER JOIN pages p ON p.id = e.id_pages';
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{
     *     id: int,
     *     user: array{id: int, public_id: string, label: string},
     *     kind: string,
     *     client_type: string,
     *     client_version: string|null,
     *     page: array{id: int, keyword: string},
     *     page_ref: string,
     *     section_id: int|null,
     *     started_at: string,
     *     ended_at: string|null,
     *     visible_ms: int|null,
     *     job_id: int|null
     * }
     */
    private function eventOf(array $row): array
    {
        return [
            'id' => $this->intOf($row['id'] ?? 0, 0),
            'user' => [
                'id' => $this->intOf($row['id_users'] ?? 0, 0),
                'public_id' => is_string($row['public_id'] ?? null) ? $row['public_id'] : '',
                'label' => is_string($row['user_label'] ?? null) ? $row['user_label'] : '',
            ],
            'kind' => is_string($row['kind'] ?? null) ? $row['kind'] : '',
            'client_type' => is_string($row['client_type'] ?? null) ? $row['client_type'] : '',
            'client_version' => is_string($row['client_version'] ?? null) ? $row['client_version'] : null,
            'page' => [
                'id' => $this->intOf($row['id_pages'] ?? 0, 0),
                'keyword' => is_string($row['page_keyword'] ?? null) ? $row['page_keyword'] : '',
            ],
            'page_ref' => is_string($row['page_ref'] ?? null) ? $row['page_ref'] : '',
            'section_id' => is_numeric($row['id_sections'] ?? null) ? (int) $row['id_sections'] : null,
            'started_at' => $this->iso($row['started_at'] ?? null),
            'ended_at' => $row['ended_at'] === null ? null : $this->iso($row['ended_at']),
            'visible_ms' => is_numeric($row['visible_ms'] ?? null) ? (int) $row['visible_ms'] : null,
            'job_id' => is_numeric($row['id_scheduled_jobs'] ?? null) ? (int) $row['id_scheduled_jobs'] : null,
        ];
    }

    private function iso(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            $moment = \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'));

            return $moment->format('Y-m-d\TH:i:s.v\Z');
        }
        if (!is_string($value) || $value === '') {
            return '';
        }
        $utc = new \DateTimeZone('UTC');
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, $utc);
        if ($parsed === false) {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', $value, $utc);
        }
        if ($parsed === false) {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, $utc);
        }

        return $parsed === false ? $value : $parsed->format('Y-m-d\TH:i:s.v\Z');
    }

    private function bound(mixed $value, bool $endOfDay): ?string
    {
        $text = $this->stringOrNull($value);
        if ($text === null) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
            return $text . ($endOfDay ? ' 23:59:59.999' : ' 00:00:00.000');
        }
        $utc = new \DateTimeZone('UTC');
        try {
            $parsed = new \DateTimeImmutable($text);
        } catch (\Exception) {
            throw ServiceException::withText('activity_query_invalid', ($endOfDay ? 'to' : 'from') . ' is not a time.', Response::HTTP_BAD_REQUEST);
        }

        return $parsed->setTimezone($utc)->format('Y-m-d H:i:s.v');
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function positiveIntOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $id = (int) $value;

            return $id > 0 ? $id : null;
        }

        return null;
    }

    private function intOf(mixed $value, int $fallback): int
    {
        return is_numeric($value) ? (int) $value : $fallback;
    }

    private function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }
}

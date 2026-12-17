<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the revision journal (contract C2): history pages, headers, the changes of one revision and the state of
 * an item at a version, rebuilt from the nearest checkpoint. Only the journal reads the journal tables (rule 5.6b).
 * Reached through {@see RevisionJournal} (task 2026-12-08-architecture-cleanup part 10).
 */
final class RevisionJournalReader extends BaseService
{
    /**
     * Operations a reader who may see only some parts of an item still sees: they describe the item itself, not a
     * change to one part. Every other revision is shown only if it touched a part the reader may see.
     */
    private const ALWAYS_VISIBLE_OPERATIONS = [
        LookupService::DATA_REVISION_OPERATIONS_CREATE,
        LookupService::DATA_REVISION_OPERATIONS_DELETE,
        LookupService::DATA_REVISION_OPERATIONS_BASELINE,
        LookupService::DATA_REVISION_OPERATIONS_PUBLISH,
        LookupService::DATA_REVISION_OPERATIONS_UNPUBLISH,
        LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED,
        LookupService::DATA_REVISION_OPERATIONS_EXCLUDE,
        LookupService::DATA_REVISION_OPERATIONS_INCLUDE,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function hasRevisions(string $kind, int $itemId): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item LIMIT 1',
            ['kind' => $kind, 'item' => $itemId],
        ) !== false;
    }

    /** The highest version the journal holds for the item, 0 when it holds none. */
    public function currentVersion(string $kind, int $itemId): int
    {
        $version = $this->connection()->fetchOne(
            'SELECT MAX(version) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item',
            ['kind' => $kind, 'item' => $itemId],
        );

        return $version === false || $version === null ? 0 : $this->asInt($version);
    }

    /**
     * One page of an item's history, newest first.
     *
     * With `$allowedPaths` the page is what a reader who may see only those parts may see: an update or restore that
     * touched none of them is left out (it would reveal that a hidden part changed, and by whom), and the
     * changed-part count covers only the visible parts. Revisions that describe the item itself (create, delete,
     * baseline, publish, unpublish, mark_deleted) are always shown.
     *
     * @param list<string>|null $allowedPaths null: every part
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function history(string $kind, int $itemId, int $page = 1, int $pageSize = 20, ?array $allowedPaths = null): array
    {
        $page = max(1, $page);
        $pageSize = min(RevisionJournal::MAX_PAGE_SIZE, max(1, $pageSize));

        $params = ['kind' => $kind, 'item' => $itemId];
        $types = [];
        $pathFilter = '';
        $countExpression = 'SELECT COUNT(*) FROM revision_changes ch WHERE ch.id_revisions = r.id AND ch.is_snapshot = 0';
        if ($allowedPaths !== null) {
            $params['allowed'] = $allowedPaths === [] ? [''] : $allowedPaths;
            $types['allowed'] = ArrayParameterType::STRING;
            $params['always'] = self::ALWAYS_VISIBLE_OPERATIONS;
            $types['always'] = ArrayParameterType::STRING;
            $countExpression .= ' AND ch.path IN (:allowed)';
            $pathFilter = ' AND (op.lookup_code IN (:always) OR EXISTS ('
                . 'SELECT 1 FROM revision_changes vch WHERE vch.id_revisions = r.id AND vch.is_snapshot = 0 AND vch.path IN (:allowed)))';
        }

        $total = $this->asInt($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM revisions r JOIN lookups op ON op.id = r.id_operations'
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item' . $pathFilter,
            $params,
            $types,
        ));

        $rows = $this->connection()->fetchAllAssociative(
            $this->headerSelect($countExpression)
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item' . $pathFilter . ' ORDER BY r.version DESC LIMIT :limit OFFSET :offset',
            $params + ['limit' => $pageSize, 'offset' => ($page - 1) * $pageSize],
            $types + ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->headerItem($row);
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * Who, when, how of one revision (the header of {@see RevisionJournal::history()}).
     *
     * @param list<string>|null $allowedPaths null: every part
     * @return array<string, mixed>
     * @throws ServiceException 404 when the item has no such version
     */
    public function header(string $kind, int $itemId, int $version, ?array $allowedPaths = null): array
    {
        $countExpression = 'SELECT COUNT(*) FROM revision_changes ch WHERE ch.id_revisions = r.id AND ch.is_snapshot = 0';
        $params = ['kind' => $kind, 'item' => $itemId, 'version' => $version];
        $types = [];
        if ($allowedPaths !== null) {
            $params['allowed'] = $allowedPaths === [] ? [''] : $allowedPaths;
            $types['allowed'] = ArrayParameterType::STRING;
            $countExpression .= ' AND ch.path IN (:allowed)';
        }

        $row = $this->connection()->fetchAssociative(
            $this->headerSelect($countExpression) . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item AND r.version = :version',
            $params,
            $types,
        );
        if ($row === false) {
            $this->throwNotFound('Version not found');
        }

        return $this->headerItem($row);
    }

    /**
     * The headers of the revisions of an item that carry one of the given operations, newest first, with their
     * total: the list of the published versions of a page (every other revision of the item is not a "version").
     *
     * @param list<string> $operations operation codes; an empty list means every operation
     * @param bool $includeHidden also the revisions that were hidden from the list ({@see RevisionJournal::hide()})
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function headers(string $kind, int $itemId, array $operations, bool $includeHidden, int $limit, int $offset): array
    {
        $params = ['kind' => $kind, 'item' => $itemId];
        $types = [];
        $filter = '';
        if ($operations !== []) {
            $filter .= ' AND op.lookup_code IN (:operations)';
            $params['operations'] = $operations;
            $types['operations'] = ArrayParameterType::STRING;
        }
        if (!$includeHidden) {
            $filter .= ' AND r.hidden_at IS NULL';
        }

        $total = $this->asInt($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM revisions r JOIN lookups op ON op.id = r.id_operations'
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item' . $filter,
            $params,
            $types,
        ));

        $rows = $this->connection()->fetchAllAssociative(
            $this->headerSelect('SELECT COUNT(*) FROM revision_changes ch WHERE ch.id_revisions = r.id AND ch.is_snapshot = 0')
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item' . $filter . ' ORDER BY r.version DESC LIMIT :limit OFFSET :offset',
            $params + ['limit' => max(1, $limit), 'offset' => max(0, $offset)],
            $types + ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->headerItem($row);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The content reference one revision was written with (contract C19), null when that write named none or the
     * revision does not exist. A restore reads it to apply the reference of the state it brings back.
     */
    public function contentRefOf(string $kind, int $itemId, int $version): ?string
    {
        $ref = $this->connection()->fetchOne(
            'SELECT content_ref FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item AND version = :version',
            ['kind' => $kind, 'item' => $itemId, 'version' => $version],
        );

        return $this->asStringOrNull($ref === false ? null : $ref);
    }

    /**
     * The page reference one revision was written with (contract C15), null when that write named none or the
     * revision does not exist.
     */
    public function pageRefOf(string $kind, int $itemId, int $version): ?string
    {
        $ref = $this->connection()->fetchOne(
            'SELECT page_ref FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item AND version = :version',
            ['kind' => $kind, 'item' => $itemId, 'version' => $version],
        );

        return $this->asStringOrNull($ref === false ? null : $ref);
    }

    /**
     * What one revision changed, part by part.
     *
     * @return list<RevisionChangeRow>
     * @throws ServiceException 404 when the item has no such version
     */
    public function changes(string $kind, int $itemId, int $version): array
    {
        $revisionId = $this->revisionId($kind, $itemId, $version);
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT ch.path, ch.label, ch.id_languages, bv.content AS before_content, av.content AS after_content'
            . ' FROM revision_changes ch'
            . ' LEFT JOIN revision_values bv ON bv.id = ch.id_before_values'
            . ' LEFT JOIN revision_values av ON av.id = ch.id_after_values'
            . ' WHERE ch.id_revisions = :rev AND ch.is_snapshot = 0 ORDER BY ch.path, ch.id_languages',
            ['rev' => $revisionId],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[] = new RevisionChangeRow(
                $this->asString($row['path']),
                $this->asStringOrNull($row['label']),
                $this->asIntOrNull($row['id_languages']),
                $row['before_content'] !== null ? $this->asString($row['before_content']) : null,
                $row['after_content'] !== null ? $this->asString($row['after_content']) : null,
            );
        }

        return $result;
    }

    /**
     * The parts as they stood after the given version, rebuilt from the nearest checkpoint at or before it.
     *
     * @return array<string, RevisionPart> keyed by {@see RevisionPart::identity()}
     * @throws ServiceException 404 when the item has no such version
     */
    public function stateAt(string $kind, int $itemId, int $version): array
    {
        $this->revisionId($kind, $itemId, $version);

        $checkpoint = $this->connection()->fetchAssociative(
            'SELECT id, version FROM revisions'
            . ' WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item AND is_checkpoint = 1 AND version <= :version ORDER BY version DESC LIMIT 1',
            ['kind' => $kind, 'item' => $itemId, 'version' => $version],
        );

        $state = [];
        $from = 0;
        if ($checkpoint !== false) {
            $from = $this->asInt($checkpoint['version']);
            $rows = $this->connection()->fetchAllAssociative(
                'SELECT ch.path, ch.label, ch.id_languages, v.content'
                . ' FROM revision_changes ch JOIN revision_values v ON v.id = ch.id_after_values'
                . ' WHERE ch.id_revisions = :rev AND ch.is_snapshot = 1',
                ['rev' => $this->asInt($checkpoint['id'])],
            );
            foreach ($rows as $row) {
                $part = $this->partFromRow($row);
                $state[$part->identity()] = $part;
            }
        }

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT ch.path, ch.label, ch.id_languages, ch.id_after_values, v.content'
            . ' FROM revisions r'
            . ' JOIN revision_changes ch ON ch.id_revisions = r.id AND ch.is_snapshot = 0'
            . ' LEFT JOIN revision_values v ON v.id = ch.id_after_values'
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item AND r.version > :from AND r.version <= :to ORDER BY r.version, ch.id',
            ['kind' => $kind, 'item' => $itemId, 'from' => $from, 'to' => $version],
        );
        foreach ($rows as $row) {
            if ($row['id_after_values'] === null) {
                unset($state[RevisionPart::identityOf($this->asString($row['path']), $this->asIntOrNull($row['id_languages']))]);
                continue;
            }
            $part = $this->partFromRow($row);
            $state[$part->identity()] = $part;
        }

        return $state;
    }

    /**
     * The parts a snapshot revision (a checkpoint written whole, {@see RevisionJournal::appendSnapshot()}) holds, read from that
     * revision alone, optionally only the ones of some paths. Cheaper than {@see RevisionJournal::stateAt()} for the kinds that
     * store every version whole (a published page): one revision, no walk from an earlier checkpoint.
     *
     * @param list<string>|null $paths only the parts with these paths; null: all
     * @return array<string, RevisionPart> keyed by {@see RevisionPart::identity()}
     * @throws ServiceException 404 when the item has no such version
     */
    public function snapshotParts(string $kind, int $itemId, int $version, ?array $paths = null): array
    {
        $revisionId = $this->revisionId($kind, $itemId, $version);

        $sql = 'SELECT ch.path, ch.label, ch.id_languages, v.content'
            . ' FROM revision_changes ch JOIN revision_values v ON v.id = ch.id_after_values'
            . ' WHERE ch.id_revisions = :rev AND ch.is_snapshot = 1';
        $params = ['rev' => $revisionId];
        $types = [];
        if ($paths !== null) {
            if ($paths === []) {
                return [];
            }
            $sql .= ' AND ch.path IN (:paths)';
            $params['paths'] = $paths;
            $types['paths'] = ArrayParameterType::STRING;
        }

        $state = [];
        foreach ($this->connection()->fetchAllAssociative($sql . ' ORDER BY ch.id', $params, $types) as $row) {
            $part = $this->partFromRow($row);
            $state[$part->identity()] = $part;
        }

        return $state;
    }

    /**
     * The difference between two versions of an item (from the older state to the newer, or the other way round
     * if asked so).
     *
     * @return list<array{before: ?RevisionPart, after: ?RevisionPart}>
     * @throws ServiceException 404 when the item lacks one of the versions
     */
    public function compare(string $kind, int $itemId, int $fromVersion, int $toVersion): array
    {
        return RevisionJournal::diff($this->stateAt($kind, $itemId, $fromVersion), $this->stateAt($kind, $itemId, $toVersion));
    }

    /** The version the item had at a moment: its latest revision at or before it, null when it had none yet. */
    public function versionAt(string $kind, int $itemId, \DateTimeInterface $at): ?int
    {
        $version = $this->connection()->fetchOne(
            'SELECT version FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item AND created_at <= :at ORDER BY version DESC LIMIT 1',
            [
                'kind' => $kind,
                'item' => $itemId,
                'at' => \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        return $version === false ? null : $this->asInt($version);
    }

    private function headerSelect(string $changedPartsExpression): string
    {
        return 'SELECT r.version, r.created_at, r.restored_from_version, r.is_checkpoint, r.content_ref, r.page_ref, r.membership_ref,'
            . ' r.actor_kind, r.id_scheduled_jobs, r.label, r.published_at, r.hidden_at,'
            . ' op.lookup_code AS operation, src.lookup_code AS source,'
            . ' r.id_users, COALESCE(NULLIF(u.name, \'\'), u.user_name) AS user_name,'
            . ' r.id_impersonating_users, COALESCE(NULLIF(iu.name, \'\'), iu.user_name) AS impersonator_name,'
            . ' (' . $changedPartsExpression . ') AS changed_fields'
            . ' FROM revisions r'
            . ' JOIN lookups op ON op.id = r.id_operations'
            . ' JOIN lookups src ON src.id = r.id_sources'
            . ' LEFT JOIN users u ON u.id = r.id_users'
            . ' LEFT JOIN users iu ON iu.id = r.id_impersonating_users';
    }

    /**
     * A list-history header: no integer user id, no job id, no membership ref.
     * Accepts a journal row or the admin `headerItem()` shape.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function publicHeaderItem(array $row, int $viewerId): array
    {
        $item = isset($row['operation'], $row['actor']) ? $row : $this->headerItem($row);
        $actor = is_array($item['actor'] ?? null) ? $item['actor'] : null;
        $actorId = $actor !== null && isset($actor['id']) && is_numeric($actor['id']) ? (int) $actor['id'] : null;

        return [
            'version' => $item['version'] ?? 0,
            'created_at' => $item['created_at'] ?? null,
            'operation' => $item['operation'] ?? '',
            'source' => $item['source'] ?? '',
            'actor_kind' => $item['actor_kind'] ?? '',
            'actor' => [
                'name' => $actor['name'] ?? null,
                'is_self' => $actorId !== null && $viewerId > 0 && $actorId === $viewerId,
            ],
            'impersonated_by' => null,
            'restored_from_version' => $item['restored_from_version'] ?? null,
            'changed_fields' => $item['changed_fields'] ?? 0,
            'is_checkpoint' => (bool) ($item['is_checkpoint'] ?? false),
            'content_ref' => $item['content_ref'] ?? null,
            'page_ref' => $item['page_ref'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function headerItem(array $row): array
    {
        $item = [
            'version' => $this->asInt($row['version']),
            'created_at' => $this->utc($row['created_at']),
            'operation' => $this->asString($row['operation']),
            'source' => $this->asString($row['source']),
            'actor_kind' => $this->asString($row['actor_kind']),
            'actor' => $row['id_users'] !== null
                ? ['id' => $this->asInt($row['id_users']), 'name' => $this->asStringOrNull($row['user_name'])]
                : null,
            'impersonated_by' => $row['id_impersonating_users'] !== null
                ? ['id' => $this->asInt($row['id_impersonating_users']), 'name' => $this->asStringOrNull($row['impersonator_name'])]
                : null,
            'job_id' => $row['id_scheduled_jobs'] !== null ? $this->asInt($row['id_scheduled_jobs']) : null,
            'restored_from_version' => $row['restored_from_version'] !== null ? $this->asInt($row['restored_from_version']) : null,
            'changed_fields' => $this->asInt($row['changed_fields']),
            'is_checkpoint' => (bool) $row['is_checkpoint'],
            'content_ref' => $this->asStringOrNull($row['content_ref'] ?? null),
            'page_ref' => $this->asStringOrNull($row['page_ref'] ?? null),
        ];

        // Only on a record revision whose owner has a membership history: the groups and roles the owner held then.
        if ($row['membership_ref'] !== null) {
            $item['membership_ref'] = $this->asString($row['membership_ref']);
        }

        // Only for the kinds that use them (page versions); records never carry these.
        if ($row['label'] !== null) {
            $item['label'] = $this->asString($row['label']);
        }
        if ($row['published_at'] !== null) {
            $item['published_at'] = $this->utc($row['published_at']);
        }
        if ($row['hidden_at'] !== null) {
            $item['hidden_at'] = $this->utc($row['hidden_at']);
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function partFromRow(array $row): RevisionPart
    {
        return new RevisionPart(
            $this->asString($row['path']),
            $this->asStringOrNull($row['label']),
            $this->asIntOrNull($row['id_languages']),
            $this->asString($row['content']),
        );
    }

    private function revisionId(string $kind, int $itemId, int $version): int
    {
        $id = $this->connection()->fetchOne(
            'SELECT id FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item AND version = :version',
            ['kind' => $kind, 'item' => $itemId, 'version' => $version],
        );
        if ($id === false) {
            $this->throwNotFound('Version not found');
        }

        return $this->asInt($id);
    }

    private function utc(mixed $value): string
    {
        $text = $this->asString($value);
        try {
            return (new \DateTimeImmutable($text, new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
        } catch (\Exception) {
            return $text;
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

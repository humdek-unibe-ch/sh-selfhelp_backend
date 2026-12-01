<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use App\Exception\ServiceException;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The revision journal (contract C2): the one history of every versioned item, whatever its kind.
 *
 * Tables: `revisions` (one header per persisted change: who, what, through which door, with which software),
 * `revision_changes` (what the revision did to each part of the item) and `revision_values` (the immutable
 * values, stored once per scope). A kind of item does not add a table: it supplies a {@see RevisionKindAdapter}
 * that splits its content into {@see RevisionPart}s and names its erasure scope (`record:12`).
 *
 * Writing. The caller owns the item and its version: it holds the item locked, advances the version, and then
 * calls {@see self::append()} (a change) or {@see self::appendSnapshot()} (a starting point) inside the
 * transaction of the change, so data, version and history commit or roll back together. A revision exists only
 * for a change that was persisted; the unique `(kind, item_id, version)` means two writers can never both
 * create the same version.
 *
 * Storage. Changes point at values; an unchanged part costs nothing and a value that comes back (a revert) reuses
 * the stored one. A value whose digest matches is reused only after the bytes are compared. Every
 * {@see self::CHECKPOINT_EVERY} versions a checkpoint also lists the whole state (references, not copies), so a past
 * state is rebuilt from the nearest checkpoint, never from the beginning.
 *
 * Reading. Only this class reads the journal. Live reads of an item (the data store, a page that is served) never
 * touch it (rule 5.6b): a client that is served current data costs no journal query.
 *
 * Limit, stated plainly: reuse works on whole values. A one-character edit inside a 10 MB value stores the
 * changed 10 MB value again.
 */
final class RevisionJournal extends BaseService
{
    /** A checkpoint (full state by reference) is written at every Nth version of an item. */
    public const CHECKPOINT_EVERY = 20;

    public const MAX_PAGE_SIZE = 100;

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

    private const INSERT_CHUNK = 200;


    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupService $lookupService,
    ) {
    }

    // ------------------------------------------------------------------
    // Writing (inside the caller's open transaction)
    // ------------------------------------------------------------------

    /**
     * Store one persisted change of an item as the next revision.
     *
     * Every {@see self::CHECKPOINT_EVERY}th version is a checkpoint and also stores `$stateAfter`.
     *
     * @param list<array{before: ?RevisionPart, after: ?RevisionPart}> $changes what changed ({@see self::diff()}); may be empty (the delete of an empty record)
     * @param array<string, RevisionPart>|null $stateAfter the whole state after the change; required for a checkpoint version
     * @return int the id of the revision header
     */
    public function append(RevisionDraft $draft, array $changes, ?array $stateAfter = null): int
    {
        $this->assertInTransaction();

        $checkpoint = $draft->version % self::CHECKPOINT_EVERY === 0;
        if ($checkpoint && $stateAfter === null) {
            throw new \LogicException('A checkpoint version stores the state after the change; pass it.');
        }

        $revisionId = $this->insertHeader($draft, $checkpoint);

        $known = [];
        $entries = [];
        foreach ($changes as $change) {
            $part = $change['after'] ?? $change['before'];
            if ($part === null) {
                continue;
            }
            $entries[] = [
                'part' => $part,
                'before' => $change['before'] !== null ? $this->valueId($draft->scopeKey, $change['before']->value, $known) : null,
                'after' => $change['after'] !== null ? $this->valueId($draft->scopeKey, $change['after']->value, $known) : null,
                'snapshot' => false,
            ];
        }
        if ($checkpoint) {
            foreach ($stateAfter as $part) {
                $entries[] = ['part' => $part, 'before' => null, 'after' => $this->valueId($draft->scopeKey, $part->value, $known), 'snapshot' => true];
            }
        }
        $this->insertEntries($revisionId, $entries);

        return $revisionId;
    }

    /**
     * Store the whole state of an item as a checkpoint revision: the starting point of an item whose history begins
     * after it already existed (the `baseline`), or a version that is stored whole.
     *
     * @param array<string, RevisionPart> $parts
     * @return int the id of the revision header
     */
    public function appendSnapshot(RevisionDraft $draft, array $parts): int
    {
        $this->assertInTransaction();

        $revisionId = $this->insertHeader($draft, true);

        $known = [];
        $entries = [];
        foreach ($parts as $part) {
            $entries[] = ['part' => $part, 'before' => null, 'after' => $this->valueId($draft->scopeKey, $part->value, $known), 'snapshot' => true];
        }
        $this->insertEntries($revisionId, $entries);

        return $revisionId;
    }

    /**
     * What differs between two states of an item, from `$before` to `$after`.
     *
     * @param array<string, RevisionPart> $before
     * @param array<string, RevisionPart> $after
     * @return list<array{before: ?RevisionPart, after: ?RevisionPart}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $identity => $part) {
            $old = $before[$identity] ?? null;
            if ($old === null || $old->value !== $part->value) {
                $changes[] = ['before' => $old, 'after' => $part];
            }
        }
        foreach ($before as $identity => $part) {
            if (!isset($after[$identity])) {
                $changes[] = ['before' => $part, 'after' => null];
            }
        }

        return $changes;
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    public function hasRevisions(string $kind, int $itemId): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM revisions WHERE kind = :kind AND item_id = :item LIMIT 1',
            ['kind' => $kind, 'item' => $itemId],
        ) !== false;
    }

    /** The highest version the journal holds for the item, 0 when it holds none. */
    public function currentVersion(string $kind, int $itemId): int
    {
        $version = $this->connection()->fetchOne(
            'SELECT MAX(version) FROM revisions WHERE kind = :kind AND item_id = :item',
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
        $pageSize = min(self::MAX_PAGE_SIZE, max(1, $pageSize));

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
            . ' WHERE r.kind = :kind AND r.item_id = :item' . $pathFilter,
            $params,
            $types,
        ));

        $rows = $this->connection()->fetchAllAssociative(
            $this->headerSelect($countExpression)
            . ' WHERE r.kind = :kind AND r.item_id = :item' . $pathFilter . ' ORDER BY r.version DESC LIMIT :limit OFFSET :offset',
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
     * Who, when, how of one revision (the header of {@see self::history()}).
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
            $this->headerSelect($countExpression) . ' WHERE r.kind = :kind AND r.item_id = :item AND r.version = :version',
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
     * @param bool $includeHidden also the revisions that were hidden from the list ({@see self::hide()})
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
            . ' WHERE r.kind = :kind AND r.item_id = :item' . $filter,
            $params,
            $types,
        ));

        $rows = $this->connection()->fetchAllAssociative(
            $this->headerSelect('SELECT COUNT(*) FROM revision_changes ch WHERE ch.id_revisions = r.id AND ch.is_snapshot = 0')
            . ' WHERE r.kind = :kind AND r.item_id = :item' . $filter . ' ORDER BY r.version DESC LIMIT :limit OFFSET :offset',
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
     * Take a revision out of the lists ("delete" a page version): the revision, its values and every record that
     * names it stay, so a reference to it still resolves with {@see self::stateAt()}. Runs in the caller's
     * transaction.
     *
     * @return bool false when the revision does not exist or is hidden already
     */
    public function hide(string $kind, int $itemId, int $version): bool
    {
        $this->assertInTransaction();

        return (int) $this->connection()->executeStatement(
            'UPDATE revisions SET hidden_at = :at WHERE kind = :kind AND item_id = :item AND version = :version AND hidden_at IS NULL',
            [
                'at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'kind' => $kind,
                'item' => $itemId,
                'version' => $version,
            ],
        ) === 1;
    }

    /**
     * The content reference one revision was written with (contract C19), null when that write named none or the
     * revision does not exist. A restore reads it to apply the reference of the state it brings back.
     */
    public function contentRefOf(string $kind, int $itemId, int $version): ?string
    {
        $ref = $this->connection()->fetchOne(
            'SELECT content_ref FROM revisions WHERE kind = :kind AND item_id = :item AND version = :version',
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
            'SELECT page_ref FROM revisions WHERE kind = :kind AND item_id = :item AND version = :version',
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
            . ' WHERE kind = :kind AND item_id = :item AND is_checkpoint = 1 AND version <= :version ORDER BY version DESC LIMIT 1',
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
            . ' WHERE r.kind = :kind AND r.item_id = :item AND r.version > :from AND r.version <= :to ORDER BY r.version, ch.id',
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
     * The parts a snapshot revision (a checkpoint written whole, {@see self::appendSnapshot()}) holds, read from that
     * revision alone, optionally only the ones of some paths. Cheaper than {@see self::stateAt()} for the kinds that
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
        return self::diff($this->stateAt($kind, $itemId, $fromVersion), $this->stateAt($kind, $itemId, $toVersion));
    }

    /** The version the item had at a moment: its latest revision at or before it, null when it had none yet. */
    public function versionAt(string $kind, int $itemId, \DateTimeInterface $at): ?int
    {
        $version = $this->connection()->fetchOne(
            'SELECT version FROM revisions WHERE kind = :kind AND item_id = :item AND created_at <= :at ORDER BY version DESC LIMIT 1',
            [
                'kind' => $kind,
                'item' => $itemId,
                'at' => \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        return $version === false ? null : $this->asInt($version);
    }

    // ------------------------------------------------------------------
    // Erasure (the only way history is removed)
    // ------------------------------------------------------------------

    /**
     * Erase one scope: its revisions, their changes and their values. The files the erased values named are
     * returned in {@see ErasedHistory::$fileKeys}; they are deleted by the caller after its commit.
     *
     * Runs inside the caller's transaction and deletes explicitly, in foreign-key order, instead of leaning on cascades:
     * an erasure must keep working if a constraint is ever relaxed, and it has to count what it removed.
     *
     * @param RevisionKindAdapter|null $adapter names the files in the values; null when the values name none
     */
    public function eraseScope(string $scopeKey, ?RevisionKindAdapter $adapter = null): ErasedHistory
    {
        $db = $this->connection();
        $params = ['scope' => $scopeKey];

        $fileKeys = $this->fileKeys($adapter, [
            'SELECT v.content FROM revision_values v WHERE v.scope_key = :scope AND v.content LIKE :marker',
        ], $params);

        $changes = (int) $db->executeStatement(
            'DELETE ch FROM revision_changes ch JOIN revisions rv ON rv.id = ch.id_revisions WHERE rv.scope_key = :scope',
            $params,
        );
        $values = (int) $db->executeStatement('DELETE FROM revision_values WHERE scope_key = :scope', $params);
        $revisions = (int) $db->executeStatement('DELETE FROM revisions WHERE scope_key = :scope', $params);

        return new ErasedHistory($revisions, $changes, $values, 0, $fileKeys);
    }

    /**
     * Erase the scopes of many items of one kind at once: every revision of the selected items, their changes, and
     * the values of the scopes they lived in (one scope per item, as the adapter names it).
     *
     * `$itemIdsSql` is a trusted fragment written by the adapter's owner, never user input: a sub-select of item ids
     * (for example `SELECT id FROM data_rows WHERE id_users = :scope`); its values go in `$params`. The names `kind`
     * and `marker` are used here and must not be reused.
     *
     * @param array<string, mixed> $params
     * @param array<string, ArrayParameterType|ParameterType> $types
     */
    public function eraseItemScopes(RevisionKindAdapter $adapter, string $itemIdsSql, array $params = [], array $types = []): ErasedHistory
    {
        $db = $this->connection();
        $params['kind'] = $adapter->kind();
        $scopes = '(SELECT DISTINCT sr.scope_key FROM revisions sr WHERE sr.kind = :kind AND sr.item_id IN (' . $itemIdsSql . '))';

        $fileKeys = $this->fileKeys($adapter, [
            'SELECT v.content FROM revision_values v JOIN ' . $scopes . ' s ON s.scope_key = v.scope_key WHERE v.content LIKE :marker',
        ], $params, $types);

        $changes = (int) $db->executeStatement(
            'DELETE ch FROM revision_changes ch JOIN revisions rv ON rv.id = ch.id_revisions'
            . ' WHERE rv.kind = :kind AND rv.item_id IN (' . $itemIdsSql . ')',
            $params,
            $types,
        );
        // The values go while the headers that name their scopes still exist.
        $values = (int) $db->executeStatement(
            'DELETE v FROM revision_values v JOIN ' . $scopes . ' s ON s.scope_key = v.scope_key',
            $params,
            $types,
        );
        $revisions = (int) $db->executeStatement(
            'DELETE FROM revisions WHERE kind = :kind AND item_id IN (' . $itemIdsSql . ')',
            $params,
            $types,
        );

        return new ErasedHistory($revisions, $changes, $values, 0, $fileKeys);
    }

    /**
     * Detach a removed person from the history that stays: the actor, the administrator behind an impersonation
     * session and the owner. The content stays, the person goes (the same policy as the audit rows).
     *
     * @return int how many links were cleared
     */
    public function detachUser(int $userId): int
    {
        $db = $this->connection();
        $detached = 0;
        foreach (['id_users', 'id_impersonating_users', 'id_owner_users'] as $column) {
            $detached += (int) $db->executeStatement("UPDATE revisions SET $column = NULL WHERE $column = :user", ['user' => $userId]);
        }

        return $detached;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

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
            'SELECT id FROM revisions WHERE kind = :kind AND item_id = :item AND version = :version',
            ['kind' => $kind, 'item' => $itemId, 'version' => $version],
        );
        if ($id === false) {
            $this->throwNotFound('Version not found');
        }

        return $this->asInt($id);
    }

    private function insertHeader(RevisionDraft $draft, bool $checkpoint): int
    {
        $trace = $draft->trace;
        $this->connection()->executeStatement(
            'INSERT INTO revisions (kind, item_id, version, scope_key, created_at, id_users, id_impersonating_users, actor_kind,'
            . ' id_owner_users, id_sources, id_operations, id_transactions, id_scheduled_jobs, writer, content_ref, page_ref,'
            . ' membership_ref, random_seed, restored_from_version, is_checkpoint, label, published_at)'
            . ' VALUES (:kind, :item, :version, :scope, :at, :actor, :impersonator, :actorKind, :owner, :source, :operation,'
            . ' :tx, :job, :writer, :contentRef, :pageRef, :membershipRef, :seed, :restored, :checkpoint, :label, :published)',
            [
                'kind' => $draft->kind,
                'item' => $draft->itemId,
                'version' => $draft->version,
                'scope' => $draft->scopeKey,
                'at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'actor' => $trace->userId,
                'impersonator' => $trace->impersonatingUserId,
                'actorKind' => $trace->actorKind->value,
                'owner' => $draft->ownerUserId,
                'source' => $this->lookupId(LookupService::DATA_REVISION_SOURCES, $draft->source),
                'operation' => $this->lookupId(LookupService::DATA_REVISION_OPERATIONS, $draft->operation),
                'tx' => $draft->transactionId,
                'job' => $trace->scheduledJobId,
                'writer' => $trace->writer,
                'contentRef' => $draft->contentRef,
                'pageRef' => $draft->pageRef,
                'membershipRef' => $draft->membershipRef,
                'seed' => $draft->randomSeed,
                'restored' => $draft->restoredFromVersion,
                'checkpoint' => $checkpoint ? 1 : 0,
                'label' => $draft->label,
                'published' => $draft->publishedAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        return $this->asInt($this->connection()->lastInsertId());
    }

    /**
     * @param list<array{part: RevisionPart, before: ?int, after: ?int, snapshot: bool}> $entries
     */
    private function insertEntries(int $revisionId, array $entries): void
    {
        foreach (array_chunk($entries, self::INSERT_CHUNK) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $index => $entry) {
                $placeholders[] = "(:rev$index, :path$index, :label$index, :lang$index, :snap$index, :before$index, :after$index)";
                $params["rev$index"] = $revisionId;
                $params["path$index"] = $entry['part']->path;
                $params["label$index"] = $entry['part']->label !== null ? mb_substr($entry['part']->label, 0, 255) : null;
                $params["lang$index"] = $entry['part']->languageId;
                $params["snap$index"] = $entry['snapshot'] ? 1 : 0;
                $params["before$index"] = $entry['before'];
                $params["after$index"] = $entry['after'];
            }
            $this->connection()->executeStatement(
                'INSERT INTO revision_changes (id_revisions, path, label, id_languages, is_snapshot, id_before_values, id_after_values)'
                . ' VALUES ' . implode(', ', $placeholders),
                $params,
            );
        }
    }

    /**
     * The id of the stored value with exactly this content in this scope, stored now when there is none. The digest
     * finds the candidates; the bytes decide, so a collision can never hand out someone else's content (a different
     * value with the same digest is stored beside the other: the index is not unique). The scope is the item, which
     * the caller holds locked.
     *
     * @param array<string, array{id: int, content: string}> $known values of this scope already resolved by the current call, by digest
     */
    private function valueId(string $scopeKey, string $content, array &$known): int
    {
        $hash = hash('sha256', $content);
        if (isset($known[$hash]) && $known[$hash]['content'] === $content) {
            return $known[$hash]['id'];
        }
        $length = strlen($content);

        $existing = $this->connection()->fetchOne(
            'SELECT id FROM revision_values WHERE scope_key = :scope AND content_hash = :hash'
            . ' AND byte_length = :length AND BINARY content = BINARY :content LIMIT 1',
            ['scope' => $scopeKey, 'hash' => $hash, 'length' => $length, 'content' => $content],
        );
        if ($existing !== false) {
            $id = $this->asInt($existing);
            $known[$hash] = ['id' => $id, 'content' => $content];

            return $id;
        }

        $this->connection()->executeStatement(
            'INSERT INTO revision_values (scope_key, content_hash, byte_length, encoding_version, content)'
            . ' VALUES (:scope, :hash, :length, :encoding, :content)',
            ['scope' => $scopeKey, 'hash' => $hash, 'length' => $length, 'encoding' => 1, 'content' => $content],
        );
        $id = $this->asInt($this->connection()->lastInsertId());
        $known[$hash] = ['id' => $id, 'content' => $content];

        return $id;
    }

    /**
     * The distinct file keys named by the values the queries return.
     *
     * @param list<string> $queries each selects one value column and takes `:marker` plus the given parameters
     * @param array<string, mixed> $params
     * @param array<string, ArrayParameterType|ParameterType> $types
     * @return list<string>
     */
    private function fileKeys(?RevisionKindAdapter $adapter, array $queries, array $params, array $types = []): array
    {
        $marker = $adapter?->fileMarker();
        if ($adapter === null || $marker === null) {
            return [];
        }

        $params['marker'] = $marker;
        $keys = [];
        foreach ($queries as $sql) {
            foreach ($this->connection()->iterateColumn($sql, $params, $types) as $value) {
                if (!is_string($value)) {
                    continue;
                }
                foreach ($adapter->fileKeysIn($value) as $key) {
                    $keys[$key] = true;
                }
            }
        }

        return array_map('strval', array_keys($keys));
    }

    private function lookupId(string $type, string $code): int
    {
        $id = $this->lookupService->getLookupIdByCode($type, $code);
        if ($id === null) {
            throw new ServiceException("Lookup $type/$code is missing", Response::HTTP_INTERNAL_SERVER_ERROR);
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

    private function assertInTransaction(): void
    {
        if (!$this->connection()->isTransactionActive()) {
            throw new \LogicException('The revision journal is written inside the transaction of the change it describes.');
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

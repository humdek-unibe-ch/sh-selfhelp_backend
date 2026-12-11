<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use App\Exception\ServiceException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;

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
 * for a change that was persisted; the unique `(id_revision_kinds, item_id, version)` means two writers can never both
 * create the same version.
 *
 * Storage. Changes point at values; an unchanged part costs nothing and a value that comes back (a revert) reuses
 * the stored one. A value whose digest matches is reused only after the bytes are compared. Every
 * {@see self::CHECKPOINT_EVERY} versions a checkpoint also lists the whole state (references, not copies), so a past
 * state is rebuilt from the nearest checkpoint, never from the beginning.
 *
 * Reading. Only the journal reads the journal. Live reads of an item (the data store, a page that is served) never
 * touch it (rule 5.6b): a client that is served current data costs no journal query.
 *
 * Limit, stated plainly: reuse works on whole values. A one-character edit inside a 10 MB value stores the
 * changed 10 MB value again.
 *
 * This class is the entry point; the work is done by {@see RevisionJournalWriter}, {@see RevisionJournalReader}
 * and {@see RevisionJournalEraser} (task 2026-12-08-architecture-cleanup part 10).
 */
final class RevisionJournal
{
    /** A checkpoint (full state by reference) is written at every Nth version of an item. */
    public const CHECKPOINT_EVERY = 20;

    public const MAX_PAGE_SIZE = 100;

    public function __construct(
        private readonly RevisionJournalWriter $writer,
        private readonly RevisionJournalReader $reader,
        private readonly RevisionJournalEraser $eraser,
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
        return $this->writer->append($draft, $changes, $stateAfter);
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
        return $this->writer->appendSnapshot($draft, $parts);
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
        return $this->reader->hasRevisions($kind, $itemId);
    }

    /** The highest version the journal holds for the item, 0 when it holds none. */
    public function currentVersion(string $kind, int $itemId): int
    {
        return $this->reader->currentVersion($kind, $itemId);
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
        return $this->reader->history($kind, $itemId, $page, $pageSize, $allowedPaths);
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
        return $this->reader->header($kind, $itemId, $version, $allowedPaths);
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
        return $this->reader->headers($kind, $itemId, $operations, $includeHidden, $limit, $offset);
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
        return $this->writer->hide($kind, $itemId, $version);
    }

    /**
     * The content reference one revision was written with (contract C19), null when that write named none or the
     * revision does not exist. A restore reads it to apply the reference of the state it brings back.
     */
    public function contentRefOf(string $kind, int $itemId, int $version): ?string
    {
        return $this->reader->contentRefOf($kind, $itemId, $version);
    }

    /**
     * The page reference one revision was written with (contract C15), null when that write named none or the
     * revision does not exist.
     */
    public function pageRefOf(string $kind, int $itemId, int $version): ?string
    {
        return $this->reader->pageRefOf($kind, $itemId, $version);
    }

    /**
     * What one revision changed, part by part.
     *
     * @return list<RevisionChangeRow>
     * @throws ServiceException 404 when the item has no such version
     */
    public function changes(string $kind, int $itemId, int $version): array
    {
        return $this->reader->changes($kind, $itemId, $version);
    }

    /**
     * The parts as they stood after the given version, rebuilt from the nearest checkpoint at or before it.
     *
     * @return array<string, RevisionPart> keyed by {@see RevisionPart::identity()}
     * @throws ServiceException 404 when the item has no such version
     */
    public function stateAt(string $kind, int $itemId, int $version): array
    {
        return $this->reader->stateAt($kind, $itemId, $version);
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
        return $this->reader->snapshotParts($kind, $itemId, $version, $paths);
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
        return $this->reader->compare($kind, $itemId, $fromVersion, $toVersion);
    }

    /** The version the item had at a moment: its latest revision at or before it, null when it had none yet. */
    public function versionAt(string $kind, int $itemId, \DateTimeInterface $at): ?int
    {
        return $this->reader->versionAt($kind, $itemId, $at);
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
        return $this->eraser->eraseScope($scopeKey, $adapter);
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
        return $this->eraser->eraseItemScopes($adapter, $itemIdsSql, $params, $types);
    }

    /**
     * Detach a removed person from the history that stays: the actor, the administrator behind an impersonation
     * session and the owner. The content stays, the person goes (the same policy as the audit rows).
     *
     * @return int how many links were cleared
     */
    public function detachUser(int $userId): int
    {
        return $this->eraser->detachUser($userId);
    }

}

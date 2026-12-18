<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataRevision;

use App\Exception\ServiceException;
use App\Repository\DataRowRepository;
use App\Service\CMS\FormFileUploadService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\MembershipRevisionAdapter;
use App\Service\Revision\RevisionChangeRow;
use App\Service\Revision\RevisionDraft;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Service\Revision\RevisionTraceResolver;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The history of every change to a record of the generic data store, and the
 * version protocol that stops two saves from overwriting each other.
 *
 * This is the record side of the revision journal ({@see RevisionJournal}, contract C2): the journal stores
 * headers, changes and values for every kind of item; this service is the `record` adapter's front. It owns what
 * only a record has: the version on the row, the record lock, the cells as parts, and the shape the record
 * history endpoints answer with.
 *
 * Writing. `DataService` is the only writer of the store. Inside the same
 * database transaction as the change it:
 *  1. takes the record lock and reads the version ({@see lockVersion()}),
 *  2. refuses a stale save ({@see assertExpectedVersion()}, HTTP 409),
 *  3. changes the cells,
 *  4. records the change ({@see recordChange()}): the version moves forward by
 *     exactly one with a single conditional statement, and one revision with its
 *     field changes is stored. A change that changes nothing stores nothing.
 * The record lock serialises the writers of one record, so a second save of the
 * same version waits, then finds the version moved and is refused. Failure at
 * any step rolls back the data, the version and the history together.
 *
 * Storage. A revision names who (the actor, the kind of actor, the job that ran, the software that wrote), when,
 * how and through which door. Its changes name the field by its stable key (with the label it had) and point at
 * immutable values stored once per record; unchanged fields cost nothing, and a value that comes back (a revert)
 * reuses the stored one. A value whose digest matches is reused only after the bytes are compared. Every
 * {@see self::CHECKPOINT_EVERY} versions a checkpoint also lists the whole state (references, not copies), so a
 * past state is rebuilt from the nearest checkpoint, never from the beginning. Records that existed before history
 * began get a `baseline` revision the first time they change; no earlier authorship is invented.
 *
 * Limit, stated plainly: reuse works on whole values. A one-character edit
 * inside a 10 MB value stores the changed 10 MB value again.
 */
final class DataRevisionService extends BaseService
{
    /** A checkpoint (full state by reference) is written at every Nth version. */
    public const CHECKPOINT_EVERY = RevisionJournal::CHECKPOINT_EVERY;

    /** A value sent to a client is cut at this many bytes and flagged as truncated. */
    public const VALUE_PREVIEW_BYTES = 65536;

    public const MAX_PAGE_SIZE = RevisionJournal::MAX_PAGE_SIZE;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionJournal $journal,
        private readonly RecordRevisionAdapter $adapter,
        private readonly RevisionTraceResolver $traces,
        private readonly ClockInterface $clock,
        private readonly DataRowRepository $rows,
    ) {
    }

    // ------------------------------------------------------------------
    // Write protocol (inside the caller's open transaction)
    // ------------------------------------------------------------------

    /**
     * Take the record lock and return the record as it is under it: the latest
     * committed version, owner, trigger type and deletion marker. The guards of an
     * interactive write decide on this, not on an entity that was loaded before the lock.
     *
     * @throws ServiceException 404 when the record does not exist
     */
    public function lockRecord(int $recordId): LockedRecord
    {
        $this->assertInTransaction();
        $row = $this->connection()->fetchAssociative(
            'SELECT id_data_tables, version, id_users, id_action_trigger_types, deleted_at FROM data_rows WHERE id = :id FOR UPDATE',
            ['id' => $recordId],
        );
        if ($row === false) {
            $this->throwNotFound('Record not found');
        }

        return new LockedRecord(
            $recordId,
            $this->asInt($row['id_data_tables'] ?? null),
            $this->asInt($row['version'] ?? null),
            $this->asIntOrNull($row['id_users'] ?? null),
            $this->asIntOrNull($row['id_action_trigger_types'] ?? null),
            ($row['deleted_at'] ?? null) !== null,
        );
    }

    /**
     * Refuse a save that was based on an older version than the record has now.
     *
     * A person's request (`$context->interactive`) must name the version it saw: a
     * missing or impossible one is refused with 400 and never reaches the
     * comparison. A trusted system writer (job, import) has no draft to protect and
     * passes none; that is the only way to skip the comparison and a client cannot
     * choose it.
     *
     * @throws ServiceException 400 when an interactive write names no valid version, 409 with the expected and the current version
     */
    public function assertExpectedVersion(int $recordId, int $currentVersion, ?int $expectedVersion, bool $required = false): void
    {
        if ($required && ($expectedVersion === null || $expectedVersion < 1)) {
            throw ServiceException::withText(
                'expected_version_required',
                'The version of the entry you are changing is required (expected_version).',
                Response::HTTP_BAD_REQUEST,
                ['reason' => 'expected_version_required', 'record_id' => $this->rows->findPublicIdById($recordId)],
            );
        }
        if ($expectedVersion === null || $expectedVersion === $currentVersion) {
            return;
        }

        throw $this->conflict($recordId, $expectedVersion, $currentVersion);
    }

    /**
     * What the record holds right now, by stable field key and language.
     *
     * @return array<string, RevisionPart> keyed by {@see RevisionPart::identity()}
     */
    public function liveState(int $recordId): array
    {
        return $this->adapter->liveState($recordId);
    }

    /**
     * Record the creation of a record (version 1).
     *
     * @param array<string, RevisionPart> $after the cells the new record holds
     * @param int|null $ownerUserId the person the record belongs to
     */
    public function recordCreated(int $recordId, array $after, RecordWriteContext $context, ?int $transactionId, ?int $ownerUserId = null): void
    {
        $this->assertInTransaction();

        $changes = [];
        foreach ($after as $part) {
            $changes[] = ['before' => null, 'after' => $part];
        }
        $this->journal->append(
            $this->draft(
                $recordId,
                1,
                LookupService::DATA_REVISION_OPERATIONS_CREATE,
                $context,
                $transactionId,
                $ownerUserId,
            ),
            $changes,
            $after,
        );
    }

    /**
     * Record one persisted change and advance the record's version by one.
     *
     * Returns null, and writes nothing, when an update or restore changed no
     * field value. A delete is always recorded.
     *
     * @param array<string, RevisionPart> $before the cells before the change
     * @param array<string, RevisionPart> $after the cells after the change
     * @param string $operation one of the `DATA_REVISION_OPERATIONS_*` codes
     * @param int|null $ownerUserId the person the record belongs to
     * @return int|null the new version of the record, null for "nothing changed"
     */
    public function recordChange(
        int $recordId,
        int $currentVersion,
        array $before,
        array $after,
        RecordWriteContext $context,
        ?int $transactionId,
        string $operation = LookupService::DATA_REVISION_OPERATIONS_UPDATE,
        ?int $ownerUserId = null,
    ): ?int {
        $this->assertInTransaction();

        $changes = RevisionJournal::diff($before, $after);
        if ($changes === [] && $operation !== LookupService::DATA_REVISION_OPERATIONS_DELETE) {
            return null;
        }

        // A record that predates the history gets its starting point first, with
        // the state it had before this change.
        if (!$this->journal->hasRevisions(RecordRevisionAdapter::KIND, $recordId)) {
            $this->writeBaseline($recordId, $currentVersion, $before, $ownerUserId);
        }

        $next = $currentVersion + 1;
        $advanced = $this->connection()->executeStatement(
            'UPDATE data_rows SET version = :next WHERE id = :id AND version = :current',
            ['next' => $next, 'id' => $recordId, 'current' => $currentVersion],
        );
        if ($advanced !== 1) {
            // Cannot happen while the record lock is held; refusing is the safe answer if it ever does.
            throw $this->conflict($recordId, $currentVersion, $this->currentVersion($recordId));
        }

        $this->journal->append(
            $this->draft($recordId, $next, $operation, $context, $transactionId, $ownerUserId),
            $changes,
            $after,
        );

        return $next;
    }

    /**
     * Record that a record was marked as excluded from analysis, or included again (contract C12), and advance its
     * version by one.
     *
     * The mark changes no value, so the revision lists no field change: its operation names the event (`exclude` or
     * `include`) and its label carries the reason. The marks on the row are written here, by the one statement that
     * moves the version, under the caller's record lock: a reader never sees the marks and the version apart.
     *
     * @param array<string, RevisionPart> $state the cells the record holds (the mark does not change them)
     * @param string|null $reason why the record is excluded (required by the caller for an exclusion); for an inclusion an optional note
     * @param int|null $byUserId who marked the record; kept on the row for an exclusion only
     * @return int the new version of the record
     */
    public function recordExclusion(
        int $recordId,
        int $currentVersion,
        bool $exclude,
        ?string $reason,
        ?int $byUserId,
        array $state,
        RecordWriteContext $context,
        ?int $transactionId,
        ?int $ownerUserId,
    ): int {
        $this->assertInTransaction();

        // A record that predates the history gets its starting point first.
        if (!$this->journal->hasRevisions(RecordRevisionAdapter::KIND, $recordId)) {
            $this->writeBaseline($recordId, $currentVersion, $state, $ownerUserId);
        }

        $next = $currentVersion + 1;
        $advanced = $this->connection()->executeStatement(
            'UPDATE data_rows SET version = :next, excluded_at = :at, excluded_reason = :reason, id_excluded_by_users = :by'
            . ' WHERE id = :id AND version = :current',
            [
                'next' => $next,
                'at' => $exclude ? \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null,
                'reason' => $exclude ? $reason : null,
                'by' => $exclude ? $byUserId : null,
                'id' => $recordId,
                'current' => $currentVersion,
            ],
        );
        if ($advanced !== 1) {
            // Cannot happen while the record lock is held; refusing is the safe answer if it ever does.
            throw $this->conflict($recordId, $currentVersion, $this->currentVersion($recordId));
        }

        $this->journal->append(
            $this->draft(
                $recordId,
                $next,
                $exclude ? LookupService::DATA_REVISION_OPERATIONS_EXCLUDE : LookupService::DATA_REVISION_OPERATIONS_INCLUDE,
                $context,
                $transactionId,
                $ownerUserId,
                $reason,
            ),
            [],
            $state,
        );

        return $next;
    }

    // ------------------------------------------------------------------
    // Reading the history
    // ------------------------------------------------------------------

    public function currentVersion(int $recordId): int
    {
        $version = $this->connection()->fetchOne('SELECT version FROM data_rows WHERE id = :id', ['id' => $recordId]);
        if ($version === false) {
            $this->throwNotFound('Record not found');
        }

        return $this->asInt($version);
    }

    /**
     * The current version of several records at once, by record id. A record that does not
     * exist has no entry. Read live (never from a cache), so the version a page offers to a
     * client as `expected_version` is the one the record has when the page is built.
     *
     * @param list<int> $recordIds
     * @return array<int, int> record id => version
     */
    public function currentVersions(array $recordIds): array
    {
        $recordIds = array_values(array_unique(array_filter($recordIds, static fn (int $id): bool => $id > 0)));
        if ($recordIds === []) {
            return [];
        }

        $versions = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT id, version FROM data_rows WHERE id IN (:ids)',
            ['ids' => $recordIds],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $versions[$this->asInt($row['id'] ?? null)] = $this->asInt($row['version'] ?? null);
        }

        return $versions;
    }

    /**
     * One page of the record's history, newest first.
     *
     * With `$allowedFieldKeys` the page is what a reader who may see only those fields
     * may see: an update or restore that touched none of them is left out (it would
     * reveal that a hidden field changed, and by whom), and the changed-field count
     * covers only the visible fields. Creates, deletes and baselines are always shown.
     *
     * @param list<string>|null $allowedFieldKeys null: every field
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function history(int $recordId, int $page = 1, int $pageSize = 20, ?array $allowedFieldKeys = null): array
    {
        return $this->journal->history(RecordRevisionAdapter::KIND, $recordId, $page, $pageSize, $allowedFieldKeys);
    }

    /**
     * Who, when, how of one revision (the header of {@see history()}).
     *
     * @param list<string>|null $allowedFieldKeys null: every field
     * @return array<string, mixed>
     * @throws ServiceException 404 when the record has no such version
     */
    public function revisionHeader(int $recordId, int $version, ?array $allowedFieldKeys = null): array
    {
        return $this->journal->header(RecordRevisionAdapter::KIND, $recordId, $version, $allowedFieldKeys);
    }

    /**
     * The content reference one revision was written with (contract C19), null when that write
     * named none or the revision does not exist. A restore reads it to apply the reference of the
     * state it brings back.
     */
    public function contentRefOf(int $recordId, int $version): ?string
    {
        return $this->journal->contentRefOf(RecordRevisionAdapter::KIND, $recordId, $version);
    }

    /**
     * The page reference one revision was written with (contract C15), null when that write named none or the
     * revision does not exist.
     */
    public function pageRefOf(int $recordId, int $version): ?string
    {
        return $this->journal->pageRefOf(RecordRevisionAdapter::KIND, $recordId, $version);
    }

    /**
     * What one revision changed, field by field.
     *
     * @return list<array<string, mixed>>
     * @throws ServiceException 404 when the record has no such version
     */
    public function revisionChanges(int $recordId, int $version): array
    {
        $result = [];
        foreach ($this->journal->changes(RecordRevisionAdapter::KIND, $recordId, $version) as $change) {
            $result[] = $this->changeItem($change);
        }

        return $result;
    }

    /**
     * The fields as they stood after the given version, rebuilt from the nearest
     * checkpoint at or before it.
     *
     * @return array<string, RevisionPart> keyed by {@see RevisionPart::identity()}
     * @throws ServiceException 404 when the record has no such version
     */
    public function stateAt(int $recordId, int $version): array
    {
        return $this->journal->stateAt(RecordRevisionAdapter::KIND, $recordId, $version);
    }

    /**
     * The difference between two versions of a record (from the older state to
     * the newer, or the other way round if asked so).
     *
     * @return list<array<string, mixed>>
     * @throws ServiceException 404 when the record lacks one of the versions
     */
    public function compare(int $recordId, int $fromVersion, int $toVersion): array
    {
        $result = [];
        foreach ($this->journal->compare(RecordRevisionAdapter::KIND, $recordId, $fromVersion, $toVersion) as $change) {
            $part = $change['after'] ?? $change['before'];
            if ($part === null) {
                continue;
            }
            $result[] = $this->changeItem(new RevisionChangeRow(
                $part->path,
                $part->label,
                $part->languageId,
                $change['before']?->value,
                $change['after']?->value,
            ));
        }

        return $result;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function changeItem(RevisionChangeRow $change): array
    {
        [$beforeValue, $beforeCut] = $this->preview($change->before);
        [$afterValue, $afterCut] = $this->preview($change->after);

        return [
            'field_key' => $change->path,
            'field_label' => $change->label,
            'language_id' => $change->languageId ?? 0,
            'change' => $change->before === null ? 'added' : ($change->after === null ? 'removed' : 'changed'),
            'before' => $beforeValue,
            'after' => $afterValue,
            'truncated' => $beforeCut || $afterCut,
            // Stored files the value names. Internal: {@see DataRecordHistoryService} turns
            // them into names and availability, a client never receives the keys.
            'before_file_keys' => $this->fileKeysOf($change->before),
            'after_file_keys' => $this->fileKeysOf($change->after),
        ];
    }

    /**
     * @return list<string>
     */
    private function fileKeysOf(?string $value): array
    {
        if (!FormFileUploadService::cellHoldsFiles($value)) {
            return [];
        }

        return FormFileUploadService::keysIn($value);
    }

    /**
     * @return array{0: ?string, 1: bool}
     */
    private function preview(?string $value): array
    {
        if ($value === null || strlen($value) <= self::VALUE_PREVIEW_BYTES) {
            return [$value, false];
        }

        return [mb_strcut($value, 0, self::VALUE_PREVIEW_BYTES), true];
    }

    /**
     * The starting point of a record that existed before history began.
     *
     * @param array<string, RevisionPart> $state
     */
    private function writeBaseline(int $recordId, int $version, array $state, ?int $ownerUserId): void
    {
        $this->journal->appendSnapshot(
            new RevisionDraft(
                RecordRevisionAdapter::KIND,
                $recordId,
                $this->adapter->scopeKey($recordId),
                $version,
                LookupService::DATA_REVISION_OPERATIONS_BASELINE,
                LookupService::DATA_REVISION_SOURCES_SYSTEM,
                $this->traces->system(),
                $ownerUserId,
            ),
            $state,
        );
    }

    /** The header of a revision of this record: who, which door, for what content. */
    private function draft(
        int $recordId,
        int $version,
        string $operation,
        RecordWriteContext $context,
        ?int $transactionId,
        ?int $ownerUserId,
        ?string $label = null,
    ): RevisionDraft {
        return new RevisionDraft(
            RecordRevisionAdapter::KIND,
            $recordId,
            $this->adapter->scopeKey($recordId),
            $version,
            $operation,
            $context->source,
            $this->traces->forWrite($context->source, $context->interactive, $context->actorKind, $context->writer),
            $ownerUserId,
            $transactionId,
            $context->restoredFromVersion,
            $context->contentRef,
            $context->pageRef,
            $this->membershipRefOf($ownerUserId),
            $context->randomSeed,
            $label,
        );
    }

    /**
     * The version of the owner's membership that is current now (`membership:<user>@v<n>`): which groups and roles the
     * person held when the record was written. Null for a record without an owner or an owner whose groups and roles
     * never changed since the history began.
     */
    private function membershipRefOf(?int $ownerUserId): ?string
    {
        if ($ownerUserId === null) {
            return null;
        }

        $version = $this->journal->currentVersion(MembershipRevisionAdapter::KIND, $ownerUserId);

        return $version > 0 ? MembershipRevisionAdapter::refOf($ownerUserId, $version) : null;
    }

    /** The refusal names the record by its public id: clients read it, also a participant's (D327). */
    private function conflict(int $recordId, int $expectedVersion, int $currentVersion): ServiceException
    {
        return ServiceException::withText(
            'stale_version',
            'This entry was changed by someone else after you opened it. Reload it to see the current version.',
            Response::HTTP_CONFLICT,
            [
                'reason' => 'stale_version',
                'record_id' => $this->rows->findPublicIdById($recordId),
                'expected_version' => $expectedVersion,
                'current_version' => $currentVersion,
            ],
        );
    }

    private function assertInTransaction(): void
    {
        if (!$this->connection()->isTransactionActive()) {
            throw new \LogicException('The revision history is written inside the transaction of the data change.');
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

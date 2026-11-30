<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Records the history of the kinds that keep their state in ordinary rows (a group, a role, an asset, the access of
 * a page, the memberships of a user): the writer changes the rows as it always did and this class stores the
 * revision of that change in the same transaction (contract C2, rule 5.6b: the rows stay the live truth, the
 * journal is only read for history).
 *
 * The protocol, inside the writer's open transaction:
 *  1. {@see capture()} locks the row that stands for the item and reads the state before;
 *  2. the writer changes the rows;
 *  3. {@see record()} reads the state after and stores what differs as the next version.
 * {@see around()} is the three steps for a writer that has one closure; it opens a transaction when the writer has
 * none, and a writer nested in another writer of the same item (a page's routes synchronised inside the page's
 * update) records nothing of its own: the outermost one stores the whole change once. An item that existed before
 * its history began gets a `baseline` revision (the state it had before this first change, written by the platform, no earlier
 * authorship invented); an item that did not exist (`$before` is empty) starts with its own first revision. A change
 * that changes nothing stores nothing unless the write is forced (a mark deleted, a restore).
 */
final class RevisionRecorder extends BaseService
{
    /** @var array<string, true> the items a writer of this process is changing now (`kind|id`) */
    private array $open = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionJournal $journal,
        private readonly RevisionTraceResolver $traces,
    ) {
    }

    /**
     * Take the item's lock and read what it holds now.
     *
     * @return array<string, RevisionPart>
     */
    public function capture(LockableRevisionKindAdapter $adapter, int $itemId): array
    {
        $this->assertInTransaction();
        $this->connection()->executeQuery($adapter->lockSql(), ['id' => $itemId])->fetchAllAssociative();

        return $adapter->liveState($itemId);
    }

    /**
     * Store the change between `$before` and what the item holds now as the next version.
     *
     * @param array<string, RevisionPart> $before the state before the change ({@see capture()}; empty for a new item)
     * @return int|null the new version, null when nothing changed and the write is not forced
     */
    public function record(RevisionKindAdapter $adapter, int $itemId, RevisionWrite $write, array $before): ?int
    {
        $this->assertInTransaction();

        $after = $adapter->liveState($itemId);
        $changes = RevisionJournal::diff($before, $after);
        if ($changes === [] && !$write->force) {
            return null;
        }

        $kind = $adapter->kind();
        $scope = $adapter->scopeKey($itemId);
        $version = $this->journal->currentVersion($kind, $itemId);
        if ($version === 0 && $before !== []) {
            $this->journal->appendSnapshot(
                new RevisionDraft(
                    $kind,
                    $itemId,
                    $scope,
                    1,
                    LookupService::DATA_REVISION_OPERATIONS_BASELINE,
                    LookupService::DATA_REVISION_SOURCES_SYSTEM,
                    $this->traces->system(),
                    $write->ownerUserId,
                ),
                $before,
            );
            $version = 1;
        }

        $operation = $write->operation;
        if ($version === 0 && $operation === LookupService::DATA_REVISION_OPERATIONS_UPDATE) {
            // The first revision of an item that had no state before it is its creation.
            $operation = LookupService::DATA_REVISION_OPERATIONS_CREATE;
        }

        $next = $version + 1;
        $this->journal->append(
            new RevisionDraft(
                $kind,
                $itemId,
                $scope,
                $next,
                $operation,
                $write->source,
                $this->traces->forWrite($write->source, $write->interactive, $write->actorKind),
                $write->ownerUserId,
                $write->transactionId,
                $write->restoredFromVersion,
                null,
                null,
                $write->membershipRef,
                null,
                $write->label,
            ),
            $changes,
            $after,
        );

        return $next;
    }

    /**
     * Open the change of one item: take its lock and remember the state before. Nested in a change of the same item
     * the scope is inert ({@see RevisionScope::isNested()}). Every scope ends with {@see finish()} or, when the writer
     * fails, {@see abandon()}.
     *
     * @param array<string, RevisionPart>|null $before the state before, when the writer knows it (an item that is being
     *        created passes `[]`: nothing to lock or read); null: read it now
     */
    public function begin(LockableRevisionKindAdapter $adapter, int $itemId, ?array $before = null): RevisionScope
    {
        $key = $adapter->kind() . '|' . $itemId;
        if (isset($this->open[$key])) {
            return new RevisionScope($adapter, $itemId, null, false);
        }

        $ownTransaction = !$this->connection()->isTransactionActive();
        if ($ownTransaction) {
            $this->connection()->beginTransaction();
        }
        $this->open[$key] = true;

        try {
            $state = $before ?? $this->capture($adapter, $itemId);
        } catch (\Throwable $e) {
            unset($this->open[$key]);
            if ($ownTransaction && $this->connection()->isTransactionActive()) {
                $this->connection()->rollBack();
            }
            throw $e;
        }

        return new RevisionScope($adapter, $itemId, $state, $ownTransaction);
    }

    /**
     * Close the scope: store what the writer changed as the next version (the outermost scope only) and, when the
     * recorder opened the transaction, commit it.
     *
     * @return int|null the new version, null for a nested scope or when nothing changed and the write is not forced
     */
    public function finish(RevisionScope $scope, RevisionWrite $write): ?int
    {
        if ($scope->before === null) {
            return null;
        }

        $key = $scope->adapter->kind() . '|' . $scope->itemId;
        try {
            $version = $this->record($scope->adapter, $scope->itemId, $write, $scope->before);
            if ($scope->ownTransaction) {
                $this->connection()->commit();
            }

            return $version;
        } catch (\Throwable $e) {
            if ($scope->ownTransaction && $this->connection()->isTransactionActive()) {
                $this->connection()->rollBack();
            }
            throw $e;
        } finally {
            unset($this->open[$key]);
        }
    }

    /**
     * Close the scope of a writer that failed: nothing is recorded; a transaction the recorder opened is rolled back
     * (the writer's own transaction is the writer's to roll back).
     */
    public function abandon(RevisionScope $scope): void
    {
        if ($scope->before === null) {
            return;
        }

        unset($this->open[$scope->adapter->kind() . '|' . $scope->itemId]);
        if ($scope->ownTransaction && $this->connection()->isTransactionActive()) {
            $this->connection()->rollBack();
        }
    }

    /**
     * Run the change and record it.
     *
     * @template T
     * @param callable(): T $mutation changes the rows (it may flush)
     * @param array<string, RevisionPart>|null $before see {@see begin()}
     * @return T whatever the mutation returned
     */
    public function around(LockableRevisionKindAdapter $adapter, int $itemId, RevisionWrite $write, callable $mutation, ?array $before = null): mixed
    {
        $scope = $this->begin($adapter, $itemId, $before);
        if ($scope->isNested()) {
            // Nested in a writer of the same item: that one records the whole change.
            return $mutation();
        }

        try {
            $result = $mutation();
        } catch (\Throwable $e) {
            $this->abandon($scope);
            throw $e;
        }
        $this->finish($scope, $write);

        return $result;
    }

    private function assertInTransaction(): void
    {
        if (!$this->connection()->isTransactionActive()) {
            throw new \LogicException('A revision is recorded inside the transaction of the change it describes.');
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

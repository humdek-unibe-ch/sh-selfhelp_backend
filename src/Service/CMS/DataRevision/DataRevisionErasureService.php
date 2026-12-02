<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataRevision;

use App\Service\CMS\FormFileUploadService;
use App\Service\Revision\ErasedHistory;
use App\Service\Revision\RevisionJournal;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Explicit erasure of record history: the record side of {@see RevisionJournal}'s erasure, and the one place
 * that adds the files the records' current cells name.
 *
 * History is kept until someone erases data on purpose. These are the deliberate erasures of records: a user's data
 * ({@see eraseOwnedBy()}) and a whole data table ({@see eraseTable()}; also a plugin purge). Deleting a column only
 * marks it (rule 5.6c), so no path erases one column's history. Every method runs INSIDE the caller's transaction and deletes explicitly, in
 * foreign-key order, instead of leaning on the cascades: an erasure must keep working if a constraint is ever
 * relaxed, and it has to count what it removed. Nothing here touches the files themselves; the caller hands
 * {@see ErasedHistory::$fileKeys} to {@see FormFileUploadService::deleteUnreferencedFiles()} after the commit.
 *
 * Soft-deleting a record or changing a value is NOT an erasure: those keep the history and its files (see
 * {@see DataRevisionService}).
 *
 * Content only ever lives in the scope of the record it belongs to (`record:<id>`; values are never shared across
 * records), so erasing a record's revisions cannot damage another record's history. Removing a user who merely
 * EDITED someone else's record keeps that record's history and only detaches the actor link (the person goes, the
 * content stays), the same policy as the audit rows.
 */
final class DataRevisionErasureService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionJournal $journal,
        private readonly RecordRevisionAdapter $adapter,
    ) {
    }

    /**
     * Erase the history of every record the user owns, and detach the user from
     * history they only wrote on other people's records.
     *
     * Call it BEFORE the user's rows are deleted: the file keys are read from the
     * rows' current cells and from their history.
     */
    public function eraseOwnedBy(int $userId): ErasedHistory
    {
        $params = ['scope' => $userId];

        $cellKeys = $this->cellFileKeys(
            'SELECT c.value FROM data_cells c JOIN data_rows r ON r.id = c.id_data_rows'
                . ' WHERE r.id_users = :scope AND c.value LIKE :marker',
            $params,
        );
        $erased = $this->journal->eraseItemScopes($this->adapter, 'SELECT id FROM data_rows WHERE id_users = :scope', $params);

        // History the user wrote on records that stay: the content stays, the person goes.
        $detached = $this->journal->detachUser($userId);

        return new ErasedHistory($erased->revisions, $erased->changes, $erased->values, $detached, $this->merge($cellKeys, $erased->fileKeys));
    }

    /**
     * Erase the history of every record of a data table. Call it before the table
     * (and so its rows) is deleted.
     */
    public function eraseTable(int $tableId): ErasedHistory
    {
        $params = ['scope' => $tableId];

        $cellKeys = $this->cellFileKeys(
            'SELECT c.value FROM data_cells c JOIN data_rows r ON r.id = c.id_data_rows'
                . ' WHERE r.id_data_tables = :scope AND c.value LIKE :marker',
            $params,
        );
        $erased = $this->journal->eraseItemScopes($this->adapter, 'SELECT id FROM data_rows WHERE id_data_tables = :scope', $params);

        return new ErasedHistory($erased->revisions, $erased->changes, $erased->values, 0, $this->merge($cellKeys, $erased->fileKeys));
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * The distinct file keys named by the current cell values the query returns.
     *
     * @param string $sql selects one value column and takes `:marker` plus the given parameters
     * @param array<string, mixed> $params
     * @param array<string, ArrayParameterType> $types
     * @return list<string>
     */
    private function cellFileKeys(string $sql, array $params, array $types = []): array
    {
        $params['marker'] = (string) $this->adapter->fileMarker();
        $keys = [];
        foreach ($this->connection()->iterateColumn($sql, $params, $types) as $value) {
            if (!is_string($value)) {
                continue;
            }
            foreach ($this->adapter->fileKeysIn($value) as $key) {
                $keys[$key] = true;
            }
        }

        return array_map('strval', array_keys($keys));
    }

    /**
     * @param list<string> $first
     * @param list<string> $second
     * @return list<string>
     */
    private function merge(array $first, array $second): array
    {
        return array_map('strval', array_keys(array_flip($first) + array_flip($second)));
    }
}

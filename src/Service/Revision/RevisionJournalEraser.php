<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use App\Repository\LookupCodeSql;
use App\Service\Core\BaseService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Erases history from the revision journal, the only way history is removed: one scope, the scopes of many items
 * of one kind, and the links to a removed person. Runs in the caller's transaction; the files the erased values
 * named come back to be deleted after the commit. Reached through {@see RevisionJournal} (task
 * 2026-12-08-architecture-cleanup part 10).
 */
final class RevisionJournalEraser extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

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
        $kindId = LookupCodeSql::revisionKindId(':kind');
        $scopes = '(SELECT DISTINCT sr.scope_key FROM revisions sr WHERE sr.id_revision_kinds = ' . $kindId . ' AND sr.item_id IN (' . $itemIdsSql . '))';

        $fileKeys = $this->fileKeys($adapter, [
            'SELECT v.content FROM revision_values v JOIN ' . $scopes . ' s ON s.scope_key = v.scope_key WHERE v.content LIKE :marker',
        ], $params, $types);

        $changes = (int) $db->executeStatement(
            'DELETE ch FROM revision_changes ch JOIN revisions rv ON rv.id = ch.id_revisions'
            . ' WHERE rv.id_revision_kinds = ' . $kindId . ' AND rv.item_id IN (' . $itemIdsSql . ')',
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
            'DELETE FROM revisions WHERE id_revision_kinds = ' . $kindId . ' AND item_id IN (' . $itemIdsSql . ')',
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

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

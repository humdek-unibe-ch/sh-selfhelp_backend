<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Sets and clears the deletion marker of an item (contract C3): `deleted_at` (UTC) and `id_deleted_by_users`.
 *
 * The marker is the same on every kind that carries it, so the statements live in one place instead of in ten
 * repositories. A marked item is hidden from lists, inactive and restorable; nothing is removed. What a kind does
 * besides marking (an action plans no more jobs, a group grants nothing, a page answers 404) is that kind's own
 * flow, not this class.
 *
 * Marking keeps the FIRST mark: marking a marked item changes nothing, so who deleted it and when stays true.
 * Run it inside the transaction of the change it belongs to; it does not touch caches.
 */
final class DeletedMarker
{
    /** The tables that carry the marker: the kinds of contract C3. */
    public const TABLES = [
        'actions',
        'pages',
        'assets',
        'assets_folders',
        'groups',
        'roles',
        'data_tables',
        'data_cols',
        'data_rows',
        'cms_apps',
        'languages',
        'firebase_apps',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Mark one item deleted.
     *
     * @param string $table one of {@see self::TABLES}
     * @param int|null $byUserId who deleted it; null for the platform or when nobody is signed in
     * @return bool true when the item was live and is marked now, false when it was already marked or does not exist
     */
    public function mark(string $table, int $id, ?int $byUserId): bool
    {
        $this->assertKnown($table);

        return (int) $this->connection()->executeStatement(
            'UPDATE `' . $table . '` SET deleted_at = :at, id_deleted_by_users = :by WHERE id = :id AND deleted_at IS NULL',
            ['at' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'by' => $byUserId, 'id' => $id],
        ) === 1;
    }

    /**
     * Clear the marker of one item.
     *
     * @param string $table one of {@see self::TABLES}
     * @return bool true when the item was marked and is live now, false when it was live already or does not exist
     */
    public function restore(string $table, int $id): bool
    {
        $this->assertKnown($table);

        return (int) $this->connection()->executeStatement(
            'UPDATE `' . $table . '` SET deleted_at = NULL, id_deleted_by_users = NULL WHERE id = :id AND deleted_at IS NOT NULL',
            ['id' => $id],
        ) === 1;
    }

    /**
     * Whether the item carries the marker. An item that does not exist is not deleted: it is not there.
     *
     * @param string $table one of {@see self::TABLES}
     */
    public function isDeleted(string $table, int $id): bool
    {
        $this->assertKnown($table);

        return $this->connection()->fetchOne('SELECT 1 FROM `' . $table . '` WHERE id = :id AND deleted_at IS NOT NULL', ['id' => $id]) !== false;
    }

    /**
     * Clear a removed person's name from every marker (`id_deleted_by_users`): the item stays marked, the person goes
     * (the same policy as the history and the audit rows). Used when a person's data is cleaned; deleting the user row
     * does the same through the foreign keys.
     *
     * @return int how many markers lost their person
     */
    public function detachUser(int $userId): int
    {
        $detached = 0;
        foreach (self::TABLES as $table) {
            $detached += (int) $this->connection()->executeStatement(
                'UPDATE `' . $table . '` SET id_deleted_by_users = NULL WHERE id_deleted_by_users = :user',
                ['user' => $userId],
            );
        }

        return $detached;
    }

    private function assertKnown(string $table): void
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new \InvalidArgumentException(sprintf('"%s" does not carry the deletion marker.', $table));
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

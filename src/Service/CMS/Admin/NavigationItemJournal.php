<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\NavigationMenuItem;
use App\Navigation\NavigationItemTexts;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\NavigationItemRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionScope;
use App\Service\Revision\RevisionWrite;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one place a write of a menu item meets the revision journal (contract C7, kind `navigation_item`): every write
 * of a menu item appends a revision, whichever door it came through (the builder, the Translations screen, a bundle
 * import, the assignment of a new page to a menu). The writers of items call these methods around their own change,
 * inside the transaction of that change; nothing here decides what is allowed.
 */
final class NavigationItemJournal
{
    public function __construct(
        private readonly RevisionRecorder $recorder,
        private readonly NavigationItemRevisionAdapter $adapter,
        private readonly EntityManagerInterface $entityManager,
        private readonly NavigationItemTexts $itemTexts,
    ) {
    }

    /**
     * The first revision of an item that was just stored: its creation. Call it after the item and its texts are
     * written (the item exists, so its id is known).
     */
    public function created(NavigationMenuItem $item, string $source = LookupService::DATA_REVISION_SOURCES_ADMIN): void
    {
        $itemId = $item->getId();
        if ($itemId === null) {
            return;
        }
        $scope = $this->recorder->begin($this->adapter, $itemId, []);
        $this->recorder->finish($scope, new RevisionWrite(operation: LookupService::DATA_REVISION_OPERATIONS_CREATE, source: $source));
    }

    /**
     * Run the change of one item and record it as the next version (nothing is stored when nothing changed). The change
     * runs in a transaction the journal opens when the writer has none.
     *
     * @template T
     * @param callable(): T $mutation
     * @return T
     */
    public function around(int $itemId, callable $mutation, string $source = LookupService::DATA_REVISION_SOURCES_ADMIN): mixed
    {
        return $this->recorder->around($this->adapter, $itemId, new RevisionWrite(source: $source), $mutation);
    }

    /**
     * The items a change may touch, each with its state before (lock taken). Close them with {@see self::finish()} or,
     * when the writer fails, {@see self::abandon()}. Call inside the transaction of the change.
     *
     * @param list<int> $itemIds
     * @return array<int, RevisionScope>
     */
    public function begin(array $itemIds): array
    {
        $scopes = [];
        foreach ($itemIds as $itemId) {
            if (!isset($scopes[$itemId])) {
                $scopes[$itemId] = $this->recorder->begin($this->adapter, $itemId);
            }
        }

        return $scopes;
    }

    /**
     * @param array<int, RevisionScope> $scopes from {@see self::begin()}
     */
    public function finish(array $scopes, string $operation = LookupService::DATA_REVISION_OPERATIONS_UPDATE, string $source = LookupService::DATA_REVISION_SOURCES_ADMIN): void
    {
        foreach ($scopes as $scope) {
            $this->recorder->finish($scope, new RevisionWrite(operation: $operation, source: $source));
        }
    }

    /**
     * @param array<int, RevisionScope> $scopes from {@see self::begin()}
     */
    public function abandon(array $scopes): void
    {
        foreach ($scopes as $scope) {
            $this->recorder->abandon($scope);
        }
    }

    /**
     * Remove items and, with them, the items below them (the database cascades), and record the deletion of every one
     * of them: the history of a deleted item stays, ending with its `delete`.
     *
     * @param list<NavigationMenuItem> $items
     */
    public function remove(array $items, string $source = LookupService::DATA_REVISION_SOURCES_ADMIN): void
    {
        $ids = [];
        foreach ($items as $item) {
            $itemId = $item->getId();
            if ($itemId !== null) {
                array_push($ids, ...$this->subtreeIds($itemId));
            }
        }
        $ids = array_values(array_unique($ids));

        $connection = $this->entityManager->getConnection();
        $ownTransaction = !$connection->isTransactionActive();
        if ($ownTransaction) {
            $connection->beginTransaction();
        }
        $scopes = [];
        try {
            $scopes = $this->begin($ids);
            foreach ($items as $item) {
                $this->entityManager->remove($item);
            }
            $this->entityManager->flush();
            // The texts of the removed items (and of the items below them, which the database removes with them)
            $this->itemTexts->deleteItems($ids);
            $this->finish($scopes, LookupService::DATA_REVISION_OPERATIONS_DELETE, $source);
            if ($ownTransaction) {
                $connection->commit();
            }
        } catch (\Throwable $e) {
            $this->abandon($scopes);
            if ($ownTransaction && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    /**
     * The items and every item below them, parents first.
     *
     * @return list<int>
     */
    private function subtreeIds(int $itemId): array
    {
        $rows = $this->entityManager->getConnection()->fetchFirstColumn(
            'WITH RECURSIVE tree (id) AS ('
            . ' SELECT id FROM navigation_menu_items WHERE id = :id'
            . ' UNION ALL SELECT n.id FROM navigation_menu_items n INNER JOIN tree t ON n.id_parent_item = t.id'
            . ') SELECT id FROM tree',
            ['id' => $itemId],
        );

        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $rows);
    }
}

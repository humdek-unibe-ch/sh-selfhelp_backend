<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Asset;
use App\Entity\AssetFolder;
use App\Entity\Group;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Repository\AssetRepository;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\AssetFolderRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNoticeService;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asset folder tree: list, save, delete, restore and path ensure (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminAssetFolderService extends BaseService
{

    /** Deepest a folder may sit, counting the top level as 1. */
    public const MAX_FOLDER_DEPTH = 20;

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly AssetAccessService $accessService,
        private readonly DeletedMarker $deletedMarker,
        private readonly UserContextService $userContext,
        private readonly RevisionRecorder $recorder,
        private readonly AssetFolderRevisionAdapter $folderAdapter,
        private readonly RevisionHistoryService $revisionHistory,
    ) {
    }

    /**
     * The asset folders as a flat list; clients build the tree from `parent_id`. Folders marked deleted are left out
     * unless `$deleted` asks for them (only callers with the delete right may).
     * `asset_count` counts the assets directly in the folder that the caller
     * may manage, `subtree_asset_count` those in the folder and below. Both
     * come from one folder query and one grouped asset count.
     *
     * @return list<array{id: int|null, name: string, parent_id: int|null, asset_count: int, subtree_asset_count: int, deleted_at?: string|null}>
     */
    public function getFolders(DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        $tree = $this->folderTree($deleted);
        $counts = $this->assetRepository->countByFolder($this->accessService->manageableAssetIdsOrNull());

        $subtreeCounts = [];
        foreach ($tree['roots'] as $rootId) {
            $this->sumSubtree($rootId, $tree['children'], $counts, $subtreeCounts);
        }

        return array_map(static fn (AssetFolder $folder): array => [
            'id' => $folder->getId(),
            'name' => $folder->getName(),
            'parent_id' => $folder->getParent()?->getId(),
            'asset_count' => $counts[(int) $folder->getId()] ?? 0,
            'subtree_asset_count' => $subtreeCounts[(int) $folder->getId()] ?? 0,
        ] + ($folder->isDeleted() ? ['deleted_at' => $folder->getDeletedAt()?->format(\DateTimeInterface::ATOM)] : []), array_values($tree['folders']));
    }

    /**
     * Create (`$id` null) or rename/move a folder; returns the folder list.
     *
     * Refused: an empty name (400), a move into itself or one of its own
     * subfolders (400), a result more than {@see MAX_FOLDER_DEPTH} levels deep
     * counting the folder's own subfolders (400), and a sibling of the same
     * name, compared case-insensitively (409).
     *
     * @return list<array{id: int|null, name: string, parent_id: int|null, asset_count: int, subtree_asset_count: int, deleted_at?: string|null}>
     */
    public function saveFolder(?int $id, string $name, ?int $parentId): array
    {
        $name = trim(mb_substr(trim($name), 0, 100));
        if ($name === '') {
            $this->throwBadRequest('A folder needs a name');
        }

        $folder = null;
        if ($id !== null) {
            $folder = $this->folderOrNull($id);
            if (!$folder instanceof AssetFolder) {
                $this->throwNotFound('Folder not found');
            }
        }
        $parent = $this->folderOrNull($parentId);
        // A folder cannot move into itself or one of its own subfolders.
        for ($ancestor = $parent; $ancestor !== null; $ancestor = $ancestor->getParent()) {
            if ($id !== null && $ancestor->getId() === $id) {
                $this->throwBadRequest('A folder cannot be moved into itself');
            }
        }

        // The deepest level the result reaches: the folder under its parent,
        // plus its own subfolders when it already has some.
        $levels = $this->folderLevel($parent) + 1;
        if ($folder instanceof AssetFolder) {
            $tree = $this->folderTree();
            $levels += $this->subtreeHeight((int) $folder->getId(), $tree['children']);
        }
        if ($levels > self::MAX_FOLDER_DEPTH) {
            $this->throwBadRequest(sprintf('Folders can be nested at most %d levels deep', self::MAX_FOLDER_DEPTH));
        }

        if ($this->siblingNamed($parent, $name, $id) instanceof AssetFolder) {
            $this->throwConflict(sprintf("A folder named '%s' already exists here", $name));
        }

        $folder ??= new AssetFolder();
        $this->entityManager->beginTransaction();
        try {
            if ($id === null) {
                $folder->setName($name);
                $folder->setParent($parent);
                $this->entityManager->persist($folder);
                $this->entityManager->flush();
                $scope = $this->recorder->begin($this->folderAdapter, (int) $folder->getId(), []);
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_INSERT,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'assets_folders',
                    $folder->getId(),
                    false,
                    sprintf('Asset folder created: %s', $name)
                );
                $this->recorder->finish($scope, new RevisionWrite(operation: LookupService::DATA_REVISION_OPERATIONS_CREATE));
            } else {
                $this->recorder->around($this->folderAdapter, $id, new RevisionWrite(), function () use ($folder, $name, $parent): void {
                    $folder->setName($name);
                    $folder->setParent($parent);
                    $this->entityManager->persist($folder);
                    $this->entityManager->flush();

                    $this->transactionService->logTransaction(
                        LookupService::TRANSACTION_TYPES_UPDATE,
                        LookupService::TRANSACTION_BY_BY_USER,
                        'assets_folders',
                        $folder->getId(),
                        false,
                        sprintf('Asset folder saved: %s', $name)
                    );
                });
            }

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
        $this->invalidateAssetLists();

        return $this->getFolders();
    }

    /**
     * History of one folder, including a folder marked deleted.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function getHistory(int $id, int $page = 1, int $pageSize = 20): array
    {
        $folder = $this->entityManager->find(AssetFolder::class, $id);
        if (!$folder instanceof AssetFolder) {
            $this->throwNotFound('Folder not found');
        }

        return $this->revisionHistory->page(AssetFolderRevisionAdapter::KIND, $id, $page, $pageSize);
    }

    /**
     * The folder at the end of a name path (`['Courses', 'Week 1']`), created
     * where it does not exist yet; an empty path is the top level (null).
     * Bundle import uses it: a bundle carries the folder as names because ids
     * differ between instances. An existing folder of that name under the same
     * parent is reused, never duplicated; names are compared case-insensitively,
     * as in {@see saveFolder()}, so an import and the screen agree.
     *
     * @param list<string> $names folder names from the top level down
     */
    public function ensureFolderPath(array $names): ?AssetFolder
    {
        $parent = null;
        foreach ($names as $name) {
            $name = trim(mb_substr(trim($name), 0, 100));
            if ($name === '') {
                $this->throwBadRequest('Invalid folder path');
            }

            $folder = $this->siblingNamed($parent, $name, null);
            if (!$folder instanceof AssetFolder) {
                $folder = (new AssetFolder())->setName($name)->setParent($parent);
                $this->entityManager->persist($folder);
                $this->entityManager->flush();
            }
            $parent = $folder;
        }

        return $parent;
    }

    /**
     * Delete an empty folder: it is marked deleted, nothing is removed (rule 5.6c). A folder with a live subfolder
     * or with any live asset in it, also one the caller may not manage, is refused (409) and nothing changes: the
     * caller moves or deletes the content first. {@see restoreFolder()} brings it back.
     *
     * @return list<array{id: int|null, name: string, parent_id: int|null, asset_count: int, subtree_asset_count: int, deleted_at?: string|null}>
     */
    public function deleteFolder(int $id): array
    {
        $folder = $this->folderOrNull($id);
        if (!$folder instanceof AssetFolder) {
            $this->throwNotFound('Folder not found');
        }
        // Over all assets, not only the manageable ones: deleting would
        // otherwise be decided by what this caller happens to see.
        if ($this->entityManager->getRepository(AssetFolder::class)->count(['parent' => $folder, 'deletedAt' => null]) > 0
            || $this->assetRepository->countInFolder($id) > 0
        ) {
            $this->throwConflict('The folder is not empty');
        }

        $userId = $this->userContext->getCurrentUser()?->getId();
        $this->entityManager->beginTransaction();
        try {
            $this->recorder->around($this->folderAdapter, $id, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED,
                force: true,
            ), function () use ($id, $folder, $userId): void {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_DELETE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'assets_folders',
                    $id,
                    false,
                    'Asset folder marked deleted: ' . $folder->getName()
                );
                $this->deletedMarker->mark('assets_folders', $id, $userId);
            });

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
        $this->entityManager->refresh($folder);
        $this->invalidateAssetLists();

        return $this->getFolders();
    }

    /**
     * Bring a folder marked deleted back, under the parent it had. Refused when that parent is marked deleted itself
     * (409: restore it first) and when a live sibling holds the name (`409 name_taken`).
     *
     * @return list<array{id: int|null, name: string, parent_id: int|null, asset_count: int, subtree_asset_count: int, deleted_at?: string|null}>
     * @throws ServiceException 404 when the folder does not exist or is not deleted
     */
    public function restoreFolder(int $id): array
    {
        $folder = $this->entityManager->find(AssetFolder::class, $id);
        if (!$folder instanceof AssetFolder || !$folder->isDeleted()) {
            $this->throwNotFound('Folder not found');
        }

        $parent = $folder->getParent();
        if ($parent instanceof AssetFolder && $parent->isDeleted()) {
            $this->throwConflict('Restore the parent folder first');
        }
        $name = (string) $folder->getName();
        if ($this->siblingNamed($parent, $name, $id) instanceof AssetFolder) {
            throw new NameTakenException('asset folder', $name);
        }

        $this->entityManager->beginTransaction();
        try {
            $this->recorder->around($this->folderAdapter, $id, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_RESTORE,
                force: true,
            ), function () use ($id, $name): void {
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'assets_folders',
                    $id,
                    false,
                    'Asset folder restored: ' . $name
                );
                $this->deletedMarker->restore('assets_folders', $id);
            });

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
        $this->entityManager->refresh($folder);
        $this->invalidateAssetLists();

        return $this->getFolders();
    }

    /**
     * Every folder, once, with the tree facts the folder rules need: the
     * folders by id (ordered by name), the child ids per parent id, and the
     * ids of the top-level folders.
     *
     * @return array{folders: array<int, AssetFolder>, children: array<int, list<int>>, roots: list<int>}
     */
    public function folderTree(DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('f')
            ->from(AssetFolder::class, 'f')
            ->orderBy('f.name', 'ASC');
        $deleted->applyTo($qb, 'f');
        /** @var list<AssetFolder> $all */
        $all = $qb->getQuery()->getResult();

        $folders = [];
        $children = [];
        $roots = [];
        foreach ($all as $folder) {
            $folderId = (int) $folder->getId();
            $folders[$folderId] = $folder;
            $parentId = $folder->getParent()?->getId();
            if ($parentId === null) {
                $roots[] = $folderId;
            } else {
                $children[$parentId][] = $folderId;
            }
        }

        return ['folders' => $folders, 'children' => $children, 'roots' => $roots];
    }

    /**
     * Fill `$subtreeCounts` with the number of assets in each folder under
     * `$folderId` and in the folder itself, and return that number.
     *
     * @param array<int, list<int>> $children
     * @param array<int, int> $counts assets directly in each folder
     * @param array<int, int> $subtreeCounts
     */
    private function sumSubtree(int $folderId, array $children, array $counts, array &$subtreeCounts): int
    {
        $total = $counts[$folderId] ?? 0;
        foreach ($children[$folderId] ?? [] as $childId) {
            $total += $this->sumSubtree($childId, $children, $counts, $subtreeCounts);
        }

        return $subtreeCounts[$folderId] = $total;
    }

    /**
     * The folder's id and the ids of all folders below it.
     *
     * @param array<int, list<int>> $children
     * @return list<int>
     */
    public function subtreeIds(int $folderId, array $children): array
    {
        $ids = [$folderId];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($children[$ids[$i]] ?? [] as $childId) {
                $ids[] = $childId;
            }
        }

        return $ids;
    }

    /**
     * How many levels lie below a folder: 0 for a folder without subfolders.
     *
     * @param array<int, list<int>> $children
     */
    private function subtreeHeight(int $folderId, array $children): int
    {
        $height = 0;
        foreach ($children[$folderId] ?? [] as $childId) {
            $height = max($height, 1 + $this->subtreeHeight($childId, $children));
        }

        return $height;
    }

    /**
     * The level of a folder: 1 for a top-level folder, 0 for "no folder".
     */
    private function folderLevel(?AssetFolder $folder): int
    {
        $level = 0;
        $seen = [];
        for ($current = $folder; $current !== null && !isset($seen[spl_object_id($current)]); $current = $current->getParent()) {
            $seen[spl_object_id($current)] = true;
            $level++;
        }

        return $level;
    }

    /**
     * A folder under `$parent` (null = the top level) with this name, compared
     * case-insensitively, other than the folder `$exceptId`. MySQL does not
     * enforce this with an index because NULL parents never collide, so the
     * rule is checked here.
     */
    private function siblingNamed(?AssetFolder $parent, string $name, ?int $exceptId): ?AssetFolder
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('f')
            ->from(AssetFolder::class, 'f')
            ->where('LOWER(f.name) = :name')
            ->andWhere('f.deletedAt IS NULL')
            ->setParameter('name', mb_strtolower($name))
            ->orderBy('f.id', 'ASC')
            ->setMaxResults(1);
        if ($parent === null) {
            $qb->andWhere('f.parent IS NULL');
        } else {
            $qb->andWhere('f.parent = :parent')->setParameter('parent', $parent);
        }
        if ($exceptId !== null) {
            $qb->andWhere('f.id != :exceptId')->setParameter('exceptId', $exceptId);
        }

        $folder = $qb->getQuery()->getOneOrNullResult();

        return $folder instanceof AssetFolder ? $folder : null;
    }

    public function folderOrNull(mixed $id): ?AssetFolder
    {
        // null, '' and 0 mean the top level.
        $id = is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
        if ($id === 0) {
            return null;
        }
        $folder = $this->entityManager->find(AssetFolder::class, $id);
        // A folder marked deleted is no place to put anything: it is as unknown as one that never existed.
        if (!$folder instanceof AssetFolder || $folder->isDeleted()) {
            $this->throwBadRequest('Unknown asset folder');
        }

        return $folder;
    }

    public function invalidateAssetLists(): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_ASSETS)
            ->invalidateAllListsInCategory();
    }

}

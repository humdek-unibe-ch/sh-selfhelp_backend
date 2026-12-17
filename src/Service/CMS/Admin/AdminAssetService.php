<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Asset;
use App\Entity\AssetFolder;
use App\Exception\ServiceException;
use App\Service\Core\BaseService;
use App\Util\DeletedFilter;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Entry point of admin asset management. Reading is AdminAssetReader; writes and bulk changes are AdminAssetWriter; folders are AdminAssetFolderService (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminAssetService extends BaseService
{
    /** Deepest a folder may sit, counting the top level as 1. */
    public const MAX_FOLDER_DEPTH = AdminAssetFolderService::MAX_FOLDER_DEPTH;

    public function __construct(
        private readonly AdminAssetReader $reader,
        private readonly AdminAssetFolderService $folders,
        private readonly AdminAssetWriter $writer,
    ) {
    }

    /**
     * Get all assets the caller may read, with pagination, search and an
     * optional group filter. Assets marked deleted are left out unless
     * `$deleted` asks for them (only callers with the delete right may).
     *
     * @return array<string, mixed>
     */
    public function getAllAssets(int $page = 1, int $pageSize = 100, ?string $search = null, ?int $groupId = null, ?int $folderId = null, DeletedFilter $deleted = DeletedFilter::Exclude): array
    {
        return $this->reader->getAllAssets($page, $pageSize, $search, $groupId, $folderId, $deleted);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAssetById(int $id): array
    {
        return $this->reader->getAssetById($id);
    }

    /**
     * The history of an asset (kind `asset`: bytes, name, extension, folder, groups), newest first. An asset marked
     * deleted keeps its history.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     * @throws ServiceException 403 without the read right, 404 when the asset does not exist
     */
    public function getAssetHistory(int $id, int $page = 1, int $pageSize = 20): array
    {
        return $this->reader->getAssetHistory($id, $page, $pageSize);
    }

    /**
     * The API shape of an asset for the CALLER: the cache-safe payload plus
     * what the caller may do with it (`can_view`, `can_update`, `can_delete`).
     *
     * @param list<array{id: int, name: string}>|null $roles null = look them up
     * @return array<string, mixed>
     */
    public function toArray(Asset $asset, ?array $roles = null): array
    {
        return $this->reader->toArray($asset, $roles);
    }

    /**
     * Upload a new asset under a fresh uuid.
     *
     * `$data` keys: `name` (label; default the uploaded file name), `alt`,
     * `group_ids` (who may view it; none = public), `folder_id`, `role_ids`
     * (who may manage it; default the uploader's roles that hold
     * `admin.asset.create`), and — for bundle
     * import only — `uuid`.
     *
     * The result also carries `duplicates`: other assets with the same bytes
     * that the caller may manage. They are looked up per caller after the
     * commit and are never part of a cached payload; nothing is refused.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createAsset(UploadedFile $file, array $data): array
    {
        return $this->writer->createAsset($file, $data);
    }

    /**
     * Create several assets and their folders as one step, all or none ({@see AdminAssetWriter::createAssets()}).
     *
     * @param iterable<array{file: UploadedFile, data: array<string, mixed>, folder_path: list<string>}> $items
     * @return int the number of assets created
     */
    public function createAssets(iterable $items): int
    {
        return $this->writer->createAssets($items);
    }

    /**
     * Create/Upload multiple assets
     *
     * @param array<int, UploadedFile> $files
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createMultipleAssets(array $files, array $data): array
    {
        return $this->writer->createMultipleAssets($files, $data);
    }

    /**
     * Edit an asset. Only the keys present in `$data` change (`name`, `translations` (the alt per language),
     * `group_ids`, `folder_id`, `role_ids`); a new `$file` gives the asset other bytes under the SAME
     * uuid, so every page using the asset shows the new file. The old bytes stay on disk for the version
     * that held them (F285); the change is one new version of the asset.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateAsset(int $id, array $data, ?UploadedFile $file = null): array
    {
        return $this->writer->updateAsset($id, $data, $file);
    }

    /** Set the alt of an asset in one language (the Translations screen), {@see AdminAssetWriter::writeAltText()}. */
    public function writeAltText(int $id, int $languageId, ?string $alt): void
    {
        $this->writer->writeAltText($id, $languageId, $alt);
    }

    /**
     * Add or remove the given groups on several assets at once.
     *
     * @param list<int> $assetIds
     * @param list<int> $groupIds
     * @return array{updated: int}
     */
    public function bulkUpdateGroups(array $assetIds, array $groupIds, string $mode): array
    {
        return $this->writer->bulkUpdateGroups($assetIds, $groupIds, $mode);
    }

    /**
     * Move several assets into one folder (`$folderId` null/0 = the top level).
     *
     * @param list<int> $assetIds
     * @return array{moved: int}
     */
    public function bulkMoveToFolder(array $assetIds, ?int $folderId): array
    {
        return $this->writer->bulkMoveToFolder($assetIds, $folderId);
    }

    /**
     * Delete several assets as one step: all of them or none. Every asset must
     * exist and be deletable by the caller before the first one is marked, so
     * a refusal on the third id never leaves the first two deleted. Deleting
     * marks the assets (rule 5.6c); {@see restoreAsset()} brings one back.
     *
     * @param list<int> $assetIds
     * @return array{deleted: int}
     */
    public function bulkDeleteAssets(array $assetIds): array
    {
        return $this->writer->bulkDeleteAssets($assetIds);
    }

    public function deleteAsset(int $id): bool
    {
        return $this->writer->deleteAsset($id);
    }

    /**
     * Bring an asset marked deleted back (needs the delete right on it: its grants stayed while it was marked).
     * An asset has no name that must be unique, so nothing can block it.
     *
     * @return array<string, mixed> the asset
     * @throws ServiceException 403 without the delete right, 404 when the asset does not exist or is not deleted
     */
    public function restoreAsset(int $id): array
    {
        return $this->writer->restoreAsset($id);
    }

    /**
     * Apply who sees and/or who manages to every asset in a folder and all
     * its subfolders, once. Nothing is stored on the folder: a file added
     * later keeps the access chosen at its upload.
     *
     * `$data` keys: `group_ids` (who may view; `[]` makes them public) and
     * `role_ids` (who may manage; `[]` is for an admin only, F63). A present
     * key replaces that set on each asset, an absent key leaves it. Every
     * asset in the subtree, visible to the caller or not, must be updatable
     * by the caller, otherwise nothing changes (403): like the bulk actions,
     * all or nothing, decided before the transaction opens.
     *
     * @param list<int>|null $groupIds null leaves the groups as they are
     * @param list<int>|null $roleIds null leaves the managing roles as they are
     * @return array{updated: int}
     */
    public function setFolderAccess(int $folderId, ?array $groupIds, ?array $roleIds): array
    {
        return $this->writer->setFolderAccess($folderId, $groupIds, $roleIds);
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
        return $this->folders->getFolders($deleted);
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
        return $this->folders->saveFolder($id, $name, $parentId);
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
        return $this->folders->ensureFolderPath($names);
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
        return $this->folders->deleteFolder($id);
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
        return $this->folders->restoreFolder($id);
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function getFolderHistory(int $folderId, int $page = 1, int $pageSize = 20): array
    {
        return $this->folders->getHistory($folderId, $page, $pageSize);
    }

}

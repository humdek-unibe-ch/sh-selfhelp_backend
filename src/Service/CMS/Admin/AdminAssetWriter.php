<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Asset;
use App\Service\CMS\AssetTexts;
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
use App\Service\Revision\Kind\AssetRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNoticeService;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Creates, updates, deletes and bulk-changes assets, and sets folder access (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminAssetWriter extends BaseService
{

    /** Most identical assets an upload reports. */
    private const MAX_DUPLICATES = 5;

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly AssetUploadInspector $uploads,
        private readonly CacheService $cache,
        private readonly AssetAccessService $accessService,
        private readonly AssetStorageService $storage,
        private readonly ChangeNoticeService $notices,
        private readonly RevisionRecorder $recorder,
        private readonly AssetRevisionAdapter $revisionAdapter,
        private readonly DeletedMarker $deletedMarker,
        private readonly UserContextService $userContext,
        private readonly AdminAssetReader $reader,
        private readonly AdminAssetFolderService $folders,
        private readonly AssetTexts $assetTexts,
        private readonly ClockInterface $clock,
    ) {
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
        $asset = $this->insertAsset($file, $data);
        $this->folders->invalidateAssetLists();

        return $this->reader->toArray($asset) + ['duplicates' => $this->duplicatesOf($asset)];
    }

    /**
     * Create several assets, and the folders they name, as one step: all of them or none (the bundle import).
     *
     * One outer transaction holds every asset; the single creation inside it is a savepoint of that transaction. A
     * refusal or a failure anywhere rolls back every row (assets, grants, texts, versions, folders) and discards the
     * staged copy of the entry that was being written. Stored bytes are never removed and never change (F97): the file
     * of an entry written before the failure stays as an unreferenced file, harmless, and a second import of the same
     * bytes finds it. The asset lists are cleared once, after the outer commit, never before it.
     *
     * @param iterable<array{file: UploadedFile, data: array<string, mixed>, folder_path: list<string>}> $items one
     *        entry at a time, so a caller can extract the files as they are written
     * @return int the number of assets created
     */
    public function createAssets(iterable $items): int
    {
        $created = 0;

        $this->entityManager->beginTransaction();
        try {
            foreach ($items as $item) {
                $data = $item['data'];
                if ($item['folder_path'] !== []) {
                    $data['folder_id'] = $this->folders->ensureFolderPath($item['folder_path'])?->getId();
                }
                $this->insertAsset($item['file'], $data);
                ++$created;
            }
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }

        $this->folders->invalidateAssetLists();

        return $created;
    }

    /**
     * Write one new asset in a transaction of its own (a savepoint when a caller's transaction is open) and leave the
     * asset lists alone: the caller clears them once its own commit has happened.
     *
     * @param array<string, mixed> $data
     */
    private function insertAsset(UploadedFile $file, array $data): Asset
    {
        $this->assertManagingRolesNotEmptied($data);
        // Refuses a type that is not allowed and a content that does not fit
        // it, before a row or a file exists.
        $extension = $this->uploads->validate($file);

        $uuid = $this->asStringOrNull($data['uuid'] ?? null) ?? $this->storage->generateUuid();
        if (!$this->storage->isUuid($uuid)) {
            $this->throwBadRequest('Invalid asset uuid');
        }
        if ($this->assetRepository->findOneByUuid($uuid) !== null) {
            throw ServiceException::withText('asset_uuid_taken', 'An asset with this uuid already exists', Response::HTTP_CONFLICT);
        }

        $groups = $this->accessService->resolveGroups($this->toIntList($data['group_ids'] ?? []));

        $asset = new Asset(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $asset->setUuid($uuid);
        $asset->setAssetType($this->uploads->assetTypeFor($extension));
        $asset->setName($this->assetName($data['name'] ?? null, pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)));
        $asset->setFolder($this->folders->folderOrNull($data['folder_id'] ?? null));
        foreach ($groups as $group) {
            $asset->addGroup($group);
        }
        $this->uploads->recordFile($file, $asset, $extension);

        $staged = null;
        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            $staged = $this->storage->stage($file, $uuid);

            $this->entityManager->persist($asset);
            $this->entityManager->flush();
            // A new item: nothing to lock or read, its first version is its creation.
            $scope = $this->recorder->begin($this->revisionAdapter, (int) $asset->getId(), []);
            // The alt per language (owner `asset` of the text store)
            $this->assetTexts->replace((int) $asset->getId(), AssetTexts::fromTranslations($data['translations'] ?? null));
            $this->accessService->setManagingRoles($asset, array_key_exists('role_ids', $data) ? $this->toIntList($data['role_ids']) : null);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'assets',
                $asset->getId(),
                $asset,
                'Asset created: ' . $asset->getName()
            );

            // The bytes go in place last, under their hash in one rename, so the commit is the only step left that
            // can fail; a file nobody refers to is harmless.
            $this->storage->store($staged, (string) $asset->getContentHash());
            $this->recorder->finish($scope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_CREATE,
                // A bundle import names the uuid it brings.
                source: array_key_exists('uuid', $data) ? LookupService::DATA_REVISION_SOURCES_IMPORT : LookupService::DATA_REVISION_SOURCES_ADMIN,
                transactionId: $transaction->getId(),
                force: true,
            ));
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            $this->storage->discardStaged($staged);
            throw $e;
        }

        return $asset;
    }

    /**
     * Other assets with exactly the bytes of `$asset` that the caller may
     * manage (at most {@see MAX_DUPLICATES}), so the editor can be told that
     * the file is already in the library.
     *
     * @return list<array{id: int, name: string|null, folder_id: int|null}>
     */
    private function duplicatesOf(Asset $asset): array
    {
        $hash = $asset->getContentHash();
        if ($hash === null) {
            return [];
        }

        return array_map(
            static fn (Asset $other): array => [
                'id' => (int) $other->getId(),
                'name' => $other->getName(),
                'folder_id' => $other->getFolder()?->getId(),
            ],
            $this->assetRepository->findDuplicates($hash, (int) $asset->getId(), $this->accessService->manageableAssetIdsOrNull(), self::MAX_DUPLICATES)
        );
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
        // One refusal for the whole request, not one failed file after another.
        $this->assertManagingRolesNotEmptied($data);

        $results = [];
        $errors = [];

        foreach ($files as $file) {
            try {
                $results[] = $this->createAsset($file, $data);
            } catch (\Exception $e) {
                $errors[] = [
                    'file' => $file->getClientOriginalName(),
                    'error' => $e->getMessage()
                ];
            }
        }

        return [
            'uploaded' => $results,
            'errors' => $errors,
            'total_files' => count($files),
            'successful_uploads' => count($results),
            'failed_uploads' => count($errors)
        ];
    }

    /**
     * Edit an asset. Only the keys present in `$data` change (`name`, `alt`,
     * `group_ids`, `folder_id`, `role_ids`); a new `$file` gives the asset other bytes under the SAME
     * uuid, so every page using the asset shows the new file. The old bytes stay on disk for the version
     * that held them (F285); the change is one new version of the asset.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateAsset(int $id, array $data, ?UploadedFile $file = null): array
    {
        $asset = $this->reader->findManagedAsset($id, DataAccessSecurityService::PERMISSION_UPDATE);
        // Before the first change, so a refusal leaves the asset as it was.
        $this->assertManagingRolesNotEmptied($data);

        if (array_key_exists('name', $data)) {
            $asset->setName($this->assetName($data['name'], (string) $asset->getName()));
        }
        if (array_key_exists('group_ids', $data)) {
            $this->replaceGroups($asset, $this->accessService->resolveGroups($this->toIntList($data['group_ids'])));
        }
        if (array_key_exists('folder_id', $data)) {
            $asset->setFolder($this->folders->folderOrNull($data['folder_id']));
        }

        $staged = null;
        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            // The state before is read from the rows: they hold nothing of the edits above until the flush.
            $scope = $this->recorder->begin($this->revisionAdapter, $id);
            if ($file !== null) {
                $extension = $this->uploads->validate($file);
                $asset->setAssetType($this->uploads->assetTypeFor($extension));
                $this->uploads->recordFile($file, $asset, $extension);
                $staged = $this->storage->stage($file, $asset->getUuid());
            }

            $asset->touch(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
            $this->entityManager->flush();
            if (array_key_exists('translations', $data)) {
                // The alt per language, the list is the whole set. Not cached anywhere: page payloads read the alt
                // when they are served (PageServeTimeAdditions::withAssetDefaultAlts), so an edit shows at once.
                $this->assetTexts->replace($id, AssetTexts::fromTranslations($data['translations']));
            }
            if (array_key_exists('role_ids', $data)) {
                $this->accessService->setManagingRoles($asset, $this->toIntList($data['role_ids']));
            }

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'assets',
                $asset->getId(),
                $asset,
                'Asset updated: ' . $asset->getName() . ($file !== null ? ' (file replaced)' : '')
            );

            // The new bytes get their own file, named after their hash; the old bytes stay where they are, so the
            // version that held them can still be sent or shown (F285). Nothing is moved over a file in use, so a
            // process killed here leaves no half-written file (F97).
            if ($staged !== null) {
                $this->storage->store($staged, (string) $asset->getContentHash());
            }
            $this->recorder->finish($scope, new RevisionWrite(transactionId: $transaction->getId()));
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            $this->storage->discardStaged($staged);
            throw $e;
        }

        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ASSET, $id);
        $this->folders->invalidateAssetLists();
        $this->notices->assetChanged($id);

        return $this->reader->toArray($asset);
    }

    /**
     * Set the alt of an asset in one language and leave the other languages as they are (the Translations screen):
     * one revision of the asset with the door `translation`, its cache and lists cleared and its editors notified.
     *
     * @throws ServiceException 403 without the update right on the asset, 404 when it does not exist
     */
    public function writeAltText(int $id, int $languageId, ?string $alt): void
    {
        $asset = $this->reader->findManagedAsset($id, DataAccessSecurityService::PERMISSION_UPDATE);

        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            $scope = $this->recorder->begin($this->revisionAdapter, $id);
            $this->assetTexts->write($id, $languageId, $alt);
            $this->recorder->finish($scope, new RevisionWrite(source: LookupService::DATA_REVISION_SOURCES_TRANSLATION));
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            throw $e;
        }

        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ASSET, (int) $asset->getId());
        $this->folders->invalidateAssetLists();
        $this->notices->assetChanged($id);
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
        if (!in_array($mode, ['add', 'remove'], true)) {
            $this->throwBadRequest('Invalid mode: ' . $mode);
        }

        $groups = $this->accessService->resolveGroups($groupIds);
        $assets = $this->findAllOrFail($assetIds);

        // Every right is checked before anything changes (and before the
        // transaction, so a refusal's audit row is kept, not rolled back).
        foreach ($assets as $asset) {
            $this->accessService->assertCanManage($asset, DataAccessSecurityService::PERMISSION_UPDATE);
        }

        $this->revising($assets, function () use ($assets, $groups, $mode, $groupIds, $assetIds): ?int {
            foreach ($assets as $asset) {
                foreach ($groups as $group) {
                    $mode === 'add' ? $asset->addGroup($group) : $asset->removeGroup($group);
                }
                $asset->touch(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
            }
            $this->entityManager->flush();

            return $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'assets',
                null,
                false,
                sprintf('Bulk %s groups [%s] on assets [%s]', $mode, implode(',', $groupIds), implode(',', $assetIds))
            )->getId();
        });

        foreach ($assets as $asset) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ASSET, (int) $asset->getId());
            $this->notices->assetChanged((int) $asset->getId());
        }
        $this->folders->invalidateAssetLists();

        return ['updated' => count($assets)];
    }

    /**
     * Move several assets into one folder (`$folderId` null/0 = the top level).
     *
     * @param list<int> $assetIds
     * @return array{moved: int}
     */
    public function bulkMoveToFolder(array $assetIds, ?int $folderId): array
    {
        $folder = $this->folders->folderOrNull($folderId);
        $assets = $this->findAllOrFail($assetIds);

        // Every right is checked before the first asset moves.
        foreach ($assets as $asset) {
            $this->accessService->assertCanManage($asset, DataAccessSecurityService::PERMISSION_UPDATE);
        }
        $this->revising($assets, function () use ($assets, $folder, $assetIds): ?int {
            foreach ($assets as $asset) {
                $asset->setFolder($folder);
                $asset->touch(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
            }
            $this->entityManager->flush();

            return $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'assets',
                null,
                false,
                sprintf('Moved assets [%s] to folder %s', implode(',', $assetIds), $folder?->getId() ?? 'top level')
            )->getId();
        });
        $this->folders->invalidateAssetLists();
        foreach ($assets as $asset) {
            $this->notices->assetChanged((int) $asset->getId());
        }

        return ['moved' => count($assets)];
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
        $assets = $this->findAllOrFail($assetIds);
        foreach ($assets as $asset) {
            $this->accessService->assertCanManage($asset, DataAccessSecurityService::PERMISSION_DELETE);
        }

        $this->markAssetsDeleted($assets);

        return ['deleted' => count($assets)];
    }

    public function deleteAsset(int $id): bool
    {
        $this->markAssetsDeleted([$this->reader->findManagedAsset($id, DataAccessSecurityService::PERMISSION_DELETE)]);

        return true;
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
        $asset = $this->assetRepository->find($id);
        if (!$asset instanceof Asset || !$asset->isDeleted()) {
            $this->throwNotFound('Asset not found');
        }
        $this->accessService->assertCanManage($asset, DataAccessSecurityService::PERMISSION_DELETE);

        $this->revising([$asset], function () use ($asset): ?int {
            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'assets',
                $asset->getId(),
                false,
                'Asset restored: ' . $asset->getName()
            );
            $this->deletedMarker->restore('assets', (int) $asset->getId());

            return $transaction->getId();
        }, LookupService::DATA_REVISION_OPERATIONS_RESTORE, true);
        $this->entityManager->refresh($asset);

        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ASSET, $id);
        $this->folders->invalidateAssetLists();
        $this->notices->assetChanged($id);

        return $this->reader->toArray($asset);
    }

    /**
     * Mark assets deleted (their delete right has been checked): the row, the bytes, the grants and the history all
     * stay (rule 5.6c, F285), in ONE transaction, one version per asset. A marked asset is left out of the lists
     * and is not delivered to visitors, unless a published page version that shows it needs it.
     *
     * @param list<Asset> $assets
     */
    private function markAssetsDeleted(array $assets): void
    {
        $userId = $this->userContext->getCurrentUser()?->getId();

        $this->revising($assets, function () use ($assets, $userId): array {
            $transactions = [];
            foreach ($assets as $asset) {
                $transaction = $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_DELETE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'assets',
                    $asset->getId(),
                    false,
                    'Asset marked deleted: ' . $asset->getName()
                );
                $transactionId = $transaction->getId();
                if ($transactionId !== null) {
                    $transactions[(int) $asset->getId()] = $transactionId;
                }
                $this->deletedMarker->mark('assets', (int) $asset->getId(), $userId);
            }

            return $transactions;
        }, LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED, true);

        foreach ($assets as $asset) {
            $this->entityManager->refresh($asset);
            // Live sync: the grants stay, so the roles that manage the asset hear of it as of any change.
            $this->notices->assetChanged((int) $asset->getId());
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ASSET, (int) $asset->getId());
        }
        $this->folders->invalidateAssetLists();
    }

    /**
     * Run a change of several assets as one transaction and record it as one version of each asset.
     *
     * @param list<Asset> $assets the assets the change touches
     * @param callable(): (int|array<int, int>|null) $change does the change and flushes it; returns the id of the
     *        transaction row that logs it, or the ids by asset id
     */
    private function revising(array $assets, callable $change, string $operation = LookupService::DATA_REVISION_OPERATIONS_UPDATE, bool $force = false): void
    {
        $scopes = [];
        $this->entityManager->beginTransaction();
        try {
            foreach ($assets as $asset) {
                $assetId = (int) $asset->getId();
                $scopes[$assetId] = $this->recorder->begin($this->revisionAdapter, $assetId);
            }
            $logged = $change();
            foreach ($scopes as $assetId => $scope) {
                $this->recorder->finish($scope, new RevisionWrite(
                    operation: $operation,
                    transactionId: is_array($logged) ? ($logged[$assetId] ?? null) : $logged,
                    force: $force,
                ));
            }
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            foreach ($scopes as $scope) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * The assets with these ids; every id must exist, otherwise nothing is
     * returned and the request is a 404 (so a bulk action never does half).
     *
     * @param list<int> $assetIds
     * @return list<Asset>
     */
    private function findAllOrFail(array $assetIds): array
    {
        $assets = $this->assetRepository->findByIds($assetIds);
        if (count($assets) !== count(array_unique($assetIds))) {
            $this->throwNotFound('Asset not found');
        }

        return $assets;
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
        if ($groupIds === null && $roleIds === null) {
            $this->throwBadRequest('Send group_ids, role_ids or both');
        }
        $folderRow = $this->entityManager->find(AssetFolder::class, $folderId);
        if (!$folderRow instanceof AssetFolder || $folderRow->isDeleted()) {
            $this->throwNotFound('Folder not found');
        }
        if ($roleIds !== null) {
            $this->assertManagingRolesNotEmptied(['role_ids' => $roleIds]);
        }

        $tree = $this->folders->folderTree();
        $assets = $this->assetRepository->findInFolders($this->folders->subtreeIds($folderId, $tree['children']));

        // Every right is checked before anything changes (and before the
        // transaction, so a refusal's audit row is kept, not rolled back).
        foreach ($assets as $asset) {
            $this->accessService->assertCanManage($asset, DataAccessSecurityService::PERMISSION_UPDATE);
        }

        $groups = $groupIds !== null ? $this->accessService->resolveGroups($groupIds) : null;
        // The caller counts as holding every asset of the subtree (they may update each one).
        $subtreeAssetIds = array_map(static fn (Asset $asset): int => (int) $asset->getId(), $assets);

        $this->revising($assets, function () use ($assets, $groups, $roleIds, $subtreeAssetIds, $folderId): ?int {
            foreach ($assets as $asset) {
                if ($groups !== null) {
                    $this->replaceGroups($asset, $groups);
                }
                if ($roleIds !== null) {
                    $this->accessService->setManagingRoles($asset, $roleIds, $subtreeAssetIds);
                }
                $asset->touch(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
            }
            $this->entityManager->flush();

            return $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'assets_folders',
                $folderId,
                false,
                sprintf(
                    'Access applied to %d assets in folder %d and below (groups: %s, roles: %s)',
                    count($assets),
                    $folderId,
                    $groups === null ? 'unchanged' : '[' . implode(',', array_map(static fn (Group $group): int => (int) $group->getId(), $groups)) . ']',
                    $roleIds === null ? 'unchanged' : '[' . implode(',', $this->accessService->withoutAdminRole($roleIds)) . ']'
                )
            )->getId();
        });

        foreach ($assets as $asset) {
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_ASSET, (int) $asset->getId());
            $this->notices->assetChanged((int) $asset->getId());
        }
        $this->folders->invalidateAssetLists();

        return ['updated' => count($assets)];
    }

    /**
     * An empty name falls back to `$fallback` (the uploaded or current name).
     */
    private function assetName(mixed $requested, string $fallback): ?string
    {
        $name = trim($this->asStringOrNull($requested) ?? '');
        $name = $name !== '' ? $name : trim($fallback);

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    /**
     * @param list<Group> $groups
     */
    private function replaceGroups(Asset $asset, array $groups): void
    {
        foreach ($asset->getGroups()->toArray() as $existing) {
            $asset->removeGroup($existing);
        }
        foreach ($groups as $group) {
            $asset->addGroup($group);
        }
    }

    /**
     * @return list<int>
     */
    private function toIntList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $item) {
            if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                $ids[] = (int) $item;
            }
        }

        return $ids;
    }

    /**
     * A `role_ids` that is present and empty would leave the asset to the admin
     * role alone (F63): only an admin may send that. An absent key is the
     * default on upload and "unchanged" on edit, so it is not checked.
     *
     * @param array<string, mixed> $data
     */
    private function assertManagingRolesNotEmptied(array $data): void
    {
        // The admin role is implicit and never stored, so a list that holds
        // only it leaves the asset to the admin role as well.
        if (array_key_exists('role_ids', $data) && $this->accessService->withoutAdminRole($this->toIntList($data['role_ids'])) === []) {
            $this->accessService->assertMayLeaveWithoutManagingRoles();
        }
    }

}

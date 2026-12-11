<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Service\CMS\AssetTexts;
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
use App\Service\Revision\Kind\AssetRevisionAdapter;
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
 * Reads assets and builds their API payload (task 2026-12-08-architecture-cleanup part 9).
 */
class AdminAssetReader extends BaseService
{
    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly CacheService $cache,
        private readonly AssetAccessService $accessService,
        private readonly AssetStorageService $storage,
        private readonly RevisionHistoryService $revisionHistory,
        private readonly AssetTexts $assetTexts,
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
        // null = admin (no restriction).
        $manageable = $this->accessService->manageableAssetIdsOrNull();

        // Per-caller scope, so users with different access never share a list.
        $aclScope = $manageable === null ? 'all' : md5(implode(',', $manageable));
        $cacheKey = "assets_list_{$page}_{$pageSize}_" . md5(($search ?? '') . '|' . ($groupId ?? '') . '|' . ($folderId ?? '') . '|' . $deleted->value) . "_{$aclScope}";

        /** @var array<string, mixed> $result */
        $result = $this->cache
            ->withCategory(CacheService::CATEGORY_ASSETS)
            ->getList(
                $cacheKey,
                function () use ($page, $pageSize, $search, $groupId, $folderId, $manageable, $deleted): array {
                    $altMatches = $search !== null && $search !== '' ? $this->assetTexts->ownersMatching($search) : [];
                    $result = $this->assetRepository->findAssetsWithPagination($page, $pageSize, $search, $groupId, $manageable, $folderId, $deleted, $altMatches);
                    $assetIds = array_map(static fn (Asset $asset): int => (int) $asset->getId(), $result['assets']);
                    $roles = $this->accessService->managingRoles($assetIds);
                    $alts = $this->assetTexts->rows($assetIds);

                    return [
                        'assets' => array_map(fn (Asset $asset): array => $this->payload($asset, $roles[(int) $asset->getId()] ?? [], $alts[(int) $asset->getId()] ?? []), $result['assets']),
                        'pagination' => [
                            'page' => $page,
                            'pageSize' => $pageSize,
                            'total' => $result['total'],
                            'totalPages' => ceil($result['total'] / $pageSize)
                        ]
                    ];
                }
            );

        // What the caller may do with each asset is NOT cached: the cached page
        // is shared by every caller with the same manageable set, but viewing
        // depends on the caller's groups and updating/deleting on the grant bits.
        $result['assets'] = $this->withCallerRights($this->asArray($result['assets'] ?? null));

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAssetById(int $id): array
    {
        return $this->toArray($this->findManagedAsset($id, DataAccessSecurityService::PERMISSION_READ));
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
        $this->findManagedAsset($id, DataAccessSecurityService::PERMISSION_READ);

        return $this->revisionHistory->page(AssetRevisionAdapter::KIND, $id, $page, $pageSize);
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
        return $this->withCallerRights([$this->payload($asset, $roles)])[0];
    }

    /**
     * Add the caller's rights to asset payloads. Never put the result in a
     * shared cache: it differs per caller.
     *
     * @param array<mixed> $payloads asset payloads as built by {@see payload()}
     * @return list<array<string, mixed>>
     */
    public function withCallerRights(array $payloads): array
    {
        $assets = array_map(fn (mixed $payload): array => $this->asAssocArray($payload), array_values($payloads));

        $groupIdsByAsset = [];
        foreach ($assets as $asset) {
            $groupIdsByAsset[$this->asInt($asset['id'] ?? 0)] = array_values(array_map(
                fn (mixed $group): int => $this->asInt($this->asAssocArray($group)['id'] ?? 0),
                $this->asArray($asset['groups'] ?? null)
            ));
        }
        $rights = $this->accessService->rightsFor($groupIdsByAsset);

        return array_map(
            fn (array $asset): array => $asset + ($rights[$this->asInt($asset['id'] ?? 0)] ?? ['can_view' => false, 'can_update' => false, 'can_delete' => false]),
            $assets
        );
    }

    /**
     * The cache-safe API shape of an asset: everything that is the same for
     * every caller. Rights are added per caller by {@see withCallerRights()}.
     *
     * @param list<array{id: int, name: string}>|null $roles null = look them up
     * @param list<array{language_id: int, locale: string, alt: string}>|null $translations the alt per language; null = look it up
     * @return array<string, mixed>
     */
    public function payload(Asset $asset, ?array $roles = null, ?array $translations = null): array
    {
        return [
            'id' => $asset->getId(),
            'uuid' => $asset->getUuid(),
            'asset_type' => $asset->getAssetType()->getLookupValue(),
            'name' => $asset->getName(),
            'url' => $this->storage->publicUrl($asset->getUuid()),
            'mime_type' => $asset->getMimeType(),
            'extension' => $asset->getExtension(),
            'file_name' => $this->storage->downloadName($asset),
            'size' => $asset->getSize(),
            // The alt per language (owner `asset` of the text store)
            'translations' => $translations ?? $this->assetTexts->rows([(int) $asset->getId()])[(int) $asset->getId()] ?? [],
            'folder_id' => $asset->getFolder()?->getId(),
            'roles' => $roles ?? $this->accessService->managingRoles([(int) $asset->getId()])[(int) $asset->getId()] ?? [],
            'groups' => array_values(array_map(
                static fn (Group $group): array => ['id' => $group->getId(), 'name' => $group->getName()],
                $asset->getGroups()->toArray()
            )),
            'created_at' => $asset->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updated_at' => $asset->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ] + ($asset->isDeleted() ? ['deleted_at' => $asset->getDeletedAt()?->format(\DateTimeInterface::ATOM)] : []);
    }

    public function findManagedAsset(int $id, int $permission): Asset
    {
        $asset = $this->assetRepository->find($id);
        // A marked asset can be read (admin, history) but not changed or deleted again: restore it first.
        if (!$asset instanceof Asset || ($asset->isDeleted() && $permission !== DataAccessSecurityService::PERMISSION_READ)) {
            throw ServiceException::withText('asset_not_found', 'Asset not found', Response::HTTP_NOT_FOUND);
        }

        $this->accessService->assertCanManage($asset, $permission);

        return $asset;
    }

}

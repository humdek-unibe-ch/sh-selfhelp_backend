<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Repository\AssetRepository;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminAssetFolderService;
use App\Service\CMS\Admin\AssetAccessService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\AssetFolderRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The folder service of a hand-built asset writer that notes when, and inside how many open transactions, the asset
 * lists are cleared: a bundle import clears them once, after its outer commit and never before it, and a refused or
 * failed import clears none.
 */
final class RecordingAssetFolderService extends AdminAssetFolderService
{
    /**
     * The transaction nesting level of the connection at every clearing of the asset lists, in order.
     *
     * @var list<int>
     */
    public array $clearedAtLevel = [];

    public function __construct(
        AssetRepository $assetRepository,
        private readonly EntityManagerInterface $watched,
        TransactionService $transactionService,
        CacheService $cache,
        AssetAccessService $accessService,
        DeletedMarker $deletedMarker,
        UserContextService $userContext,
        RevisionRecorder $recorder,
        AssetFolderRevisionAdapter $folderAdapter,
        RevisionHistoryService $revisionHistory,
    ) {
        parent::__construct(
            $assetRepository,
            $watched,
            $transactionService,
            $cache,
            $accessService,
            $deletedMarker,
            $userContext,
            $recorder,
            $folderAdapter,
            $revisionHistory,
        );
    }

    public function invalidateAssetLists(): void
    {
        $this->clearedAtLevel[] = $this->watched->getConnection()->getTransactionNestingLevel();

        parent::invalidateAssetLists();
    }
}

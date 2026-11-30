<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\AssetRevisionAdapter;
use App\Service\Revision\RevisionDraft;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionTraceResolver;
use App\Service\Revision\RevisionWrite;
use App\Service\Versioning\VersionRef;
use Doctrine\ORM\EntityManagerInterface;

/**
 * An asset's versions for the code that needs one by name (F285): the reference of the version an asset has now,
 * which a queued mail pins its attachment to, and the stored file of a version, which the job sends later even when
 * the asset has been replaced meanwhile.
 *
 * The versions are the `asset` kind of the revision journal ({@see AssetRevisionAdapter}); the bytes of each version
 * stay on disk under their hash ({@see AssetStorageService}).
 */
final class AssetVersionService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionJournal $journal,
        private readonly RevisionRecorder $recorder,
        private readonly AssetRevisionAdapter $adapter,
        private readonly RevisionTraceResolver $traces,
        private readonly AssetStorageService $storage,
    ) {
    }

    /**
     * The reference (`asset:<id>@v<n>`) of the version the asset has now. An asset the journal has not seen yet gets
     * its first version here, written whole from what it is now (history begins when it is first needed); an asset
     * that does not exist has none (null).
     */
    public function currentRef(int $assetId): ?string
    {
        $exists = $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM assets WHERE id = :id', ['id' => $assetId]);
        if ($exists === false) {
            return null;
        }

        $scope = $this->recorder->begin($this->adapter, $assetId);
        try {
            $version = $this->journal->currentVersion(AssetRevisionAdapter::KIND, $assetId);
            if ($version === 0 && $scope->before !== null && $scope->before !== []) {
                $this->journal->appendSnapshot(
                    new RevisionDraft(
                        AssetRevisionAdapter::KIND,
                        $assetId,
                        $this->adapter->scopeKey($assetId),
                        1,
                        LookupService::DATA_REVISION_OPERATIONS_BASELINE,
                        LookupService::DATA_REVISION_SOURCES_SYSTEM,
                        $this->traces->system(),
                    ),
                    $scope->before,
                );
                $version = 1;
            }
        } catch (\Throwable $e) {
            $this->recorder->abandon($scope);

            throw $e;
        }
        // Nothing about the asset changed: no revision of its own, the lock and a transaction opened here end.
        $this->recorder->finish($scope, new RevisionWrite());

        return $version > 0 ? VersionRef::asset($assetId, $version) : null;
    }

    /**
     * The stored file of the version a reference names; null when the reference is not an asset's, the version does
     * not exist or its bytes are gone.
     */
    public function fileOf(string $reference): ?string
    {
        $parsed = VersionRef::parse($reference);
        if ($parsed === null || $parsed['kind'] !== AssetRevisionAdapter::KIND) {
            return null;
        }

        try {
            $state = $this->journal->stateAt(AssetRevisionAdapter::KIND, $parsed['id'], $parsed['version']);
        } catch (ServiceException) {
            return null;
        }

        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT uuid, content_hash FROM assets WHERE id = :id',
            ['id' => $parsed['id']],
        );
        if ($row === false || !is_string($row['uuid'])) {
            return null;
        }

        $hash = $state[RevisionPart::identityOf(AssetRevisionAdapter::PART_HASH, null)] ?? null;
        $hash = $hash?->value;
        if ($hash === null) {
            // The version records no bytes: an asset stored before hashes were kept, still under its uuid.
            return $this->storage->resolveForDelivery($row['uuid']);
        }

        // An old version is only ever read by its hash; the file under the uuid is the bytes the asset had when it was
        // first replaced, which is only that version's when it is still the asset's current one.
        $byHash = $this->storage->resolveForDelivery('', $hash);
        if ($byHash !== null) {
            return $byHash;
        }

        return $row['content_hash'] === $hash ? $this->storage->resolveForDelivery($row['uuid']) : null;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Admin;

use App\Repository\LookupCodeSql;
use App\Service\CMS\AssetTexts;
use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Asset;
use App\Entity\User;
use App\Repository\AssetRepository;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminAssetFolderService;
use App\Service\CMS\Admin\AdminAssetReader;
use App\Service\CMS\Admin\AdminAssetService;
use App\Service\CMS\Admin\AdminAssetWriter;
use App\Service\CMS\Admin\AssetAccessService;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Admin\AssetUploadInspector;
use App\Service\Core\DeletedMarker;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\AssetFolderRevisionAdapter;
use App\Service\Revision\Kind\AssetRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Sync\ChangeNoticeService;
use App\Tests\Support\FailingCommitEntityManager;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The commit is the last step of an upload or an edit, and the only one that
 * comes after the bytes are already in place. When the database refuses it,
 * nothing may change for the asset: its row, its bytes and its history stay as
 * they were, and no staged temporary file stays behind (F97). A file named after
 * the SHA-256 of its bytes that nobody refers to is harmless and may stay: stored
 * bytes never change and may be shared with another asset.
 */
final class AdminAssetCommitFailureTest extends QaKernelTestCase
{
    private FailingCommitEntityManager $failing;
    private AdminAssetService $assets;
    private AssetStorageService $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));

        $repository = $this->em->getRepository(Asset::class);
        self::assertInstanceOf(AssetRepository::class, $repository);

        $this->storage = $this->service(AssetStorageService::class);
        $this->failing = new FailingCommitEntityManager($this->em);
        $reader = new AdminAssetReader(
            $repository,
            $this->service(CacheService::class),
            $this->service(AssetAccessService::class),
            $this->storage,
            $this->service(RevisionHistoryService::class),
            $this->service(AssetTexts::class),
        );
        $folders = new AdminAssetFolderService(
            $repository,
            $this->failing,
            $this->service(TransactionService::class),
            $this->service(CacheService::class),
            $this->service(AssetAccessService::class),
            $this->service(DeletedMarker::class),
            $this->service(UserContextService::class),
            $this->service(RevisionRecorder::class),
            $this->service(AssetFolderRevisionAdapter::class),
            $this->service(RevisionHistoryService::class),
        );
        $writer = new AdminAssetWriter(
            $repository,
            $this->failing,
            $this->service(TransactionService::class),
            $this->service(AssetUploadInspector::class),
            $this->service(CacheService::class),
            $this->service(AssetAccessService::class),
            $this->storage,
            $this->service(ChangeNoticeService::class),
            $this->service(RevisionRecorder::class),
            $this->service(AssetRevisionAdapter::class),
            $this->service(DeletedMarker::class),
            $this->service(UserContextService::class),
            $reader,
            $folders,
            $this->service(AssetTexts::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $this->assets = new AdminAssetService($reader, $folders, $writer);
    }


    public function testAnUploadWhoseCommitFailsLeavesNoRowAndNoTemporaryFile(): void
    {
        $temporaryBefore = $this->temporaryFilesInStorage();
        $revisionsBefore = $this->assetRevisionCount();
        $this->failing->failNextCommit();

        try {
            $this->assets->createAsset($this->upload('bytes of a failed upload', 'qa-commit-create.txt'), ['name' => 'qa commit create']);
            self::fail('The failed commit must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame(FailingCommitEntityManager::MESSAGE, $e->getMessage());
        }


        self::assertSame($temporaryBefore, $this->temporaryFilesInStorage(), 'Nothing temporary is left');
        $this->em->clear();
        self::assertNull($this->em->getRepository(Asset::class)->findOneBy(['name' => 'qa commit create']), 'No row was kept either');
        self::assertSame($revisionsBefore, $this->assetRevisionCount(), 'No version of the asset survived the rollback');
    }

    public function testAnEditWhoseCommitFailsKeepsTheOldBytesAndTheOldRow(): void
    {
        $created = $this->assets->createAsset($this->upload('old bytes', 'qa-commit-edit.txt'), ['name' => 'qa commit edit', 'translations' => [['language_id' => 1, 'alt' => 'old alt']]]);
        $id = $this->asInt($created['id']);
        $oldHash = hash('sha256', 'old bytes');
        $temporaryBefore = $this->temporaryFilesInStorage();
        $versionBefore = $this->currentVersionOf($id);

        $this->failing->failNextCommit();
        try {
            $this->assets->updateAsset($id, ['translations' => [['language_id' => 1, 'alt' => 'new alt']]], $this->upload('new bytes that are longer', 'qa-commit-edit.txt'));
            self::fail('The failed commit must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame(FailingCommitEntityManager::MESSAGE, $e->getMessage());
        }

        self::assertSame($temporaryBefore, $this->temporaryFilesInStorage(), 'No staged or backup file is left');

        $this->em->clear();
        $row = $this->em->getRepository(Asset::class)->find($id);
        self::assertInstanceOf(Asset::class, $row);
        self::assertSame([['language_id' => 1, 'locale' => 'de-CH', 'alt' => 'old alt']], $this->service(AssetTexts::class)->rows([$id])[$id] ?? [], 'The asset is as it was, its alt included');
        self::assertSame(strlen('old bytes'), $row->getSize());
        self::assertSame($oldHash, $row->getContentHash(), 'The row still points at the old bytes');
        $path = $this->storage->resolveForDelivery($row->getContentHash());
        self::assertNotNull($path, 'The old bytes are still served');
        self::assertSame('old bytes', file_get_contents($path));
        self::assertSame($versionBefore, $this->currentVersionOf($id), 'The failed edit left no version');
    }

    public function testADeleteWhoseCommitFailsLeavesTheAssetLive(): void
    {
        $created = $this->assets->createAsset($this->upload('kept bytes', 'qa-commit-delete.txt'), ['name' => 'qa commit delete']);
        $id = $this->asInt($created['id']);
        $hash = hash('sha256', 'kept bytes');
        $versionBefore = $this->currentVersionOf($id);
        // The delete is a request of its own, with a fresh entity manager.
        $this->em->clear();

        $this->failing->failNextCommit();
        try {
            $this->assets->deleteAsset($id);
            self::fail('The failed commit must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame(FailingCommitEntityManager::MESSAGE, $e->getMessage());
        }

        $this->em->clear();
        $row = $this->em->getRepository(Asset::class)->find($id);
        self::assertInstanceOf(Asset::class, $row);
        self::assertFalse($row->isDeleted(), 'The mark was rolled back with the rest');
        $path = $this->storage->resolveForDelivery($hash);
        self::assertNotNull($path);
        self::assertSame('kept bytes', file_get_contents($path), 'The file is still there');
        self::assertSame($versionBefore, $this->currentVersionOf($id), 'The failed delete left no version');
    }

    public function testAStagedFileThatAKilledProcessLeftIsRemovedAtTheNextUpload(): void
    {
        $root = $this->storage->storageRoot();
        if (!is_dir($root)) {
            mkdir($root, 0755, true);
        }
        $stale = $root . '/.qa-killed-' . bin2hex(random_bytes(4)) . '.part';
        $running = $root . '/.qa-running-' . bin2hex(random_bytes(4)) . '.part';
        file_put_contents($stale, 'left behind by a killed process');
        file_put_contents($running, 'staged by an upload that is still running');
        touch($stale, time() - 2 * 3600);

        try {
            $this->assets->createAsset($this->upload('bytes of the next upload', 'qa-stale-part.txt'), ['name' => 'qa stale part']);

            self::assertFileDoesNotExist($stale, 'A staged file older than an hour is removed by the next upload (F97).');
            self::assertFileExists($running, 'A staged file of an upload that may still run is left alone.');
        } finally {
            @unlink($stale);
            @unlink($running);
        }
    }

    private function upload(string $bytes, string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_asset');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * Files in the asset storage that are not stored bytes: a staged upload (`.part`) or a backup that a step that
     * failed or a killed process would leave. Stored bytes are named after their hash.
     *
     * @return list<string>
     */
    private function temporaryFilesInStorage(): array
    {
        $root = $this->storage->storageRoot();
        $files = [];
        foreach (array_diff(scandir($root) ?: [], ['.', '..']) as $file) {
            if (!$this->storage->isHash($file)) {
                $files[] = $file;
            }
        }
        sort($files);

        return $files;
    }

    private function currentVersionOf(int $assetId): int
    {
        return $this->asInt($this->em->getConnection()->fetchOne(
            "SELECT COALESCE(MAX(version), 0) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'asset'") . " AND item_id = :id",
            ['id' => $assetId],
        ));
    }

    private function assetRevisionCount(): int
    {
        return $this->asInt($this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'asset'") . ""));
    }
}

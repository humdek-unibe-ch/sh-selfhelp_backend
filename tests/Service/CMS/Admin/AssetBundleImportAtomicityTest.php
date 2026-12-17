<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Asset;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\AssetRepository;
use App\Repository\LanguageRepository;
use App\Repository\LookupCodeSql;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminAssetReader;
use App\Service\CMS\Admin\AdminAssetService;
use App\Service\CMS\Admin\AdminAssetWriter;
use App\Service\CMS\Admin\AssetAccessService;
use App\Service\CMS\Admin\AssetExportImportService;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Admin\AssetUploadInspector;
use App\Service\CMS\Admin\BundleEnvelope;
use App\Service\CMS\Admin\BundleReferences;
use App\Service\CMS\AssetTexts;
use App\Service\Core\DeletedMarker;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\AssetFolderRevisionAdapter;
use App\Service\Revision\Kind\AssetRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Sync\ChangeNoticeService;
use App\Service\System\SystemInstanceService;
use App\Tests\Support\AssetFixtures;
use App\Tests\Support\FailingCommitEntityManager;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\QaKernelTestCase;
use App\Tests\Support\RecordingAssetFolderService;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The asset bundle import is all or nothing (P2-A7). A bundle whose first entry is valid and whose second is not, and
 * one whose write fails part way, change nothing that is persisted: the assets, their groups, the grants of their
 * managers, their texts, their versions, the folders the bundle named and the transaction log are as they were, the
 * staged files are gone, the asset lists were not cleared, and the bytes that were stored before, a file shared with
 * another asset included, are intact. A successful import clears the asset lists once, after the outer commit.
 *
 * Stored bytes are never removed (F97): the file of an entry that was written before the failure stays as an
 * unreferenced file, which is harmless.
 */
final class AssetBundleImportAtomicityTest extends QaKernelTestCase
{
    private FailingCommitEntityManager $failing;
    private RecordingAssetFolderService $folders;
    private AdminAssetService $adminAssets;
    private AssetStorageService $storage;
    private AssetRepository $assets;
    private AssetExportImportService $import;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));

        $repository = $this->em->getRepository(Asset::class);
        self::assertInstanceOf(AssetRepository::class, $repository);
        $this->assets = $repository;

        // The writer is built by hand over an entity manager whose commit can be made to fail, and over a folder
        // service that notes every clearing of the asset lists.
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
        $this->folders = new RecordingAssetFolderService(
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
            $this->folders,
            $this->service(AssetTexts::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $this->adminAssets = new AdminAssetService($reader, $this->folders, $writer);
        $this->import = new AssetExportImportService(
            $repository,
            $this->adminAssets,
            $this->service(AssetAccessService::class),
            $this->storage,
            $this->service(AssetTexts::class),
            $this->service(LanguageRepository::class),
            $this->service(BundleReferences::class),
            $this->service(SystemInstanceService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    #[TestDox('A valid first entry and a second entry that names a missing group: the bundle is refused before anything is written')]
    public function testAnEntryRefusedBeforeAnythingIsWrittenLeavesNothing(): void
    {
        (new GroupFactory($this->em))->createGroup('qa_atomic_group');
        $first = $this->entry(AssetFixtures::png(bin2hex(random_bytes(8))), ['groups' => ['@group:qa_atomic_group'], 'folder_path' => ['qa-atomic', 'inner'], 'texts' => ['alt' => ['de-CH' => 'Ein Bild']]]);
        $second = $this->entry(AssetFixtures::png(bin2hex(random_bytes(8))), ['groups' => ['@group:qa_atomic_missing']]);
        $before = $this->state();
        $temporaryBefore = $this->temporaryFilesInStorage();

        $errors = $this->importRefused($this->bundle([$first, $second]));

        self::assertSame(
            [['path' => 'assets[1]', 'code' => 'bundle_reference', 'message' => '@group:qa_atomic_missing is not a group of this install']],
            $errors,
        );
        self::assertSame($before, $this->state());
        self::assertSame($temporaryBefore, $this->temporaryFilesInStorage(), 'No staged file is left');
        self::assertFileDoesNotExist($this->storage->contentPath($first['hash']), 'The bytes of the valid entry were not written for nothing');
        self::assertSame([], $this->folders->clearedAtLevel, 'The asset lists were not cleared for an import that changed nothing');
    }

    #[TestDox('A valid first and second entry and a third whose write fails: every row is rolled back and the bytes that were there are intact')]
    public function testAFailureWhileAnAssetIsWrittenRollsEverythingBackAndKeepsTheBytesThatWereThere(): void
    {
        (new GroupFactory($this->em))->createGroup('qa_atomic_group');
        // An asset of this install that shares its bytes with the first entry of the bundle
        $sharedBytes = AssetFixtures::png('shared-' . bin2hex(random_bytes(8)));
        $existing = $this->adminAssets->createAsset($this->upload($sharedBytes, 'qa-atomic-existing.png'), ['name' => 'qa atomic existing']);
        $existingId = $this->asInt($existing['id']);
        $this->folders->clearedAtLevel = [];

        $first = $this->entry($sharedBytes, ['groups' => ['@group:qa_atomic_group'], 'folder_path' => ['qa-atomic', 'inner'], 'texts' => ['alt' => ['de-CH' => 'Ein Bild']]]);
        $second = $this->entry(AssetFixtures::png('new-' . bin2hex(random_bytes(8))), ['texts' => ['alt' => ['de-CH' => 'Noch ein Bild']]]);
        // It passes every check of the bundle and is refused when it is written: the content is no PNG
        $third = $this->entry('this is not a png', []);
        $before = $this->state();
        $temporaryBefore = $this->temporaryFilesInStorage();

        $errors = $this->importRefused($this->bundle([$first, $second, $third]));

        self::assertSame(
            [['path' => 'assets[2]', 'code' => 'invalid_asset', 'message' => 'The file content does not match its extension']],
            $errors,
        );
        $this->em->clear();
        self::assertSame($before, $this->state(), 'The two assets that were written are rolled back with their groups, grants, texts, versions and folders');
        self::assertNull($this->assets->findOneByUuid($first['uuid']));
        self::assertNull($this->assets->findOneByUuid($second['uuid']));
        self::assertSame(0, $this->assets->count(['contentHash' => $second['hash']]), 'Nothing refers to the bytes the rolled-back entry wrote');
        self::assertSame($temporaryBefore, $this->temporaryFilesInStorage(), 'The staged files are gone');
        self::assertSame([], $this->folders->clearedAtLevel, 'The asset lists were not cleared');

        // The bytes that were stored before, shared with an entry of the refused bundle, are intact and still served
        $path = $this->storage->contentPath($first['hash']);
        self::assertFileExists($path);
        self::assertSame($sharedBytes, file_get_contents($path));
        $existingRow = $this->assets->find($existingId);
        self::assertInstanceOf(Asset::class, $existingRow);
        $served = $this->storage->resolveForDelivery((string) $existingRow->getContentHash());
        self::assertNotNull($served, 'The asset of this install is still served');
        self::assertSame($sharedBytes, file_get_contents($served));
    }

    #[TestDox('A commit of the whole import that fails: every row is rolled back, no list is cleared, and the same bundle imports afterwards')]
    public function testAFailingOuterCommitRollsEverythingBackAndClearsNoList(): void
    {
        (new GroupFactory($this->em))->createGroup('qa_atomic_group');
        $first = $this->entry(AssetFixtures::png('one-' . bin2hex(random_bytes(8))), ['groups' => ['@group:qa_atomic_group'], 'folder_path' => ['qa-atomic'], 'texts' => ['alt' => ['de-CH' => 'Ein Bild']]]);
        $second = $this->entry(AssetFixtures::png('two-' . bin2hex(random_bytes(8))), ['texts' => ['alt' => ['de-CH' => 'Noch ein Bild']]]);
        $zip = $this->bundle([$first, $second]);
        $before = $this->state();
        $temporaryBefore = $this->temporaryFilesInStorage();

        // The two assets are two savepoints of the outer transaction: the third commit is the outer one
        $this->failing->failCommitNumber(3);
        try {
            $this->import->importFromZip($this->uploadOf($zip));
            self::fail('The failed commit must reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame(FailingCommitEntityManager::MESSAGE, $e->getMessage());
        }

        $this->em->clear();
        self::assertSame($before, $this->state(), 'Nothing of the two assets survived the rollback');
        self::assertSame($temporaryBefore, $this->temporaryFilesInStorage(), 'No staged file is left');
        self::assertSame([], $this->folders->clearedAtLevel, 'The asset lists were not cleared before the commit that did not happen');

        // The same bundle imports once the database accepts the commit
        $result = $this->import->importFromZip($this->uploadOf($zip));
        self::assertSame(['imported' => 2, 'warnings' => []], $result);
        self::assertNotNull($this->assets->findOneByUuid($first['uuid']));
        self::assertNotNull($this->assets->findOneByUuid($second['uuid']));
    }

    #[TestDox('A successful import clears the asset lists once, after the outer commit and not after each asset')]
    public function testASuccessfulImportClearsTheListsOnceAfterTheOuterCommit(): void
    {
        $first = $this->entry(AssetFixtures::png('one-' . bin2hex(random_bytes(8))), []);
        $second = $this->entry(AssetFixtures::png('two-' . bin2hex(random_bytes(8))), []);
        $third = $this->entry(AssetFixtures::png('three-' . bin2hex(random_bytes(8))), ['folder_path' => ['qa-atomic']]);
        $level = $this->em->getConnection()->getTransactionNestingLevel();

        $result = $this->import->importFromZip($this->uploadOf($this->bundle([$first, $second, $third])));

        self::assertSame(['imported' => 3, 'warnings' => []], $result);
        self::assertSame([$level], $this->folders->clearedAtLevel, 'Once, and with the transactions of the import closed again');
    }

    // -- helpers -------------------------------------------------------------

    /**
     * An entry of a bundle: a new uuid, these bytes, and what `$override` sets on the entry of the manifest.
     *
     * @param array<string, mixed> $override
     * @return array{uuid: string, hash: string, bytes: string, manifest: array<string, mixed>}
     */
    private function entry(string $bytes, array $override): array
    {
        $uuid = $this->storage->generateUuid();

        return [
            'uuid' => $uuid,
            'hash' => hash('sha256', $bytes),
            'bytes' => $bytes,
            'manifest' => $override + [
                'uuid' => $uuid,
                'name' => 'qa-atomic-' . substr($uuid, 0, 8),
                'texts' => [],
                'mime_type' => 'image/png',
                'extension' => 'png',
                'asset_type' => 'Asset',
                'groups' => [],
                'bundle_path' => 'files/' . $uuid,
            ],
        ];
    }

    /**
     * @param list<array{uuid: string, hash: string, bytes: string, manifest: array<string, mixed>}> $entries
     */
    private function bundle(array $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_bundle');
        $this->tempFiles[] = $path;

        // On Windows a scanner may hold the new file for a moment and the library cannot rename its temporary file over
        // it ("Permission denied"): the archive is built again a few times before the test fails.
        for ($attempt = 1; ; $attempt++) {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
            foreach ($entries as $entry) {
                $zip->addFromString('files/' . $entry['uuid'], $entry['bytes']);
            }
            $zip->addFromString('manifest.json', (string) json_encode(BundleEnvelope::wrap(
                BundleEnvelope::FORMAT_ASSET,
                '0.0.0',
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
                ['assets' => array_column($entries, 'manifest')],
            )));
            if ($zip->close()) {
                return $path;
            }
            self::assertLessThan(5, $attempt, 'ZipArchive::close() failed: ' . $zip->getStatusString() . ' (' . $path . ')');
            usleep(100_000 * $attempt);
        }
    }

    /**
     * Import a bundle that is refused as a whole; returns the problems it lists.
     *
     * @return list<array<string, mixed>>
     */
    private function importRefused(string $zip): array
    {
        try {
            $this->import->importFromZip($this->uploadOf($zip));
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());

            return array_values(array_map(fn (mixed $error): array => $this->asArray($error), $this->asArray(($e->getData() ?? [])['errors'] ?? null)));
        }
        self::fail('The bundle must be refused as a whole');
    }

    /**
     * An uploaded file made of `$bytes`.
     */
    private function upload(string $bytes, string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_atomic');
        $this->tempFiles[] = $path;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * A bundle as an upload: a copy, because an uploaded file in test mode is moved by the import.
     */
    private function uploadOf(string $bundlePath): UploadedFile
    {
        return $this->upload((string) file_get_contents($bundlePath), 'qa-bundle.zip');
    }

    /**
     * The rows an import writes, counted: assets, their groups, the grants of their managers, their texts and
     * versions, the folders and the transaction log.
     *
     * @return array<string, int>
     */
    private function state(): array
    {
        $queries = [
            'assets' => 'SELECT COUNT(*) FROM assets',
            'groups of assets' => 'SELECT COUNT(*) FROM rel_assets_groups',
            'grants' => 'SELECT COUNT(*) FROM role_data_access',
            'texts of assets' => "SELECT COUNT(*) FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'asset'") . "",
            'versions of assets' => "SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'asset'") . "",
            'folders' => 'SELECT COUNT(*) FROM assets_folders',
            'transactions' => 'SELECT COUNT(*) FROM transactions',
        ];
        $state = [];
        foreach ($queries as $name => $sql) {
            $state[$name] = $this->asInt($this->em->getConnection()->fetchOne($sql));
        }

        return $state;
    }

    /**
     * Files in the asset storage that are not stored bytes: a staged upload (`.part`) or a backup.
     *
     * @return list<string>
     */
    private function temporaryFilesInStorage(): array
    {
        $root = $this->storage->storageRoot();
        $files = [];
        foreach (array_diff(is_dir($root) ? (scandir($root) ?: []) : [], ['.', '..']) as $file) {
            if (!$this->storage->isHash($file)) {
                $files[] = $file;
            }
        }
        sort($files);

        return $files;
    }
}

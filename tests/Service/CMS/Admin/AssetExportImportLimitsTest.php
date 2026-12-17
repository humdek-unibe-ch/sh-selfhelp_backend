<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Admin;

use App\Service\CMS\AssetTexts;
use App\Repository\LanguageRepository;
use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Asset;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\AssetRepository;
use App\Service\CMS\Admin\AdminAssetService;
use App\Service\CMS\Admin\AssetAccessService;
use App\Service\CMS\Admin\AssetExportImportService;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Admin\BundleEnvelope;
use App\Service\CMS\Admin\BundleReferences;
use App\Service\System\SystemInstanceService;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The size limits of a bundle, with small limits so they can be reached:
 * the real ones (512 MB per file, 4 GB in total) are far too big to test with
 * real files, and are constructor arguments for exactly that reason.
 *
 * An import is all or nothing: a file over the limit refuses the whole bundle and names its entry, and so does a
 * bundle over the total limit; nothing is created and no bytes reach the storage. An export that could not be
 * imported again is refused before any archive is started.
 */
final class AssetExportImportLimitsTest extends QaKernelTestCase
{
    private AssetStorageService $storage;
    private AssetRepository $assets;
    private AdminAssetService $adminAssets;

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
        $this->storage = $this->service(AssetStorageService::class);
        $this->adminAssets = $this->service(AdminAssetService::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function testAFileOverTheLimitRefusesTheWholeBundleAndNamesItsEntry(): void
    {
        $small = $this->newUuid();
        $big = $this->newUuid();
        // A stored file is named after its bytes: an earlier test may have stored these ones.
        $smallBytesPath = $this->storage->contentPath(hash('sha256', '12345'));
        $bigBytesPath = $this->storage->contentPath(hash('sha256', '12345678901'));
        @unlink($bigBytesPath);
        $smallStoredBefore = is_file($smallBytesPath);
        $zip = $this->bundle([$small => '12345', $big => '12345678901']);

        try {
            $this->bundleService(maxFileBytes: 10)->importFromZip($this->upload($zip));
            self::fail('A file over the limit must refuse the whole bundle');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame(BundleEnvelope::CODE_INVALID, $e->getMessage());
            self::assertSame(
                [['path' => 'assets[1]', 'code' => 'file_too_large', 'message' => 'File is larger than the 10 bytes a bundle file may have']],
                ($e->getData() ?? [])['errors'] ?? null,
            );
        }

        self::assertNull($this->assets->findOneByUuid($small), 'The valid asset of the bundle was not created either');
        self::assertNull($this->assets->findOneByUuid($big), 'The oversized asset was not created');
        self::assertFileDoesNotExist($bigBytesPath, 'and its bytes never reached the storage');
        self::assertSame($smallStoredBefore, is_file($smallBytesPath), 'The bytes of the valid asset were not stored for nothing');
    }

    public function testTheTotalLimitRefusesTheWholeBundle(): void
    {
        $first = $this->newUuid();
        $second = $this->newUuid();
        $third = $this->newUuid();
        $fourth = $this->newUuid();
        $zip = $this->bundle([$first => '12345', $second => '12345', $third => '12345', $fourth => '1']);

        try {
            $this->bundleService(maxTotalBytes: 12)->importFromZip($this->upload($zip));
            self::fail('A bundle over the total limit must be refused');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            $errors = ($e->getData() ?? [])['errors'] ?? null;
            // 10 bytes fit, the third file would make it 15: it is named once, the small fourth file fits again
            self::assertSame(
                [['path' => 'assets[2]', 'code' => 'bundle_too_large', 'message' => 'Bundle exceeds the 12 bytes it may hold in total']],
                $errors,
            );
        }

        foreach ([$first, $second, $third, $fourth] as $uuid) {
            self::assertNull($this->assets->findOneByUuid($uuid), 'Nothing of a refused bundle is created');
        }
    }

    public function testAnExportOfMoreAssetsThanTheLimitIsRefused(): void
    {
        $this->createAsset('12345', 'qa-limit-count-1');
        $this->createAsset('12345', 'qa-limit-count-2');
        $archivesBefore = $this->exportArchives();

        try {
            $this->bundleService(maxAssets: 1)->exportToZipFile([]);
            self::fail('An export over the asset limit must be refused');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('bad_request', $e->getMessage());
            self::assertStringContainsString('at most 1 assets', $e->displayText());
        }

        self::assertSame($archivesBefore, $this->exportArchives(), 'No archive was started');
    }

    public function testAnExportThatCouldNotBeImportedAgainIsRefusedBeforeAnArchiveIsStarted(): void
    {
        $first = $this->createAsset('12345', 'qa-limit-bytes-1');
        $second = $this->createAsset('12345', 'qa-limit-bytes-2');
        $archivesBefore = $this->exportArchives();

        try {
            $this->bundleService(maxTotalBytes: 8)->exportToZipFile([$first, $second]);
            self::fail('An export over the size limit must be refused');
        } catch (ServiceException $e) {
            self::assertSame(400, $e->getCode());
            self::assertSame('bad_request', $e->getMessage());
            self::assertSame('A bundle holds at most 8 bytes of files: export fewer assets at a time', $e->displayText());
        }

        self::assertSame($archivesBefore, $this->exportArchives(), 'No archive was started');

        // Within the limit the same two assets export, and the archive can be imported again.
        $path = $this->bundleService(maxTotalBytes: 10)->exportToZipFile([$first, $second]);
        $this->tempFiles[] = $path;
        self::assertFileExists($path);
    }

    // -- helpers -------------------------------------------------------------

    private function bundleService(
        int $maxAssets = AssetExportImportService::MAX_ASSETS,
        int $maxFileBytes = AssetExportImportService::MAX_FILE_BYTES,
        int $maxTotalBytes = AssetExportImportService::MAX_TOTAL_BYTES,
    ): AssetExportImportService {
        return new AssetExportImportService(
            $this->assets,
            $this->adminAssets,
            $this->service(AssetAccessService::class),
            $this->storage,
            $this->service(AssetTexts::class),
            $this->service(LanguageRepository::class),
            $this->service(BundleReferences::class),
            $this->service(SystemInstanceService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
            $maxAssets,
            $maxFileBytes,
            $maxTotalBytes,
        );
    }

    private function newUuid(): string
    {
        return $this->storage->generateUuid();
    }

    private function createAsset(string $bytes, string $name): int
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_asset');
        file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;

        $created = $this->adminAssets->createAsset(new UploadedFile($path, $name . '.txt', null, null, true), ['name' => $name]);

        return $this->asInt($created['id']);
    }

    /**
     * A 3.0 bundle with one entry per uuid (in the order given) holding these bytes.
     *
     * @param array<string, string> $files uuid => bytes
     */
    private function bundle(array $files): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_bundle');
        $this->tempFiles[] = $path;

        // On Windows a scanner may hold the new file for a moment and the library cannot rename its temporary file over
        // it ("Permission denied"): the archive is built again a few times before the test fails.
        for ($attempt = 1; ; $attempt++) {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
            $entries = [];
            foreach ($files as $uuid => $bytes) {
                $zip->addFromString('files/' . $uuid, $bytes);
                $entries[] = [
                    'uuid' => $uuid,
                    'name' => 'qa-limit-' . substr($uuid, 0, 8),
                    'texts' => [],
                    'mime_type' => 'text/plain',
                    'extension' => 'txt',
                    'asset_type' => 'Asset',
                    'groups' => [],
                    'bundle_path' => 'files/' . $uuid,
                ];
            }
            $zip->addFromString('manifest.json', (string) json_encode(BundleEnvelope::wrap(BundleEnvelope::FORMAT_ASSET, '0.0.0', new \DateTimeImmutable('now', new \DateTimeZone('UTC')), ['assets' => $entries])));
            if ($zip->close()) {
                return $path;
            }
            self::assertLessThan(5, $attempt, 'ZipArchive::close() failed: ' . $zip->getStatusString() . ' (' . $path . ')');
            usleep(100_000 * $attempt);
        }
    }

    /** A copy: an uploaded file in test mode is moved by the import. */
    private function upload(string $zipPath): UploadedFile
    {
        $copy = (string) tempnam(sys_get_temp_dir(), 'qa_bundle_copy');
        copy($zipPath, $copy);
        $this->tempFiles[] = $copy;

        return new UploadedFile($copy, 'qa-bundle.zip', 'application/zip', null, true);
    }

    /**
     * @return list<string>
     */
    private function exportArchives(): array
    {
        $archives = glob(sys_get_temp_dir() . '/asset-export-*.zip') ?: [];
        sort($archives);

        return $archives;
    }
}

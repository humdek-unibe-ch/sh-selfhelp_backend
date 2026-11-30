<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS;

use App\Exception\ServiceException;
use App\Service\CMS\FormFileUploadService;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * P0 security coverage for {@see FormFileUploadService} — the accept path plus
 * every documented reject path (extension, MIME/extension mismatch, oversize,
 * path-traversal filename) and the cleanup helpers.
 *
 * Files are written under a dedicated `qa` user/section subtree of
 * the test storage root (`var/test/form-files/`) and removed in tearDown, so the test never leaks
 * real uploaded files (plan "no real file storage").
 */
final class FormFileUploadServiceTest extends QaKernelTestCase
{
    private const QA_USER_ID = 999_001;
    private const QA_SECTION_ID = 888_001;
    private const FIELD = 'qa_file';

    private FormFileUploadService $service;
    private string $formFilesRoot;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = $this->service(FormFileUploadService::class);
        $formFiles = self::getContainer()->get(\App\Service\CMS\FormFileUploadService::class);
        self::assertInstanceOf(\App\Service\CMS\FormFileUploadService::class, $formFiles);
        $this->formFilesRoot = $formFiles->storageRoot();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->removeDir(sprintf('%s/user_%d', $this->formFilesRoot, self::QA_USER_ID));

        parent::tearDown();
    }

    /**
     * F425: a fresh test database reuses section ids, so each test database (TEST_TOKEN) keeps its uploads in its
     * own folder; a shared folder showed another run's files under the same section.
     */
    public function testEachTestDatabaseStoresItsUploadsInItsOwnFolder(): void
    {
        $token = getenv('TEST_TOKEN');
        $expected = 'form-files' . (is_string($token) ? $token : '');

        self::assertSame($expected, basename(str_replace('\\', '/', $this->formFilesRoot)));
        self::assertStringContainsString('/var/test/', str_replace('\\', '/', $this->formFilesRoot));
    }

    public function testValidTextFileIsStoredThenDeleted(): void
    {
        $file = $this->makeUpload('qa_notes.txt', "qa text content\n");

        $processed = $this->service->processUploadedFiles([self::FIELD => $file], self::QA_USER_ID, self::QA_SECTION_ID);

        self::assertArrayHasKey(self::FIELD, $processed);
        $relativePath = $processed[self::FIELD];
        self::assertIsString($relativePath);
        self::assertStringContainsString('uploads/form-files/user_' . self::QA_USER_ID, $relativePath);
        self::assertStringNotContainsString('..', $relativePath, 'Stored path must not contain traversal segments.');

        // Public side effect: the file exists on disk.
        $full = $this->storedFile($relativePath);
        self::assertFileExists($full);

        // Cleanup helper actually removes it.
        $this->service->deleteFiles([self::FIELD => $relativePath]);
        self::assertFileDoesNotExist($full);
    }

    public function testDisallowedExtensionIsRejected(): void
    {
        $file = $this->makeUpload('qa_evil.exe', 'MZ binary-ish');

        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_BAD_REQUEST);
        $this->service->processUploadedFiles([self::FIELD => $file], self::QA_USER_ID, self::QA_SECTION_ID);
    }

    public function testMimeExtensionMismatchIsRejected(): void
    {
        // Plain text content but a .png extension -> content/extension mismatch.
        $file = $this->makeUpload('qa_fake_image.png', "this is not really a png\n");

        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_BAD_REQUEST);
        $this->service->processUploadedFiles([self::FIELD => $file], self::QA_USER_ID, self::QA_SECTION_ID);
    }

    public function testOversizedFileIsRejected(): void
    {
        // 11 MB sparse file exceeds the 10 MB per-file limit.
        $path = $this->tempPath('qa_big.txt');
        $handle = fopen($path, 'w');
        self::assertIsResource($handle);
        fseek($handle, 11 * 1024 * 1024 - 1);
        fwrite($handle, "\0");
        fclose($handle);
        $file = new UploadedFile($path, 'qa_big.txt', null, null, true);

        $this->expectException(ServiceException::class);
        $this->expectExceptionCode(Response::HTTP_BAD_REQUEST);
        $this->service->processUploadedFiles([self::FIELD => $file], self::QA_USER_ID, self::QA_SECTION_ID);
    }

    public function testPathTraversalFilenameIsNeutralised(): void
    {
        $file = $this->makeUpload('../../../../etc/passwd.txt', "qa traversal attempt\n");

        $processed = $this->service->processUploadedFiles([self::FIELD => $file], self::QA_USER_ID, self::QA_SECTION_ID);

        $relativePath = $processed[self::FIELD] ?? '';
        self::assertIsString($relativePath);
        self::assertStringNotContainsString('..', $relativePath, 'Traversal must be stripped from the stored path.');
        self::assertStringNotContainsString('etc/passwd', $relativePath);
        // The file must land inside the sanitized field directory only.
        self::assertStringContainsString('user_' . self::QA_USER_ID . '/section_' . self::QA_SECTION_ID, $relativePath);
        self::assertFileExists($this->storedFile($relativePath));
    }

    public function testFieldNameAloneNeverMakesAFileField(): void
    {
        // No file-input section backs these names, so "file" in the name is irrelevant
        // (D3). The style-based positive path is covered by FormFileFieldSubmitTest.
        self::assertFalse($this->service->isFileInputField('qa_file', (string) self::QA_SECTION_ID));
        self::assertFalse($this->service->isFileInputField('profile_FILE_upload', (string) self::QA_SECTION_ID));
        self::assertFalse($this->service->isFileInputField('qa_answer', (string) self::QA_SECTION_ID));
    }

    // -- helpers ------------------------------------------------------------

    /** Files live outside the document root; the stored value is a logical key. */
    private function storedFile(string $relativePath): string
    {
        return $this->formFilesRoot . '/' . substr($relativePath, strlen('uploads/form-files/'));
    }

    private function makeUpload(string $originalName, string $contents): UploadedFile
    {
        $path = $this->tempPath('src_' . bin2hex(random_bytes(4)));
        file_put_contents($path, $contents);

        return new UploadedFile($path, $originalName, null, null, true);
    }

    private function tempPath(string $suffix): string
    {
        $path = sys_get_temp_dir() . '/qa_upload_' . bin2hex(random_bytes(4)) . '_' . basename($suffix);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}

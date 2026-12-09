<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Http;

use App\Http\FileResponse;
use App\Service\CMS\DeliveredFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A service decides which stored file goes out and how (a `DeliveredFile`); the controller draws it with
 * `FileResponse`, which carries the same hardening headers for every file of a person's data.
 */
final class FileResponseTest extends TestCase
{
    private string $path = '';

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/qa-file-response-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($this->path, 'qa-file-bytes');
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testAnAttachmentIsDownloadedUnderItsNameWithTheHardeningHeaders(): void
    {
        $response = FileResponse::of(
            new DeliveredFile($this->path, 'Report 1.txt', 'text/plain', DeliveredFile::DISPOSITION_ATTACHMENT)
        );
        $response->prepare(Request::create('/'));

        self::assertSame($this->path, $response->getFile()->getPathname(), 'The bytes are the stored file.');
        self::assertStringStartsWith(
            'text/plain',
            (string) $response->headers->get('Content-Type'),
            'The type comes from the file itself.'
        );
        $disposition = (string) $response->headers->get('Content-Disposition');
        self::assertStringStartsWith('attachment;', $disposition);
        self::assertStringContainsString('filename="Report 1.txt"', $disposition);
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame(
            "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox",
            $response->headers->get('Content-Security-Policy')
        );
    }

    public function testAnInlineFileIsShownInTheBrowserWithTheSameHardening(): void
    {
        $response = FileResponse::of(
            new DeliveredFile($this->path, 'picture.txt', 'text/plain', DeliveredFile::DISPOSITION_INLINE)
        );
        $response->prepare(Request::create('/'));

        self::assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('filename=picture.txt', (string) $response->headers->get('Content-Disposition'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }
}

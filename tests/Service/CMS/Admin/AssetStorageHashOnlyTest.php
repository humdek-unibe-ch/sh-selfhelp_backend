<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Admin;

use App\Entity\Asset;
use App\Service\CMS\Admin\AssetStorageService;
use App\Tests\Support\QaKernelTestCase;

/**
 * An asset's bytes are the file named after their SHA-256 (P2-A9). The storage folder has no other place to read a file
 * from: a file named after an asset's uuid is not served, attached, exported or restored, whether the row records a hash
 * or not.
 */
final class AssetStorageHashOnlyTest extends QaKernelTestCase
{
    private const BYTES = 'bytes in the file named after the uuid';

    private AssetStorageService $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = $this->service(AssetStorageService::class);
        if (!is_dir($this->storage->storageRoot())) {
            mkdir($this->storage->storageRoot(), 0755, true);
        }
    }

    public function testAFileNamedAfterTheUuidIsNeverAnAssetsBytes(): void
    {
        $uuid = $this->storage->generateUuid();
        $uuidNamed = $this->storage->storageRoot() . '/' . $uuid;
        file_put_contents($uuidNamed, self::BYTES);

        try {
            $withoutHash = (new Asset(new \DateTimeImmutable('now')))->setUuid($uuid);
            self::assertNull($this->storage->resolveAsset($withoutHash), 'A row without a hash has no bytes.');

            $withHash = (new Asset(new \DateTimeImmutable('now')))->setUuid($uuid)->setContentHash(hash('sha256', self::BYTES));
            self::assertNull($this->storage->resolveAsset($withHash), 'The row names its bytes by the hash; the uuid-named file is not them.');
            self::assertNull($this->storage->resolveForDelivery(hash('sha256', self::BYTES)));
        } finally {
            @unlink($uuidNamed);
        }
    }

    public function testTheFileNamedAfterTheHashIsTheBytes(): void
    {
        $bytes = 'bytes of a hash named file ' . bin2hex(random_bytes(4));
        $hash = hash('sha256', $bytes);
        $path = $this->storage->contentPath($hash);
        file_put_contents($path, $bytes);

        try {
            $asset = (new Asset(new \DateTimeImmutable('now')))->setUuid($this->storage->generateUuid())->setContentHash($hash);
            $resolved = $this->storage->resolveAsset($asset);

            self::assertNotNull($resolved);
            self::assertSame($bytes, file_get_contents($resolved));
            self::assertNull($this->storage->resolveForDelivery(null));
            self::assertNull($this->storage->resolveForDelivery('not-a-hash'));
        } finally {
            @unlink($path);
        }
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\Asset;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Single source of truth for where asset bytes live on disk and how they are
 * addressed over HTTP.
 *
 * Every file is stored once under the SHA-256 of its bytes,
 * `<storage dir>/<sha256>` (`var/assets/` by default, parameter
 * `selfhelp.asset_storage_dir`), OUTSIDE the document root, so the web server
 * cannot serve it directly. A file is never changed or removed once it is
 * there: replacing an asset's file stores the new bytes under their own hash and
 * the row points at it, so the bytes of every earlier version stay (F285) and a
 * killed process leaves nothing half done (F97). Assets stored before this
 * layout have their bytes under `<storage dir>/<uuid>`; they are read from
 * there until the file is replaced, when the old bytes get their hash name.
 *
 * Delivery goes through {@see \App\Controller\Api\V1\AssetController}, which
 * applies {@see AssetAccessService} on every request.
 */
class AssetStorageService
{
    /** URL prefix served by the ACL-enforcing delivery route. */
    public const URL_PREFIX = '/cms-api/v1/assets/';

    /** Frontend BFF prefix that proxies to {@see URL_PREFIX}. */
    private const BFF_PREFIX = '/api/assets/';

    /** Any uuid version. */
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** The hash a file is stored under: SHA-256, lower-case hex. */
    private const HASH_PATTERN = '/^[0-9a-f]{64}$/';

    /** Longest asset name kept in a download name, in characters. */
    private const DOWNLOAD_NAME_LENGTH = 100;

    /** A staged upload older than this (seconds) was left by a process that died; the next upload removes it. */
    private const STALE_TEMP_SECONDS = 3600;

    public function __construct(
        private readonly string $storageDir,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Absolute path to the storage root (no trailing slash).
     */
    public function storageRoot(): string
    {
        return rtrim($this->storageDir, '/\\');
    }

    /**
     * Absolute location on disk of the bytes an asset had before the layout by
     * hash (`<storage dir>/<uuid>`). New bytes never go here.
     */
    public function absolutePath(string $uuid): string
    {
        return $this->storageRoot() . '/' . $uuid;
    }

    /**
     * Absolute location on disk of the bytes with this SHA-256.
     */
    public function contentPath(string $hash): string
    {
        return $this->storageRoot() . '/' . $hash;
    }

    /**
     * Move an upload next to its final place under a temporary name. Nothing
     * the delivery route can see changes yet: {@see store()} gives the bytes
     * their place with one atomic rename once the database side is ready.
     * Returns the staged file's absolute path.
     *
     * A staged file that a killed process left behind (a `.part` file older
     * than an hour) is removed here, so none survives for good (F97).
     */
    public function stage(UploadedFile $file, string $uuid): string
    {
        $root = $this->storageRoot();
        if (!is_dir($root)) {
            @mkdir($root, 0755, true);
        }
        $this->removeStaleTemporaryFiles($root);

        $name = '.' . $uuid . '.' . bin2hex(random_bytes(6)) . '.part';
        $file->move($root, $name);

        return $root . '/' . $name;
    }

    /**
     * Give the staged bytes their place: the file named after its SHA-256. The
     * rename is atomic, so a reader sees the whole file or none. When the same
     * bytes are stored already (another asset, an earlier version) the staged
     * copy is dropped and the stored one is used: a stored file never changes.
     *
     * @throws \RuntimeException when the file cannot be put in place
     */
    public function store(string $stagedPath, string $hash): void
    {
        if (!$this->isHash($hash)) {
            $this->discardStaged($stagedPath);
            throw new \RuntimeException('The hash of the asset file is not a SHA-256');
        }

        $target = $this->contentPath($hash);
        if (is_file($target)) {
            $this->discardStaged($stagedPath);

            return;
        }

        if (!@rename($stagedPath, $target)) {
            $this->discardStaged($stagedPath);

            throw new \RuntimeException('Unable to store the file of the asset');
        }
    }

    /**
     * Give bytes that sit under the old name (`<uuid>`) their hash name, as a hard link (a copy where the file
     * system has none), before a replace moves the asset to other bytes. The old bytes then stay reachable by the
     * hash of the version that holds them. Nothing happens for bytes that have their hash name already.
     */
    public function keepLegacyBytes(string $uuid, ?string $hash): void
    {
        if ($hash === null || !$this->isHash($hash)) {
            return;
        }
        $legacy = $this->absolutePath($uuid);
        $target = $this->contentPath($hash);
        if (is_file($target) || !is_file($legacy)) {
            return;
        }
        if (!@link($legacy, $target) && !@copy($legacy, $target)) {
            throw new \RuntimeException('Unable to keep the current file of the asset');
        }
    }

    /**
     * Drop a staged file that will not be used (the transaction failed).
     */
    public function discardStaged(?string $stagedPath): void
    {
        if ($stagedPath !== null && is_file($stagedPath)) {
            @unlink($stagedPath);
        }
    }

    /**
     * The canonical, ACL-enforced delivery URL of an asset.
     */
    public function publicUrl(string $uuid): string
    {
        return self::URL_PREFIX . $uuid;
    }

    /**
     * The file of an asset as it is now, inside the storage root; null when it is missing or unsafe.
     */
    public function resolveAsset(Asset $asset): ?string
    {
        return $this->resolveForDelivery($asset->getUuid(), $asset->getContentHash());
    }

    /**
     * Resolve bytes to an existing file inside the storage root, refusing anything that is not a uuid or escapes
     * the root (symlinks). The file named after the hash is the bytes; an asset stored before the layout by hash
     * has them under its uuid. Returns null when the file is missing or unsafe.
     */
    public function resolveForDelivery(string $uuid, ?string $contentHash = null): ?string
    {
        if ($contentHash !== null && $this->isHash($contentHash)) {
            $byHash = $this->safeFile($this->contentPath($contentHash));
            if ($byHash !== null) {
                return $byHash;
            }
        }

        if (!$this->isUuid($uuid)) {
            return null;
        }

        return $this->safeFile($this->absolutePath($uuid));
    }

    /**
     * The uuid of an asset reference stored in content — the delivery URL
     * (absolute or relative) or the frontend BFF URL.
     * Returns null for anything that is not an uploaded asset (external URLs,
     * data URLs, frontend static artwork).
     */
    public function uuidFromReference(string $reference): ?string
    {
        $reference = trim($reference);
        if ($reference === '' || str_starts_with($reference, 'data:')) {
            return null;
        }

        // Absolute URLs: keep only the path (the host is the backend or the BFF).
        if (preg_match('#^https?://#i', $reference) === 1) {
            $path = parse_url($reference, PHP_URL_PATH);
            if (!is_string($path)) {
                return null;
            }
            $reference = $path;
        }

        $reference = '/' . ltrim(strtok($reference, '?#') ?: '', '/');

        foreach ([self::URL_PREFIX, self::BFF_PREFIX] as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                $key = substr($reference, strlen($prefix));

                return $this->isUuid($key) ? $key : null;
            }
        }

        return null;
    }

    /**
     * The name a downloaded or attached file gets, `<name>-<uuid>.<extension>`
     * (see {@see fileName()}). The stored file itself is only the hash.
     */
    public function downloadName(Asset $asset): string
    {
        return self::fileName(
            $asset->getName(),
            $asset->getUuid(),
            $asset->getExtension() ?? AssetFileTypes::extensionForMimeType($asset->getMimeType())
        );
    }

    /**
     * `<name>-<uuid>.<extension>`: the asset's name with every character
     * outside letters, digits, space, `.`, `_` and `-` replaced by `_` and cut
     * to 100 characters, so it is safe in a header, a zip entry and a file
     * system; the uuid keeps two assets of one name apart. An asset without a
     * name is `<uuid>.<extension>`, and a missing extension is left out.
     */
    public static function fileName(?string $name, string $uuid, ?string $extension): string
    {
        $label = $name !== null && $name !== ''
            ? mb_substr(preg_replace('/[^\p{L}\p{N} ._-]/u', '_', $name) ?? '', 0, self::DOWNLOAD_NAME_LENGTH)
            : '';

        return ($label !== '' ? $label . '-' : '') . $uuid . ($extension !== null && $extension !== '' ? '.' . $extension : '');
    }

    /**
     * `$base` plus the extension of `$mimeType` (`photo` + image/png =
     * `photo.png`); names and stored files carry no extension of their own.
     */
    public static function withExtension(string $base, ?string $mimeType): string
    {
        $extension = AssetFileTypes::extensionForMimeType($mimeType);

        return $base . ($extension !== null ? '.' . $extension : '');
    }

    public function isUuid(string $value): bool
    {
        return preg_match(self::UUID_PATTERN, $value) === 1;
    }

    public function isHash(string $value): bool
    {
        return preg_match(self::HASH_PATTERN, $value) === 1;
    }

    /**
     * A random RFC 4122 version-4 uuid.
     */
    public function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /**
     * The real path of a stored file when it is a regular file inside the storage root; null otherwise.
     */
    private function safeFile(string $path): ?string
    {
        $real = realpath($path);
        $root = realpath($this->storageRoot());
        if ($real === false || $root === false || !is_file($real)
            || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $real;
    }

    /**
     * Remove staged uploads (`.<uuid>.<random>.part`) that a killed process left behind.
     */
    private function removeStaleTemporaryFiles(string $root): void
    {
        $limit = time() - self::STALE_TEMP_SECONDS;
        foreach (glob($root . '/.*.part') ?: [] as $path) {
            $modified = @filemtime($path);
            if (is_file($path) && $modified !== false && $modified < $limit && !@unlink($path)) {
                $this->logger->warning('A stale staged asset file could not be removed', ['path' => $path]);
            }
        }
    }
}

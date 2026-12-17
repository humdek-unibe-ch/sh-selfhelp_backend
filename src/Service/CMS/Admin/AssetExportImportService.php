<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\Asset;
use App\Entity\Group;
use App\Exception\ServiceException;
use App\Repository\AssetRepository;
use App\Repository\LanguageRepository;
use App\Service\CMS\AssetTexts;
use App\Service\Core\BaseService;
use App\Service\System\SystemInstanceService;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Export/import assets as a ZIP bundle (physical files + manifest.json), in the one envelope of every bundle
 * ({@see BundleEnvelope}, F510).
 *
 * Bundle 3.0 layout:
 *   manifest.json   – `{format: "tpfwb/asset-bundle", version: "3.0", exported_at, core_version, assets: [...]}`;
 *                     one entry per asset: uuid, display name, `texts` (`{"alt": {"<locale>": "<text>"}}`), mime type,
 *                     extension, `groups` (`@group:<name>` references), folder path, `bundle_path`
 *   files/<name>-<uuid>.<ext> – the physical asset bytes, named like a
 *                     download; the manifest's `bundle_path` names each one
 *
 * An entry's `folder_path` is the list of folder names from the top level down
 * (`["Courses", "Week 1"]`; empty or absent = top level). It is optional.
 *
 * Import never overwrites: an asset whose uuid already exists is left as it is and reported in `warnings` as
 * `already_present`, so a bundle can be re-imported safely. Import is all or nothing: every problem of the bundle is
 * found before anything is written and refuses the whole import (`400`, `errors: [{path, code, message}]`), a group
 * the install does not have included, because dropping it would publish a restricted asset. The write itself is one
 * transaction ({@see AdminAssetService::createAssets()}): a failure part way leaves no asset, grant, text, version or
 * folder behind, discards the staged file and clears the asset lists only after the commit. Stored bytes are never
 * removed (F97): the file of an entry written before the failure stays as an unreferenced file, and bytes that were
 * there before, a file shared with another asset included, are untouched. Folders are created by name where they do
 * not exist. Only `3.0` bundles are accepted (`400 bundle_version`).
 *
 * An uploaded bundle is untrusted. Import reads the archive entry by entry
 * and never extracts it as a whole, so files the manifest does not name are
 * never written; it counts the bytes it really reads rather than trusting the
 * sizes the archive declares; and it stops at the limits below. Export obeys
 * the same asset count and total size limits, so an export can always be
 * imported (the limits are constructor arguments only so tests can lower them).
 */
class AssetExportImportService extends BaseService
{
    private const MANIFEST_NAME = 'manifest.json';
    private const FILES_PREFIX = 'files/';

    /** The codes of the problems of an entry (`errors[].code`); a reference problem is {@see BundleEnvelope::CODE_REFERENCE}. */
    private const CODE_INVALID_BUNDLE_PATH = 'invalid_bundle_path';
    private const CODE_FILE_MISSING = 'file_missing';
    private const CODE_INVALID_UUID = 'invalid_uuid';
    private const CODE_DUPLICATE_UUID = 'duplicate_uuid';
    private const CODE_INVALID_FOLDER_PATH = 'invalid_folder_path';
    private const CODE_FILE_TOO_LARGE = 'file_too_large';
    private const CODE_BUNDLE_TOO_LARGE = 'bundle_too_large';
    private const CODE_INVALID_ASSET = 'invalid_asset';

    /** The codes of what is reported without refusing (`warnings[].code`). */
    public const CODE_ALREADY_PRESENT = 'already_present';
    private const CODE_UNKNOWN_LOCALE = 'unknown_locale';

    /** Most assets in one bundle (export and import). */
    public const MAX_ASSETS = 2000;
    /** Largest manifest.json read from a bundle, in bytes. */
    public const MAX_MANIFEST_BYTES = 8 * 1024 * 1024;
    /** Largest single file read from a bundle, in bytes. */
    public const MAX_FILE_BYTES = 512 * 1024 * 1024;
    /** Most file bytes in one bundle, in total (export and import). */
    public const MAX_TOTAL_BYTES = 4 * 1024 * 1024 * 1024;
    /** Deepest folder path an entry may carry: the deepest a folder may sit. */
    public const MAX_FOLDER_DEPTH = AdminAssetService::MAX_FOLDER_DEPTH;

    public function __construct(
        private readonly AssetRepository $assetRepository,
        private readonly AdminAssetService $adminAssetService,
        private readonly AssetAccessService $accessService,
        private readonly AssetStorageService $storage,
        private readonly AssetTexts $assetTexts,
        private readonly LanguageRepository $languageRepository,
        private readonly BundleReferences $references,
        private readonly SystemInstanceService $instance,
        private readonly ClockInterface $clock,
        private readonly int $maxAssets = self::MAX_ASSETS,
        private readonly int $maxFileBytes = self::MAX_FILE_BYTES,
        private readonly int $maxTotalBytes = self::MAX_TOTAL_BYTES,
    ) {
    }

    /**
     * Build a ZIP bundle for the given assets (or every readable asset when
     * `$assetIds` is empty). Returns the absolute path to a temporary ZIP file
     * the caller is responsible for streaming and deleting.
     *
     * @param list<int> $assetIds
     */
    public function exportToZipFile(array $assetIds): string
    {
        $assets = $this->assetRepository->findForExport($assetIds, $this->accessService->manageableAssetIdsOrNull());
        if ($assets === []) {
            $this->throwNotFound('No assets found for export');
        }
        if (count($assets) > $this->maxAssets) {
            $this->throwBadRequest(sprintf(
                'A bundle holds at most %d assets (%d selected): export fewer assets at a time',
                $this->maxAssets,
                count($assets)
            ));
        }

        // Which files go in, and how many bytes they are, is known before the
        // archive is started: a selection too big to import again is refused
        // here, not after minutes of compressing it to a temporary file.
        $sources = [];
        $totalBytes = 0;
        foreach ($assets as $asset) {
            $sourcePath = $this->storage->resolveAsset($asset);
            if ($sourcePath === null) {
                // Skip DB rows whose physical file is missing rather than failing
                // the whole export; the manifest only lists files actually bundled.
                continue;
            }

            $totalBytes += (int) filesize($sourcePath);
            if ($totalBytes > $this->maxTotalBytes) {
                $this->throwBadRequest(sprintf(
                    'A bundle holds at most %s of files: export fewer assets at a time',
                    $this->humanBytes($this->maxTotalBytes)
                ));
            }
            $sources[] = [$asset, $sourcePath];
        }
        if ($sources === []) {
            $this->throwNotFound('No asset files available for export');
        }

        $zip = new \ZipArchive();
        $zipPath = $this->createTempFilePath('asset-export-', '.zip');

        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            $this->throwServerError('Unable to create export archive');
        }

        $manifestEntries = [];
        foreach ($sources as [$asset, $sourcePath]) {
            // The same name a download gets, `<name>-<uuid>.<extension>`, so an
            // unpacked bundle opens in the right program. The manifest names
            // it in `bundle_path`; the importer reads by that, never by guess.
            $entryPath = self::FILES_PREFIX . $this->storage->downloadName($asset);
            $zip->addFile($sourcePath, $entryPath);

            $manifestEntries[] = [
                'uuid' => $asset->getUuid(),
                'name' => $asset->getName(),
                // The alt per locale (owner `asset` of the text store)
                'texts' => $this->altTexts((int) $asset->getId()),
                'mime_type' => $asset->getMimeType(),
                'extension' => $asset->getExtension() ?? AssetFileTypes::extensionForMimeType($asset->getMimeType()),
                'asset_type' => $asset->getAssetType()->getLookupValue(),
                // Groups travel as `@group:<name>` and folders as names, not ids: ids differ between instances.
                'groups' => array_values(array_filter(array_map(
                    static fn (Group $group): ?string => is_string($group->getName()) ? BundleReferences::to(BundleReferences::GROUP, $group->getName()) : null,
                    $asset->getGroups()->toArray()
                ), 'is_string')),
                'folder_path' => $this->folderPath($asset),
                'bundle_path' => $entryPath,
            ];
        }

        $manifest = BundleEnvelope::wrap(BundleEnvelope::FORMAT_ASSET, $this->instance->getCmsVersion(), \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')), ['assets' => $manifestEntries]);

        $zip->addFromString(
            self::MANIFEST_NAME,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );

        // The files are read when the archive is closed: one that vanished or
        // cannot be read since the check above makes the close fail.
        if (!$zip->close()) {
            @unlink($zipPath);
            $this->throwServerError('Unable to create export archive');
        }

        return $zipPath;
    }

    /**
     * Import an uploaded asset bundle ZIP, all or nothing: every entry is checked first, then all assets are created in
     * one transaction through the normal asset-create path.
     *
     * @return array{imported: int, warnings: list<array{path: string, code: string, message: string}>}
     * @throws ServiceException 400 `bundle_format`, `bundle_version`, `bundle_reference` or `bundle_invalid` (with
     *                          `errors` and `warnings`); 400 for an archive that is no bundle at all
     */
    public function importFromZip(UploadedFile $file): array
    {
        if (!$file->isValid()) {
            $this->throwBadRequest('File upload failed: ' . $file->getErrorMessage());
        }

        $zip = new \ZipArchive();
        if ($zip->open($file->getPathname(), \ZipArchive::RDONLY) !== true) {
            $this->throwBadRequest('Uploaded file is not a valid ZIP archive');
        }

        $workDir = null;
        try {
            // The manifest and one file per asset: more entries than that is
            // not a bundle this system made, whatever the manifest says.
            if ($zip->numFiles > $this->maxAssets + 1) {
                $this->throwBadRequest(sprintf('A bundle holds at most %d assets', $this->maxAssets));
            }

            $manifest = $this->readManifest($zip);
            $entries = $this->asArray($manifest['assets'] ?? null);
            if (count($entries) > $this->maxAssets) {
                $this->throwBadRequest(sprintf('A bundle holds at most %d assets', $this->maxAssets));
            }

            $plan = $this->plan($zip, $entries);
            if ($plan['errors'] !== []) {
                throw BundleEnvelope::problemsRefusal($plan['errors'], $plan['warnings']);
            }

            $workDir = $this->createWorkDir();

            return ['imported' => $this->write($zip, $plan['entries'], $workDir), 'warnings' => $plan['warnings']];
        } finally {
            $zip->close();
            if ($workDir !== null) {
                $this->removeDir($workDir);
            }
        }
    }

    /**
     * Check every entry of the manifest without writing anything: collect each problem (the whole import is refused
     * when there is one) and each warning, and the entries that are to be created.
     *
     * @param array<mixed> $entries the manifest's asset entries
     * @return array{
     *     entries: list<array{path: string, bundle_path: string, file_name: string, data: array<string, mixed>, folder_path: list<string>}>,
     *     errors: list<array{path: string, code: string, message: string}>,
     *     warnings: list<array{path: string, code: string, message: string}>
     * }
     */
    private function plan(\ZipArchive $zip, array $entries): array
    {
        $planned = [];
        $errors = [];
        $warnings = [];
        $seen = [];
        $totalBytes = 0;
        $totalReported = false;

        foreach (array_values($entries) as $position => $rawEntry) {
            $path = 'assets[' . $position . ']';
            $entry = $this->asAssocArray($rawEntry);
            $bundlePath = $this->asString($entry['bundle_path'] ?? '');
            $uuid = $this->asString($entry['uuid'] ?? '');
            $failed = false;

            // The path is only ever used as the name of an entry to read, but
            // a manifest that points anywhere else than files/<name> is wrong.
            $stat = false;
            if (preg_match('#^' . preg_quote(self::FILES_PREFIX, '#') . '[^/\\\\\x00]+$#', $bundlePath) !== 1) {
                $errors[] = $this->problem($path, self::CODE_INVALID_BUNDLE_PATH, 'Invalid bundle path');
                $failed = true;
            } else {
                $stat = $zip->statName($bundlePath);
                if ($stat === false) {
                    $errors[] = $this->problem($path, self::CODE_FILE_MISSING, 'File missing from bundle');
                    $failed = true;
                }
            }

            if (!$this->storage->isUuid($uuid)) {
                $errors[] = $this->problem($path, self::CODE_INVALID_UUID, 'Invalid asset uuid');
                continue;
            }
            if (isset($seen[$uuid])) {
                $errors[] = $this->problem($path, self::CODE_DUPLICATE_UUID, sprintf('Asset %s is in the bundle twice', $uuid));
                continue;
            }
            $seen[$uuid] = true;

            if ($this->references->assetOf(BundleReferences::to(BundleReferences::ASSET, $uuid)) !== null) {
                // Kept as it is, never overwritten: a marked-deleted asset keeps its uuid too, restoring is the way back.
                $warnings[] = $this->problem($path, self::CODE_ALREADY_PRESENT, sprintf('Asset %s exists on this install and was left as it is', $uuid));
                continue;
            }

            $data = ['uuid' => $uuid, 'name' => $entry['name'] ?? null, 'translations' => $this->altTranslations($entry['texts'] ?? null, $path, $warnings)];
            if (array_key_exists('groups', $entry)) {
                $groupIds = [];
                foreach ($this->asArray($entry['groups']) as $token) {
                    // An asset naming a group this instance does not have is NOT imported: dropping the group would
                    // silently publish a restricted asset (no groups = public).
                    $group = $this->references->groupOf($token);
                    if ($group === null) {
                        $errors[] = $this->problem($path, BundleEnvelope::CODE_REFERENCE, sprintf(
                            BundleReferences::nameOf(BundleReferences::GROUP, $token) === null
                                ? '%s is not a group reference (write @group:<name>)'
                                : '%s is not a group of this install',
                            is_string($token) ? $token : (string) json_encode($token)
                        ));
                        $failed = true;
                        continue;
                    }
                    $groupIds[] = (int) $group->getId();
                }
                $data['group_ids'] = array_values(array_unique($groupIds));
            }

            $folderPath = $this->folderPathOf($entry);
            if ($folderPath === null) {
                $errors[] = $this->problem($path, self::CODE_INVALID_FOLDER_PATH, 'Invalid folder path');
                $failed = true;
            }

            if ($stat !== false) {
                if ($stat['size'] > $this->maxFileBytes) {
                    $errors[] = $this->problem($path, self::CODE_FILE_TOO_LARGE, $this->fileTooLarge());
                    $failed = true;
                } elseif ($totalBytes + $stat['size'] > $this->maxTotalBytes) {
                    if (!$totalReported) {
                        $errors[] = $this->problem($path, self::CODE_BUNDLE_TOO_LARGE, sprintf('Bundle exceeds the %s it may hold in total', $this->humanBytes($this->maxTotalBytes)));
                        $totalReported = true;
                    }
                    $failed = true;
                } else {
                    $totalBytes += $stat['size'];
                }
            }

            if (!$failed && $folderPath !== null) {
                // Stored files have no extension; the entry's `extension` (else
                // the one of its mime type, for bundles made before it existed)
                // gives the client name the extension createAsset validates.
                $planned[] = [
                    'path' => $path,
                    'bundle_path' => $bundlePath,
                    'file_name' => $uuid . self::extensionSuffix($entry),
                    'data' => $data,
                    'folder_path' => $folderPath,
                ];
            }
        }

        return ['entries' => $planned, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Create the planned assets in one transaction, extracting one file at a time.
     *
     * @param list<array{path: string, bundle_path: string, file_name: string, data: array<string, mixed>, folder_path: list<string>}> $planned
     * @return int the number of assets created
     */
    private function write(\ZipArchive $zip, array $planned, string $workDir): int
    {
        $current = '';
        $totalBytes = 0;
        $items = (function () use ($zip, $planned, $workDir, &$current, &$totalBytes): \Generator {
            foreach ($planned as $position => $entry) {
                $current = $entry['path'];
                $sourcePath = $this->extractEntry($zip, $entry['bundle_path'], $workDir . '/' . $position);
                $totalBytes += (int) filesize($sourcePath);
                if ($totalBytes > $this->maxTotalBytes) {
                    throw ServiceException::withText('bundle_too_large', sprintf('Bundle exceeds the %s it may hold in total', $this->humanBytes($this->maxTotalBytes)));
                }

                // Wrap the extracted file as an UploadedFile in test-mode (4th arg true) so ::createAsset moves it
                // without an is_uploaded_file check. The client name carries the extension for validation.
                yield [
                    'file' => new UploadedFile($sourcePath, $entry['file_name'], null, null, true),
                    'data' => $entry['data'],
                    'folder_path' => $entry['folder_path'],
                ];
            }
        })();

        try {
            return $this->adminAssetService->createAssets($items);
        } catch (ServiceException $e) {
            // The entry that was being written is refused: nothing of the others stays.
            throw BundleEnvelope::problemsRefusal([$this->problem($current, self::CODE_INVALID_ASSET, $e->displayText())]);
        }
    }

    /**
     * @return array{path: string, code: string, message: string}
     */
    private function problem(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }

    /**
     * `.<extension>` for a manifest entry: its `extension` when it is a plain
     * extension, else the one of its `mime_type`, else nothing (createAsset
     * then refuses the file as an unknown type).
     *
     * @param array<string, mixed> $entry
     */
    private static function extensionSuffix(array $entry): string
    {
        $extension = $entry['extension'] ?? null;
        if (is_string($extension) && preg_match('/^[A-Za-z0-9]{1,20}$/', $extension) === 1) {
            return '.' . $extension;
        }

        $mimeType = $entry['mime_type'] ?? null;
        $fromMime = AssetFileTypes::extensionForMimeType(is_string($mimeType) ? $mimeType : null);

        return $fromMime !== null ? '.' . $fromMime : '';
    }

    /**
     * Copy ONE entry of the archive to `$targetPath`, reading at most
     * the largest file a bundle may hold: the sizes an archive declares can be
     * false, so the bytes are counted as they are read.
     *
     * @return string the path written
     */
    private function extractEntry(\ZipArchive $zip, string $entryName, string $targetPath): string
    {
        $source = $zip->getStream($entryName);
        $target = fopen($targetPath, 'wb');
        if ($source === false || $target === false) {
            if (is_resource($source)) {
                fclose($source);
            }
            if (is_resource($target)) {
                fclose($target);
            }
            $this->throwBadRequest('Unable to read the file from the bundle');
        }

        $copied = stream_copy_to_stream($source, $target, $this->maxFileBytes + 1);
        fclose($source);
        fclose($target);

        if ($copied === false || $copied > $this->maxFileBytes) {
            @unlink($targetPath);
            $this->throwBadRequest($this->fileTooLarge());
        }

        return $targetPath;
    }

    private function fileTooLarge(): string
    {
        return sprintf('File is larger than the %s a bundle file may have', $this->humanBytes($this->maxFileBytes));
    }

    /**
     * A size for a message: whole GB, MB or KB when it is exactly that, bytes otherwise.
     */
    private function humanBytes(int $bytes): string
    {
        foreach ([['GB', 1073741824], ['MB', 1048576], ['KB', 1024]] as [$unit, $size]) {
            if ($bytes >= $size && $bytes % $size === 0) {
                return intdiv($bytes, $size) . ' ' . $unit;
            }
        }

        return $bytes . ' bytes';
    }

    /**
     * The folder path an entry carries: `[]` for the top level (absent or
     * empty), the names from the top down, or null when it is not a list of
     * 1 to {@see MAX_FOLDER_DEPTH} non-empty names.
     *
     * @param array<string, mixed> $entry
     * @return list<string>|null
     */
    private function folderPathOf(array $entry): ?array
    {
        if (!array_key_exists('folder_path', $entry) || $entry['folder_path'] === null) {
            return [];
        }
        if (!is_array($entry['folder_path']) || !array_is_list($entry['folder_path']) || count($entry['folder_path']) > self::MAX_FOLDER_DEPTH) {
            return null;
        }

        $names = [];
        foreach ($entry['folder_path'] as $name) {
            if (!is_string($name) || trim($name) === '') {
                return null;
            }
            $names[] = $name;
        }

        return $names;
    }

    /**
     * The names of the asset's folders from the top level down.
     *
     * @return list<string>
     */
    private function folderPath(Asset $asset): array
    {
        $names = [];
        $seen = [];
        for ($folder = $asset->getFolder(); $folder !== null && !isset($seen[spl_object_id($folder)]); $folder = $folder->getParent()) {
            $seen[spl_object_id($folder)] = true;
            array_unshift($names, $folder->getName());
        }

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(\ZipArchive $zip): array
    {
        $stat = $zip->statName(self::MANIFEST_NAME);
        if ($stat === false) {
            $this->throwBadRequest('Bundle is missing ' . self::MANIFEST_NAME);
        }
        if ($stat['size'] > self::MAX_MANIFEST_BYTES) {
            $this->throwBadRequest('Bundle ' . self::MANIFEST_NAME . ' is too large');
        }

        $stream = $zip->getStream(self::MANIFEST_NAME);
        if ($stream === false) {
            $this->throwBadRequest('Bundle is missing ' . self::MANIFEST_NAME);
        }
        $raw = stream_get_contents($stream, self::MAX_MANIFEST_BYTES + 1);
        fclose($stream);
        if ($raw === false || strlen($raw) > self::MAX_MANIFEST_BYTES) {
            $this->throwBadRequest('Bundle ' . self::MANIFEST_NAME . ' is too large');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->throwBadRequest('Bundle ' . self::MANIFEST_NAME . ' is not valid JSON');
        }

        // Another format or version is no bundle of ours: `400 bundle_format`, `400 bundle_version` (F510).
        BundleEnvelope::assertImportable($decoded, BundleEnvelope::FORMAT_ASSET);

        return $this->asAssocArray($decoded);
    }

    /**
     * A private directory for the one file being imported at a time.
     */
    private function createWorkDir(): string
    {
        $dir = $this->createTempFilePath('asset-import-', '');
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            $this->throwServerError('Unable to create import work directory');
        }

        return $dir;
    }

    private function createTempFilePath(string $prefix, string $suffix): string
    {
        return sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8)) . $suffix;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }

    private function throwServerError(string $message): never
    {
        throw ServiceException::withText('asset_bundle_failed', $message, Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    /**
     * The alt of an asset as a bundle carries it: `{"alt": {"<locale>": "<text>"}}`, or an empty map.
     *
     * @return array<string, array<string, string>>
     */
    private function altTexts(int $assetId): array
    {
        $byLocale = [];
        foreach ($this->assetTexts->rows([$assetId])[$assetId] ?? [] as $row) {
            if ($row['locale'] !== '') {
                $byLocale[$row['locale']] = $row['alt'];
            }
        }

        return $byLocale === [] ? [] : [AssetTexts::ALT => $byLocale];
    }

    /**
     * The `texts` of a bundle entry as the `translations` list of an asset write. A locale this install does not have
     * is left out and reported in `$warnings`.
     *
     * @param list<array{path: string, code: string, message: string}> $warnings
     * @return list<array{language_id: int, alt: string}>
     */
    private function altTranslations(mixed $texts, string $path, array &$warnings): array
    {
        $byLocale = is_array($texts) && is_array($texts[AssetTexts::ALT] ?? null) ? $texts[AssetTexts::ALT] : [];
        $idByLocale = [];
        foreach ($this->languageRepository->findLiveLanguages() as $language) {
            $idByLocale[(string) $language->getLocale()] = (int) $language->getId();
        }
        $translations = [];
        foreach ($byLocale as $locale => $alt) {
            if (!is_string($alt)) {
                continue;
            }
            if (!isset($idByLocale[(string) $locale])) {
                $warnings[] = $this->problem($path . '.texts.' . AssetTexts::ALT . '.' . $locale, self::CODE_UNKNOWN_LOCALE, sprintf('The locale "%s" is not installed; its text was skipped', $locale));
                continue;
            }
            $translations[] = ['language_id' => $idByLocale[(string) $locale], 'alt' => $alt];
        }

        return $translations;
    }
}

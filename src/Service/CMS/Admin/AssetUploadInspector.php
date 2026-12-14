<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\Asset;
use App\Entity\Lookup;
use App\Exception\ServiceException;
use App\Service\Core\LookupService;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks an uploaded asset file before anything is stored: the extension is allowed, the bytes fit it; records
 * extension, MIME type, size and SHA-256 on the asset; finds the asset type. No state, no database write.
 */
final class AssetUploadInspector
{
    public function __construct(
        private readonly LookupService $lookupService,
    ) {
    }

    /**
     * Refuse a file whose extension is not allowed or whose content does not
     * fit its extension (an executable, HTML or PHP file renamed to `.png`).
     * Nothing has been stored yet when this refuses.
     *
     * @return string The lower-cased file extension
     */
    public function validate(UploadedFile $file): string
    {
        if (!$file->isValid()) {
            throw ServiceException::withText('file_upload_failed', 'File upload failed: ' . $file->getErrorMessage(), Response::HTTP_BAD_REQUEST);
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if (!AssetFileTypes::isAllowed($extension)) {
            throw ServiceException::withText(
                'file_type_not_allowed',
                'File type not allowed. Allowed types: ' . implode(', ', AssetFileTypes::ALLOWED_EXTENSIONS),
                Response::HTTP_BAD_REQUEST
            );
        }
        if (!AssetFileTypes::contentMatches($extension, $file->getMimeType(), $file->getPathname())) {
            throw ServiceException::withText('file_content_mismatch', 'The file content does not match its extension', Response::HTTP_BAD_REQUEST);
        }

        return $extension;
    }

    /**
     * Record the upload's extension, MIME type, size and SHA-256 on the asset.
     * Read before the file is staged (moved), while the temp file still
     * exists. The MIME type is the canonical one of the extension, not what
     * the sniff said (a CSV is `text/csv`, however it sniffed).
     */
    public function recordFile(UploadedFile $file, Asset $asset, string $extension): void
    {
        $asset->setExtension($extension);
        $asset->setMimeType(AssetFileTypes::mimeTypeFor($extension, $file->getMimeType() ?? $file->getClientMimeType()));
        $size = $file->getSize();
        $asset->setSize($size === false ? null : $size);
        $hash = hash_file('sha256', $file->getPathname());
        if ($hash === false) {
            throw ServiceException::withText('file_unreadable', 'The uploaded file could not be read', Response::HTTP_BAD_REQUEST);
        }
        $asset->setContentHash($hash);
    }

    public function assetTypeFor(string $extension): Lookup
    {
        $assetType = $this->lookupService->findByTypeAndCode(
            LookupService::ASSET_TYPES,
            $extension === 'css' ? LookupService::ASSET_TYPES_CSS : LookupService::ASSET_TYPES_ASSET
        );
        if (!$assetType) {
            throw ServiceException::withText('asset_type_lookup_not_found', 'Asset type lookup not found', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $assetType;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS;

use Symfony\Component\Mime\MimeTypes;

/**
 * How an uploaded form file is handed to a browser: markup documents are only
 * downloaded, everything else is shown inline. The answer is a value
 * ({@see DeliveredFile}); the response that makes it private, not cached, not
 * sniffed and sandboxed is built by {@see \App\Http\FileResponse}. One place for
 * the core's form file route and for plugin files
 * ({@see \App\Plugin\Data\PluginRecordFilesInterface}).
 */
final class FormFileDelivery
{
    /**
     * Documents that are never shown inline, only downloaded. SVG stays inline
     * so it can be viewed: the sandbox CSP blocks its scripts.
     */
    public const DOWNLOAD_ONLY_MIME_TYPES = [
        'text/html',
        'application/xhtml+xml',
        'text/xml',
        'application/xml',
        'application/gpx+xml',
    ];

    /** The file inline, or as a download for markup, under the name it was uploaded with. */
    public static function of(string $absolutePath, string $name): DeliveredFile
    {
        // The guess a file response makes for its Content-Type (Symfony File::getMimeType()).
        $contentType = MimeTypes::getDefault()->guessMimeType($absolutePath);
        $downloadOnly = in_array($contentType, self::DOWNLOAD_ONLY_MIME_TYPES, true);

        return new DeliveredFile(
            $absolutePath,
            $name,
            $contentType,
            $downloadOnly ? DeliveredFile::DISPOSITION_ATTACHMENT : DeliveredFile::DISPOSITION_INLINE,
        );
    }
}

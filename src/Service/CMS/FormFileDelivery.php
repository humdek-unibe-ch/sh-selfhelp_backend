<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * How an uploaded form file is handed to a browser: markup documents are only
 * downloaded, everything else is shown inline, and every answer is private,
 * not cached, not sniffed and sandboxed. One place for the core's form file
 * route and for plugin files ({@see \App\Plugin\Data\PluginRecordFilesInterface}).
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
    public static function response(string $absolutePath, string $name): BinaryFileResponse
    {
        $response = new BinaryFileResponse($absolutePath);
        $downloadOnly = in_array($response->getFile()->getMimeType(), self::DOWNLOAD_ONLY_MIME_TYPES, true);
        $response->setContentDisposition(
            $downloadOnly ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $name,
        );

        return self::harden($response);
    }

    public static function harden(BinaryFileResponse $response): BinaryFileResponse
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");

        return $response;
    }
}

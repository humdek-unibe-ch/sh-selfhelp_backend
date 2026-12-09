<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Http;

use App\Service\CMS\DeliveredFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Draws a {@see DeliveredFile} a service decided on: the file under its name with the disposition the service
 * chose, answered private, not cached, not sniffed and sandboxed. The `Content-Type` is derived by the response
 * from the file itself. One place for the core's form file routes and for plugin files
 * ({@see \App\Plugin\Data\PluginRecordFilesInterface}), so every delivery of a stored file carries the same
 * headers.
 */
final class FileResponse
{
    private function __construct()
    {
    }

    /** The file as a hardened response, shown inline or downloaded as the delivery says. */
    public static function of(DeliveredFile $file): BinaryFileResponse
    {
        $response = new BinaryFileResponse($file->absolutePath);
        $response->setContentDisposition($file->disposition, $file->name);

        return self::harden($response);
    }

    /** Private, never stored, never sniffed, sandboxed: the headers of every file of a person's data. */
    public static function harden(BinaryFileResponse $response): BinaryFileResponse
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");

        return $response;
    }
}

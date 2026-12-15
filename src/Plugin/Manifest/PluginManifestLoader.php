<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Plugin\Manifest;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads `plugin.json` from disk, decodes it, and runs it through the
 * `PluginManifestValidator`. On success returns a `PluginManifest`
 * DTO; on failure throws with the aggregated validator errors.
 *
 * Two entry points are provided:
 *
 *   - `loadFromFile($path)` — reads from a file on disk.
 *   - `loadFromArray($data)` — used for tests and when the manifest
 *     was already decoded (e.g. fetched from a registry).
 */
final class PluginManifestLoader
{
    /** The `error` of a manifest that fails validation (422); `data.errors` lists the problems. */
    public const ERROR_INVALID = 'plugin_manifest_invalid';

    public function __construct(
        private readonly PluginManifestValidator $validator,
    ) {
    }

    /**
     * @throws ServiceException 422 plugin_manifest_invalid
     */
    public function loadFromFile(string $path): PluginManifest
    {
        if (!is_file($path)) {
            throw ServiceException::withText(
                self::ERROR_INVALID,
                'plugin.json not found.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['errors' => ['plugin.json not found.']],
            );
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException(sprintf('Failed to read plugin.json at "%s".', $path));
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw ServiceException::withText(
                self::ERROR_INVALID,
                'plugin.json is not a JSON object.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['errors' => ['plugin.json is not a JSON object.']],
            );
        }
        $assoc = [];
        foreach ($data as $key => $value) {
            $assoc[(string) $key] = $value;
        }
        return $this->loadFromArray($assoc);
    }

    /**
     * @param array<string,mixed> $data
     */
    public function loadFromArray(array $data): PluginManifest
    {
        $errors = $this->validator->validate($data);
        if ($errors !== []) {
            // A malformed manifest is always client-supplied (paste / url /
            // registry / uploaded archive), so this is an Unprocessable Content
            // (422) client error — not a server fault.
            throw ServiceException::withText(
                self::ERROR_INVALID,
                'plugin.json is invalid:' . PHP_EOL . '  - ' . implode(PHP_EOL . '  - ', $errors),
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['errors' => $errors],
            );
        }
        return new PluginManifest($data);
    }
}

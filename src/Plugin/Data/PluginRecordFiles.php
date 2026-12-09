<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Data;

use App\Exception\ServiceException;
use App\Http\FileResponse;
use App\Service\CMS\DataService;
use App\Service\CMS\FormFileDelivery;
use App\Service\CMS\FormFileUploadService;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * {@see PluginRecordFilesInterface} on the core's form files: the same storage,
 * checks and delivery as a form upload, limited to the plugin's own tables.
 */
final class PluginRecordFiles implements PluginRecordFilesInterface
{
    public function __construct(
        private readonly PluginOwnedTables $tables,
        private readonly DataService $dataService,
        private readonly FormFileUploadService $files,
    ) {
    }

    public function store(string $pluginId, string $tableName, int $recordId, string $fieldKey, UploadedFile $file): string
    {
        $this->tables->assertOwned($pluginId, $tableName);
        $table = $this->dataService->getDataTableByName($tableName);
        $row = $table !== null ? $this->dataService->findRecordInTable((int) $table->getId(), $recordId) : null;
        if ($table === null || $row === null) {
            throw new ServiceException('record_not_found', Response::HTTP_NOT_FOUND);
        }

        return $this->files->storeRecordFile($file, (int) $table->getId(), $recordId, $fieldKey, $row->getIdUsers());
    }

    public function belongsToRecord(string $pluginId, string $tableName, int $recordId, string $key): bool
    {
        $this->tables->assertOwned($pluginId, $tableName);
        $table = $this->dataService->getDataTableByName($tableName);

        return $table !== null && $this->files->isRecordFileKey($key, (int) $table->getId(), $recordId);
    }

    public function isFileKey(string $value): bool
    {
        return $this->files::keysIn($value) === [$value];
    }

    public function keysIn(?string $value): array
    {
        return $this->files::keysIn($value);
    }

    public function nameOf(string $key): string
    {
        return $this->files::nameOfKey($key);
    }

    public function download(string $pluginId, string $key): ?Response
    {
        $table = preg_match('#/table_(\d+)/record_\d+/#', $key, $match) === 1
            ? $this->dataService->getDataTableById((int) $match[1])
            : null;
        $tableName = $table?->getName();
        if ($tableName === null || !$this->isFileKey($key) || !$this->tables->owns($pluginId, $tableName)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a file of a table of plugin "%s".', $key, $pluginId));
        }

        $path = $this->files->resolveKey($key);

        return $path === null ? null : FileResponse::of(FormFileDelivery::of($path, $this->files::nameOfKey($key)));
    }
}

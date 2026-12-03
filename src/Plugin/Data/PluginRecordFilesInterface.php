<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Data;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uploaded files of records in a plugin's own data tables (contract C32). A
 * file is stored like a core form file of the record: the core checks type and
 * size, keeps it outside the document root, keeps it in the record's history,
 * and erases it with the record's data (cleaning a user, deleting the table).
 * A record cell names a file by its key; the plugin writes the key with
 * {@see \App\Plugin\Users\PluginRecordWriterInterface}.
 *
 * Who may upload or open a file is the plugin's decision (the page and section
 * it serves, the record's owner, a signed link); this door only refuses files
 * of tables the plugin does not own (`\InvalidArgumentException`, a programming
 * error).
 */
interface PluginRecordFilesInterface
{
    /**
     * Store an uploaded file for a field of an existing record and return its
     * key. The file sits with the record owner's files (a record without an owner:
     * with the visitors' files), so it goes when that user is cleaned.
     *
     * @throws ServiceException 404 `record_not_found` (no such record in the table), 400 when the core refuses the file
     *         (type, size, name)
     */
    public function store(string $pluginId, string $tableName, int $recordId, string $fieldKey, UploadedFile $file): string;

    /** Whether the key names a file stored with {@see store()} for this record (any of its fields). */
    public function belongsToRecord(string $pluginId, string $tableName, int $recordId, string $key): bool;

    /** Whether a value is a file key, without saying whose. */
    public function isFileKey(string $value): bool;

    /**
     * The file keys a cell value names: one key, or JSON holding keys at any depth.
     *
     * @return list<string>
     */
    public function keysIn(?string $value): array;

    /** The name the file was uploaded with. */
    public function nameOf(string $key): string;

    /**
     * The file as a browser response under the core's delivery rules (markup is
     * only downloaded; private, not cached, not sniffed, sandboxed), or null when
     * the file is gone. Call it only after deciding the caller may open the file.
     *
     * @throws \InvalidArgumentException when the key is not a file of one of the plugin's tables
     */
    public function download(string $pluginId, string $key): ?Response;
}

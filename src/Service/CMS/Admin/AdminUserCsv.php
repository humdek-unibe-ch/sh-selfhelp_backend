<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The CSV format of the user export and the user import: the columns, the rows written for a download (a cell a
 * spreadsheet would run as a formula is neutralised) and the rows read from an upload.
 */
class AdminUserCsv
{
    /** CSV header for the user export/import contract. */
    public const EXPORT_COLUMNS = ['id', 'email', 'name', 'user_name', 'status', 'blocked', 'groups', 'roles', 'last_login'];

    /** Required CSV header for user import. */
    public const IMPORT_COLUMNS = ['email', 'name', 'user_name', 'groups'];

    /**
     * Write the header and the rows of an export to an open stream (the controller opens and closes it).
     *
     * @param resource $out
     * @param list<array<string, string>> $rows
     */
    public function write($out, array $rows): void
    {
        $columns = self::EXPORT_COLUMNS;

        // PHP 8.4: pass $escape explicitly (its default changes to '' in 9.0);
        // '' yields RFC 4180-correct CSV with no backslash escaping.
        fputcsv($out, $columns, escape: '');

        foreach ($rows as $row) {
            fputcsv($out, array_map(static fn(string $c): string => self::csvSafe($row[$c] ?? ''), $columns), escape: '');
        }
    }

    /**
     * Parse an uploaded CSV into associative rows keyed by header.
     *
     * A missing required header fails the whole request: without it we cannot
     * tell which column is which, so importing would silently write garbage.
     *
     * @return list<array<string, string>>
     */
    public function parseUpload(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if ($extension !== 'csv') {
            throw ServiceException::withText('csv_only', 'Only .csv files are supported', Response::HTTP_BAD_REQUEST);
        }

        $handle = fopen($file->getPathname(), 'r');
        if ($handle === false) {
            throw ServiceException::withText('file_unreadable', 'Could not read the uploaded file', Response::HTTP_BAD_REQUEST);
        }

        try {
            $header = fgetcsv($handle, escape: '');
            if (!is_array($header)) {
                throw ServiceException::withText('csv_file_empty', 'The CSV file is empty', Response::HTTP_BAD_REQUEST);
            }

            // Strip a UTF-8 BOM so a spreadsheet-exported file's first header
            // does not silently fail the required-column check below.
            $header = array_map(
                static fn(mixed $c): string => strtolower(trim(ltrim((string) $c, "\xEF\xBB\xBF"))),
                $header
            );

            $missing = array_diff(self::IMPORT_COLUMNS, $header);
            if (!empty($missing)) {
                throw ServiceException::withText(
                    'missing_csv_column',
                    'Missing required CSV column(s): ' . implode(', ', $missing),
                    Response::HTTP_BAD_REQUEST
                );
            }

            $rows = [];
            while (($values = fgetcsv($handle, escape: '')) !== false) {
                // Skip blank trailing lines rather than reporting them as errors.
                // fgetcsv() yields [null] for an empty line.
                if ($values === [null] || $values === ['']) {
                    continue;
                }

                $row = [];
                foreach ($header as $i => $column) {
                    $row[$column] = trim((string) ($values[$i] ?? ''));
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Neutralise a CSV cell a spreadsheet would run as a formula (`=`, `+`,
     * `-`, `@`, tab, CR) by prefixing it with a quote.
     */
    private static function csvSafe(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }
}

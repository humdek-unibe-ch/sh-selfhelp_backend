<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

use App\Exception\ServiceException;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads a UTF-8 CSV of translation units (contract C12). Columns are matched by the header names of C11; extra
 * columns are ignored. The formula guard of the export is undone on `source` and `target`.
 *
 * @phpstan-type ParsedFile array{format: 'csv', source_locale: string, target_locale: string, lines: list<TranslationExchangeLine>}
 */
final class CsvTranslationReader
{
    public const ERROR_INVALID_FILE = 'invalid_translation_file';

    /**
     * @return ParsedFile
     * @throws ServiceException
     */
    public function read(string $content): array
    {
        if ($content === '') {
            throw self::bad('The CSV file is empty.');
        }
        // Drop a UTF-8 BOM when present.
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open a temporary stream for the CSV import.');
        }
        fwrite($handle, $content);
        rewind($handle);

        $header = fgetcsv($handle, escape: '');
        if ($header === false || $header === [null]) {
            fclose($handle);
            throw self::bad('The CSV file has no header row.');
        }
        $header = array_map(static fn (mixed $cell): string => is_string($cell) ? trim($cell) : '', $header);
        $index = [];
        foreach ($header as $i => $name) {
            if ($name !== '' && !isset($index[$name])) {
                $index[$name] = $i;
            }
        }
        foreach (['unit_id', 'source', 'target'] as $required) {
            if (!isset($index[$required])) {
                fclose($handle);
                throw self::bad('The CSV header must include the column "' . $required . '".');
            }
        }

        $lines = [];
        $sourceLocale = '';
        $targetLocale = '';
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $unitId = self::cell($row, $index, 'unit_id');
            if ($unitId === '') {
                continue;
            }
            $rowSourceLocale = self::cell($row, $index, 'source_locale');
            $rowTargetLocale = self::cell($row, $index, 'target_locale');
            if ($sourceLocale === '' && $rowSourceLocale !== '') {
                $sourceLocale = $rowSourceLocale;
            }
            if ($targetLocale === '' && $rowTargetLocale !== '') {
                $targetLocale = $rowTargetLocale;
            }
            $kind = self::cell($row, $index, 'kind');
            $parsed = TranslationUnitId::parse($unitId);
            if ($kind === '' || !TranslationKind::isKind($kind)) {
                $kind = $parsed !== null ? $parsed->kind : TranslationKind::PAGE;
            }
            $format = self::cell($row, $index, 'format');
            if (!in_array($format, [TranslationUnitRow::FORMAT_TEXT, TranslationUnitRow::FORMAT_MARKDOWN, TranslationUnitRow::FORMAT_HTML], true)) {
                $format = TranslationUnitRow::FORMAT_TEXT;
            }
            $fieldType = self::cell($row, $index, 'field_type');
            if ($fieldType === '') {
                $fieldType = 'text';
            }
            $sourceRaw = CsvFormulaGuard::undo(self::cell($row, $index, 'source'));
            $targetRaw = CsvFormulaGuard::undo(self::cell($row, $index, 'target'));
            $sourceHash = self::cell($row, $index, 'source_hash');
            $targetHash = self::cell($row, $index, 'target_hash');

            $lines[] = new TranslationExchangeLine(
                $unitId,
                $kind,
                self::cell($row, $index, 'item_label'),
                self::cell($row, $index, 'context'),
                $format,
                $sourceRaw === '' ? null : $sourceRaw,
                $targetRaw,
                $sourceHash,
                $targetHash,
                $fieldType,
            );
        }
        fclose($handle);

        if ($targetLocale === '') {
            throw self::bad('The CSV file must name a target_locale.');
        }
        if ($sourceLocale === '') {
            $sourceLocale = $targetLocale;
        }

        return [
            'format' => 'csv',
            'source_locale' => $sourceLocale,
            'target_locale' => $targetLocale,
            'lines' => $lines,
        ];
    }

    /**
     * @param list<string|null> $row
     * @param array<string, int> $index
     */
    private static function cell(array $row, array $index, string $name): string
    {
        if (!isset($index[$name])) {
            return '';
        }
        $value = $row[$index[$name]] ?? null;

        return $value ?? '';
    }

    private static function bad(string $message): ServiceException
    {
        return ServiceException::withText(self::ERROR_INVALID_FILE, $message, Response::HTTP_BAD_REQUEST, ['code' => self::ERROR_INVALID_FILE]);
    }
}

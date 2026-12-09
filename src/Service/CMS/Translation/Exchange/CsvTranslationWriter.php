<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

/**
 * Writes a UTF-8 CSV (with BOM) of translation units (contract C11). Header columns by name; source and target cells
 * carry K2 tokens (`{1}…{/1}`, variables as `{{…}}`). Formula guard still applies. RFC 4180 quoting through PHP's
 * `fputcsv` with an empty escape.
 */
final class CsvTranslationWriter
{
    /** @var list<string> */
    public const HEADER = [
        'unit_id',
        'kind',
        'item_label',
        'context',
        'format',
        'field_type',
        'source_locale',
        'target_locale',
        'source',
        'target',
        'source_hash',
        'target_hash',
    ];

    /**
     * @param list<TranslationExchangeLine> $lines
     */
    public function write(string $sourceLocale, string $targetLocale, array $lines): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open a temporary stream for the CSV export.');
        }
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::HEADER, escape: '');
        foreach ($lines as $line) {
            $protectTags = InlineMarkup::protectTags($line->format, $line->fieldType);
            $sourceHtml = $line->source ?? '';
            $targetHtml = $line->target;
            $table = InlineMarkup::buildTable($sourceHtml, $targetHtml);
            $sourceTokens = InlineMarkupCsv::toCsv(
                InlineMarkup::tokenize($sourceHtml, $targetHtml, $sourceHtml, $protectTags, $table),
                $protectTags,
            );
            $targetTokens = $targetHtml === null || $targetHtml === ''
                ? ''
                : InlineMarkupCsv::toCsv(
                    InlineMarkup::tokenize($sourceHtml, $targetHtml, $targetHtml, $protectTags, $table),
                    $protectTags,
                );
            fputcsv($handle, [
                $line->unitId,
                $line->kind,
                $line->itemLabel,
                $line->context,
                $line->format,
                $line->fieldType,
                $sourceLocale,
                $targetLocale,
                CsvFormulaGuard::protect($sourceTokens),
                CsvFormulaGuard::protect($targetTokens),
                $line->sourceHash,
                $line->targetHash,
            ], escape: '');
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content === false ? '' : $content;
    }
}

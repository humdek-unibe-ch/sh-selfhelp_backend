<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

use App\Exception\ServiceException;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\CMS\Translation\TranslationUnitRow;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds a translation file for one target language (contract C11): the units of the items the caller may read, in
 * XLIFF 1.2 or CSV, with no paging. More than {@see self::MAX_UNITS} texts is refused so the file stays usable.
 *
 * @phpstan-type ExportAnswer array{content: string, filename: string, content_type: string, language_id: int, format: string, count: int}
 */
final class TranslationExportService
{
    public const FORMAT_XLIFF = 'xliff';
    public const FORMAT_CSV = 'csv';

    public const MAX_UNITS = 50000;

    public const ERROR_TOO_MANY = 'too_many_units';

    public function __construct(
        private readonly TranslationReader $reader,
        private readonly TranslationResolver $resolver,
        private readonly XliffTranslationWriter $xliff,
        private readonly CsvTranslationWriter $csv,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return ExportAnswer
     * @throws ServiceException 400 `invalid_language`, 400 `too_many_units`
     */
    public function export(int $languageId, string $format, ?string $kind, string $status): array
    {
        $this->reader->assertTargetLanguage($languageId);
        if ($format !== self::FORMAT_XLIFF && $format !== self::FORMAT_CSV) {
            throw ServiceException::withText('format_must_xliff_csv', 'format must be xliff or csv', Response::HTTP_BAD_REQUEST);
        }
        if ($status !== TranslationReader::STATUS_MISSING && $status !== TranslationReader::STATUS_ALL) {
            throw ServiceException::withText('invalid_status', 'status must be missing or all', Response::HTTP_BAD_REQUEST);
        }

        $sourceLanguageId = $this->resolver->effectiveDefaultLanguageId();
        $matching = [];
        foreach ($this->reader->readableUnits($kind, $languageId) as $unit) {
            $target = $unit->shownIn($languageId);
            if ($status === TranslationReader::STATUS_MISSING && $target !== null) {
                continue;
            }
            $matching[] = $unit;
        }
        usort($matching, static fn (TranslationUnitRow $a, TranslationUnitRow $b): int => self::compare($a, $b));

        if (count($matching) > self::MAX_UNITS) {
            throw new ServiceException(
                self::ERROR_TOO_MANY,
                Response::HTTP_BAD_REQUEST,
                ['code' => self::ERROR_TOO_MANY, 'count' => count($matching), 'limit' => self::MAX_UNITS],
            );
        }

        $lines = [];
        foreach ($matching as $unit) {
            $entry = $this->reader->entryOf($unit, $sourceLanguageId, $languageId);
            $lines[] = new TranslationExchangeLine(
                $entry['unit_id'],
                $entry['kind'],
                $entry['item_label'],
                $entry['context'],
                $entry['format'],
                $entry['source'],
                $entry['target'],
                $entry['source_hash'],
                $entry['target_hash'],
                $entry['field_type'],
            );
        }

        $sourceLocale = $this->localeOf($sourceLanguageId);
        $targetLocale = $this->localeOf($languageId);
        $content = $format === self::FORMAT_XLIFF
            ? $this->xliff->write($sourceLocale, $targetLocale, $lines)
            : $this->csv->write($sourceLocale, $targetLocale, $lines);
        $extension = $format === self::FORMAT_XLIFF ? 'xlf' : 'csv';
        $stamp = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Ymd-Hi');
        $filename = 'translations-' . $sourceLocale . '-' . $targetLocale . '-' . $stamp . '.' . $extension;

        return [
            'content' => $content,
            'filename' => $filename,
            'content_type' => $format === self::FORMAT_XLIFF
                ? 'application/xliff+xml; charset=UTF-8'
                : 'text/csv; charset=UTF-8',
            'language_id' => $languageId,
            'format' => $format,
            'count' => count($lines),
        ];
    }

    private function localeOf(int $languageId): string
    {
        $locale = $this->entityManager->getConnection()->fetchOne(
            'SELECT locale FROM languages WHERE id = :id',
            ['id' => $languageId],
            ['id' => ParameterType::INTEGER],
        );

        return is_string($locale) && $locale !== '' ? $locale : (string) $languageId;
    }

    private static function compare(TranslationUnitRow $a, TranslationUnitRow $b): int
    {
        return strcmp($a->kind, $b->kind)
            ?: strcmp(mb_strtolower($a->itemLabel), mb_strtolower($b->itemLabel))
            ?: strcmp($a->itemLabel, $b->itemLabel)
            ?: strcmp($a->unitId, $b->unitId);
    }
}

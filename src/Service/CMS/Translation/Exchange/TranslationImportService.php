<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

use App\Exception\ServiceException;
use App\Service\CMS\Translation\ParsedUnitId;
use App\Service\CMS\Translation\TranslationAccess;
use App\Service\CMS\Translation\TranslationAdapters;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\CMS\Translation\TranslationSaveService;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Preview and apply of a translation file (contract C12). Both steps take the uploaded file again: nothing is stored.
 * Apply re-runs the preview logic, then writes every `new` and `changed` line and every accepted conflict through
 * {@see TranslationSaveService}, so the screen and the file write by the same code. One `transactions` row names the
 * file, the format, the language and the counts; it holds no texts.
 *
 * @phpstan-type PreviewLine array{unit_id: string, status: string, reason: string|null, item_label: string, context: string, current_target: string|null, new_target: string|null}
 * @phpstan-type PreviewAnswer array{language_id: int, format: string, counts: array{new: int, changed: int, unchanged: int, source_changed: int, target_changed: int, refused: int}, lines: list<PreviewLine>, lines_truncated: bool, actions_with_queued_jobs: list<array{action_id: int, name: string, queued: int}>}
 * @phpstan-type ApplyAnswer array{saved: int, unchanged: int, refused: int, results: list<array{unit_id: string, status: string, reason?: string}>, actions_with_queued_jobs: list<array{action_id: int, name: string, queued: int}>}
 */
final class TranslationImportService
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MAX_UNITS = 50000;

    public const MAX_PREVIEW_LINES = 2000;

    public const STATUS_NEW = 'new';
    public const STATUS_CHANGED = 'changed';
    public const STATUS_UNCHANGED = 'unchanged';
    public const STATUS_SOURCE_CHANGED = 'source_changed';
    public const STATUS_TARGET_CHANGED = 'target_changed';
    public const STATUS_REFUSED = 'refused';

    public function __construct(
        private readonly TranslationAccess $access,
        private readonly TranslationAdapters $adapters,
        private readonly TranslationReader $reader,
        private readonly TranslationResolver $resolver,
        private readonly TranslationSaveService $saver,
        private readonly XliffTranslationReader $xliff,
        private readonly CsvTranslationReader $csv,
        private readonly TransactionService $transactions,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param int|null $contextPageId the page the texts of sections are applied through (a page that shows the section
     *        and that the caller may update); null: the page each unit is written through in the editor
     * @return PreviewAnswer
     * @throws ServiceException
     */
    public function preview(UploadedFile $file, ?int $contextPageId = null): array
    {
        $parsed = $this->parseUpload($file);
        $judged = $this->judge($parsed['lines'], $parsed['language_id'], $parsed['format'], $contextPageId);

        return $this->previewAnswer($parsed['language_id'], $parsed['format'], $judged);
    }

    /**
     * @param list<string> $accept unit ids whose `source_changed` / `target_changed` line is applied anyway
     * @param int|null $contextPageId see {@see self::preview()}: the same context goes into the write of every section text
     * @return ApplyAnswer
     * @throws ServiceException
     */
    public function apply(UploadedFile $file, array $accept, ?string $queuedJobs, ?int $contextPageId = null): array
    {
        $parsed = $this->parseUpload($file);
        $judged = $this->judge($parsed['lines'], $parsed['language_id'], $parsed['format'], $contextPageId);
        $acceptSet = array_fill_keys($accept, true);

        /** @var list<array{unit_id: string, value: string, source_hash: string, seen_target_hash: string, expected_version: int|null, context_page_id: int|null}> $toSave */
        $toSave = [];
        /** @var list<array{unit_id: string, status: string, reason?: string}> $skipped */
        $skipped = [];
        foreach ($judged as $line) {
            $status = $line['status'];
            if ($status === self::STATUS_NEW || $status === self::STATUS_CHANGED) {
                $toSave[] = $this->saveEntry($line, $contextPageId);
                continue;
            }
            if (($status === self::STATUS_SOURCE_CHANGED || $status === self::STATUS_TARGET_CHANGED)
                && isset($acceptSet[$line['unit_id']])) {
                $toSave[] = $this->saveEntry($line, $contextPageId);
                continue;
            }
            if ($status === self::STATUS_UNCHANGED) {
                $skipped[] = ['unit_id' => $line['unit_id'], 'status' => TranslationRefusal::UNCHANGED];
                continue;
            }
            if ($status === self::STATUS_SOURCE_CHANGED || $status === self::STATUS_TARGET_CHANGED) {
                $skipped[] = ['unit_id' => $line['unit_id'], 'status' => TranslationRefusal::REFUSED, 'reason' => $status];
                continue;
            }
            $skipped[] = [
                'unit_id' => $line['unit_id'],
                'status' => TranslationRefusal::REFUSED,
                'reason' => $line['reason'] ?? TranslationRefusal::NOT_FOUND,
            ];
        }

        $saved = 0;
        $unchanged = 0;
        $refused = 0;
        $results = [];
        $withQueued = [];
        foreach (array_chunk($toSave, TranslationSaveService::MAX_ENTRIES) as $chunk) {
            $answer = $this->saver->save($parsed['language_id'], $queuedJobs, $chunk);
            $saved += $answer['saved'];
            $unchanged += $answer['unchanged'];
            $refused += $answer['refused'];
            foreach ($answer['results'] as $result) {
                $results[] = $result;
            }
            foreach ($answer['actions_with_queued_jobs'] as $action) {
                $withQueued[$action['action_id']] = $action;
            }
        }
        foreach ($skipped as $result) {
            $results[] = $result;
            match ($result['status']) {
                TranslationRefusal::UNCHANGED => ++$unchanged,
                default => ++$refused,
            };
        }
        ksort($withQueued);

        $this->transactions->logTransaction(
            LookupService::TRANSACTION_TYPES_UPDATE,
            LookupService::TRANSACTION_BY_BY_USER,
            null,
            null,
            false,
            sprintf(
                'Translation import apply: file=%s format=%s language_id=%d saved=%d unchanged=%d refused=%d',
                $parsed['filename'],
                $parsed['format'],
                $parsed['language_id'],
                $saved,
                $unchanged,
                $refused,
            ),
        );

        return [
            'saved' => $saved,
            'unchanged' => $unchanged,
            'refused' => $refused,
            'results' => $results,
            'actions_with_queued_jobs' => array_values($withQueued),
        ];
    }

    /**
     * @return array{format: string, language_id: int, filename: string, lines: list<TranslationExchangeLine>}
     * @throws ServiceException
     */
    private function parseUpload(UploadedFile $file): array
    {
        if (!$file->isValid()) {
            throw ServiceException::withText('uploaded_file_not_valid', 'The uploaded file is not valid.', Response::HTTP_BAD_REQUEST);
        }
        $size = $file->getSize();
        if ($size === false || $size > self::MAX_BYTES) {
            throw ServiceException::withText(
                'file_too_large',
                'The translation file must be at most ' . self::MAX_BYTES . ' bytes.',
                Response::HTTP_BAD_REQUEST,
                ['code' => 'file_too_large', 'limit' => self::MAX_BYTES],
            );
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $format = match ($extension) {
            'xlf', 'xliff' => TranslationExportService::FORMAT_XLIFF,
            'csv' => TranslationExportService::FORMAT_CSV,
            default => null,
        };
        if ($format === null) {
            throw ServiceException::withText('invalid_file_type', 'The file must be .xlf, .xliff or .csv.', Response::HTTP_BAD_REQUEST);
        }

        $content = @file_get_contents($file->getPathname());
        if (!is_string($content)) {
            throw ServiceException::withText('file_unreadable', 'The uploaded file could not be read.', Response::HTTP_BAD_REQUEST);
        }
        // Extension vs content: an XLIFF file must look like XML; a CSV must not start with an XML declaration.
        $trimmed = ltrim($content);
        if ($format === TranslationExportService::FORMAT_XLIFF && !str_starts_with($trimmed, '<')) {
            throw ServiceException::withText('file_content_mismatch', 'The file extension says XLIFF but the content is not XML.', Response::HTTP_BAD_REQUEST);
        }
        if ($format === TranslationExportService::FORMAT_CSV && str_starts_with($trimmed, '<?xml')) {
            throw ServiceException::withText('file_content_mismatch', 'The file extension says CSV but the content is XML.', Response::HTTP_BAD_REQUEST);
        }

        $parsed = $format === TranslationExportService::FORMAT_XLIFF
            ? $this->xliff->read($content)
            : $this->csv->read($content);
        if (count($parsed['lines']) > self::MAX_UNITS) {
            throw new ServiceException(
                TranslationExportService::ERROR_TOO_MANY,
                Response::HTTP_BAD_REQUEST,
                ['code' => TranslationExportService::ERROR_TOO_MANY, 'count' => count($parsed['lines']), 'limit' => self::MAX_UNITS],
            );
        }

        // A language that does not exist and a locale of no language are `invalid_language`; the default language is a target
        // of the kinds in TranslationReader::DEFAULT_LANGUAGE_KINDS only, the save refuses a unit of any other kind in it
        $languageId = $this->languageIdOfLocale($parsed['target_locale']);
        $this->reader->assertTargetLanguage($languageId);

        return [
            'format' => $parsed['format'],
            'language_id' => $languageId,
            'filename' => $file->getClientOriginalName() !== '' ? $file->getClientOriginalName() : ('import.' . $extension),
            'lines' => $parsed['lines'],
        ];
    }

    /**
     * @param list<TranslationExchangeLine> $lines
     * @return list<array{unit_id: string, status: string, reason: string|null, item_label: string, context: string, current_target: string|null, new_target: string|null, source_hash: string, seen_target_hash: string, expected_version: int|null, value: string}>
     */
    private function judge(array $lines, int $languageId, string $format, ?int $contextPageId): array
    {
        $caller = $this->access->caller();
        $sourceLanguageId = $this->resolver->effectiveDefaultLanguageId();

        /** @var array<string, array<int, true>> $itemIdsByKind */
        $itemIdsByKind = [];
        /** @var array<int, ParsedUnitId|null> $parsed */
        $parsed = [];
        foreach ($lines as $index => $line) {
            $unit = TranslationUnitId::parse($line->unitId);
            $parsed[$index] = $unit;
            if ($unit !== null) {
                $itemIdsByKind[$unit->kind][$unit->itemId] = true;
            }
        }

        /** @var array<string, TranslationUnitRow> $rows */
        $rows = [];
        foreach ($itemIdsByKind as $kind => $itemIds) {
            $adapter = $this->adapters->for($kind);
            if ($adapter === null) {
                continue;
            }
            foreach ($adapter->units($caller, array_keys($itemIds)) as $row) {
                $rows[$row->unitId] = $row;
            }
        }

        $judged = [];
        $seen = [];
        foreach ($lines as $index => $line) {
            $unit = $parsed[$index];
            $row = $rows[$line->unitId] ?? null;
            if ($unit === null || $row === null || isset($seen[$line->unitId])) {
                $judged[] = $this->refusedLine($line, TranslationRefusal::NOT_FOUND, $row, $languageId);
                continue;
            }
            $seen[$line->unitId] = true;
            if (!$row->canRead || !$row->canUpdate) {
                $judged[] = $this->refusedLine($line, TranslationRefusal::NO_RIGHT, $row, $languageId);
                continue;
            }
            // A text with a context (a section text) is applied through a page that shows it and that the caller may update
            $lockPageId = $row->pageId;
            if ($row->contextPageIds !== []) {
                $context = $contextPageId ?? TranslationReader::writePageOf($row);
                if ($context === null || !in_array($context, $row->contextPageIds, true)) {
                    $judged[] = $this->refusedLine($line, TranslationRefusal::NO_RIGHT, $row, $languageId);
                    continue;
                }
                $lockPageId = $context;
            }
            if ($lockPageId !== null && !$this->reader->pageIsFree($lockPageId)) {
                $judged[] = $this->refusedLine($line, TranslationRefusal::PAGE_LOCKED, $row, $languageId);
                continue;
            }

            $storedSource = $row->shownIn($sourceLanguageId) ?? '';
            $currentTarget = $row->shownIn($languageId);
            $decoded = $this->decodeFileTarget($line, $row, $storedSource, $currentTarget, $format);
            if ($decoded === null) {
                $judged[] = $this->refusedLine($line, TranslationRefusal::TAGS_MISMATCH, $row, $languageId);
                continue;
            }
            $rebuilt = $decoded['rebuilt'];
            if (!$this->adapters->for($row->kind)?->isValidValue($row, $rebuilt)) {
                $judged[] = $this->refusedLine($line, TranslationRefusal::INVALID_VALUE, $row, $languageId);
                continue;
            }

            $newShown = $rebuilt === '' ? null : $rebuilt;
            $fileSourceHash = $line->sourceHash !== '' ? $line->sourceHash : TranslationUnitRow::hashOf($storedSource !== '' ? $storedSource : null);
            $fileTargetHash = $line->targetHash;

            $storedSourceHash = TranslationUnitRow::hashOf($row->shownIn($sourceLanguageId));
            $storedTargetHash = TranslationUnitRow::hashOf($currentTarget);

            // Compare the token form with the same HTML rule used for tokenizing and rebuilding. An unedited
            // needs-translation line is empty on both sides; that short-circuits before the K2 tag check so a tagged
            // source with no target is not refused as tags_mismatch.
            if (InlineMarkup::sameTokenForm(
                $decoded['storedTargetTokens'],
                $decoded['targetTokens'],
                InlineMarkup::protectTags($row->format, $row->fieldType),
            )) {
                $judged[] = $this->line($line, self::STATUS_UNCHANGED, null, $row, $currentTarget, $newShown, $storedSourceHash, $storedTargetHash, $rebuilt);
                continue;
            }
            $mismatch = InlineMarkup::check($decoded['sourceTokens'], $decoded['targetTokens']);
            if ($mismatch !== null) {
                $judged[] = $this->refusedLine($line, $mismatch, $row, $languageId);
                continue;
            }
            if ($fileSourceHash !== $storedSourceHash) {
                $judged[] = $this->line($line, self::STATUS_SOURCE_CHANGED, null, $row, $currentTarget, $newShown, $storedSourceHash, $storedTargetHash, $rebuilt);
                continue;
            }
            if ($fileTargetHash !== $storedTargetHash) {
                $judged[] = $this->line($line, self::STATUS_TARGET_CHANGED, null, $row, $currentTarget, $newShown, $storedSourceHash, $storedTargetHash, $rebuilt);
                continue;
            }
            if ($currentTarget === null) {
                $judged[] = $this->line($line, self::STATUS_NEW, null, $row, $currentTarget, $newShown, $storedSourceHash, $storedTargetHash, $rebuilt);
                continue;
            }
            $judged[] = $this->line($line, self::STATUS_CHANGED, null, $row, $currentTarget, $newShown, $storedSourceHash, $storedTargetHash, $rebuilt);
        }

        return $judged;
    }

    /**
     * Rebuild the stored HTML of a file line from the source's tag table. Returns null when the file form cannot be
     * parsed (unknown inline element or id).
     *
     * @return array{rebuilt: string, sourceTokens: list<array{type: 'text'|'open'|'close'|'single'|'variable', id?: string, text?: string, raw?: string}>, targetTokens: list<array{type: 'text'|'open'|'close'|'single'|'variable', id?: string, text?: string, raw?: string}>, storedTargetTokens: list<array{type: 'text'|'open'|'close'|'single'|'variable', id?: string, text?: string, raw?: string}>}|null
     */
    private function decodeFileTarget(
        TranslationExchangeLine $line,
        TranslationUnitRow $row,
        string $storedSource,
        ?string $currentTarget,
        string $format,
    ): ?array {
        // Format and field type come from the stored row (never from the file).
        $protectTags = InlineMarkup::protectTags($row->format, $row->fieldType);
        $table = InlineMarkup::buildTable($storedSource, $currentTarget);
        $sourceTokens = InlineMarkup::tokenize($storedSource, $currentTarget, $storedSource, $protectTags, $table);
        $storedTargetTokens = $currentTarget === null || $currentTarget === ''
            ? []
            : InlineMarkup::tokenize($storedSource, $currentTarget, $currentTarget, $protectTags, $table);

        $fileTarget = $line->target ?? '';
        if ($format === TranslationExportService::FORMAT_XLIFF) {
            $targetTokens = InlineMarkupXliff::fromXliffInner($fileTarget, $table);
        } else {
            $targetTokens = InlineMarkupCsv::fromCsv($fileTarget, $table);
        }
        if ($targetTokens === null) {
            return null;
        }
        // An empty target (needs-translation / cleared) is a valid empty token list.
        if ($fileTarget === '' && $targetTokens === []) {
            return [
                'rebuilt' => '',
                'sourceTokens' => $sourceTokens,
                'targetTokens' => [],
                'storedTargetTokens' => $storedTargetTokens,
            ];
        }

        return [
            'rebuilt' => InlineMarkup::rebuild($targetTokens, $table, $protectTags),
            'sourceTokens' => $sourceTokens,
            'targetTokens' => $targetTokens,
            'storedTargetTokens' => $storedTargetTokens,
        ];
    }

    /**
     * @param list<array{unit_id: string, status: string, reason: string|null, item_label: string, context: string, current_target: string|null, new_target: string|null, source_hash: string, seen_target_hash: string, expected_version: int|null, value: string}> $judged
     * @return PreviewAnswer
     */
    private function previewAnswer(int $languageId, string $format, array $judged): array
    {
        $new = 0;
        $changed = 0;
        $unchanged = 0;
        $sourceChanged = 0;
        $targetChanged = 0;
        $refused = 0;
        foreach ($judged as $line) {
            match ($line['status']) {
                self::STATUS_NEW => ++$new,
                self::STATUS_CHANGED => ++$changed,
                self::STATUS_UNCHANGED => ++$unchanged,
                self::STATUS_SOURCE_CHANGED => ++$sourceChanged,
                self::STATUS_TARGET_CHANGED => ++$targetChanged,
                default => ++$refused,
            };
        }
        $counts = [
            'new' => $new,
            'changed' => $changed,
            'unchanged' => $unchanged,
            'source_changed' => $sourceChanged,
            'target_changed' => $targetChanged,
            'refused' => $refused,
        ];

        usort($judged, static function (array $a, array $b): int {
            return self::previewPriority($a['status']) <=> self::previewPriority($b['status'])
                ?: strcmp($a['unit_id'], $b['unit_id']);
        });

        $truncated = count($judged) > self::MAX_PREVIEW_LINES;
        $slice = array_slice($judged, 0, self::MAX_PREVIEW_LINES);
        $lines = [];
        foreach ($slice as $line) {
            $lines[] = [
                'unit_id' => $line['unit_id'],
                'status' => $line['status'],
                'reason' => $line['reason'],
                'item_label' => $line['item_label'],
                'context' => $line['context'],
                'current_target' => $line['current_target'],
                'new_target' => $line['new_target'],
            ];
        }

        // Queued-job actions among the lines that would be written, so the client can ask before apply.
        $withQueued = [];
        foreach ($judged as $line) {
            if (!in_array($line['status'], [self::STATUS_NEW, self::STATUS_CHANGED, self::STATUS_SOURCE_CHANGED, self::STATUS_TARGET_CHANGED], true)) {
                continue;
            }
            $parsed = TranslationUnitId::parse($line['unit_id']);
            if ($parsed === null || $parsed->kind !== TranslationKind::ACTION) {
                continue;
            }
            $queued = $this->adapters->actions()->queuedCount($parsed->itemId);
            if ($queued > 0) {
                $withQueued[$parsed->itemId] = [
                    'action_id' => $parsed->itemId,
                    'name' => $line['item_label'],
                    'queued' => $queued,
                ];
            }
        }
        ksort($withQueued);

        return [
            'language_id' => $languageId,
            'format' => $format,
            'counts' => $counts,
            'lines' => $lines,
            'lines_truncated' => $truncated,
            'actions_with_queued_jobs' => array_values($withQueued),
        ];
    }

    /**
     * @param array{unit_id: string, status: string, reason: string|null, item_label: string, context: string, current_target: string|null, new_target: string|null, source_hash: string, seen_target_hash: string, expected_version: int|null, value: string} $line
     * @return array{unit_id: string, value: string, source_hash: string, seen_target_hash: string, expected_version: int|null, context_page_id: int|null}
     */
    private function saveEntry(array $line, ?int $contextPageId): array
    {
        return [
            'unit_id' => $line['unit_id'],
            'value' => $line['value'],
            'source_hash' => $line['source_hash'],
            'seen_target_hash' => $line['seen_target_hash'],
            'expected_version' => $line['expected_version'],
            'context_page_id' => $contextPageId,
        ];
    }

    /**
     * @return array{unit_id: string, status: string, reason: string|null, item_label: string, context: string, current_target: string|null, new_target: string|null, source_hash: string, seen_target_hash: string, expected_version: int|null, value: string}
     */
    private function refusedLine(TranslationExchangeLine $line, string $reason, ?TranslationUnitRow $row, int $languageId): array
    {
        $current = $row?->shownIn($languageId);

        return $this->line(
            $line,
            self::STATUS_REFUSED,
            $reason,
            $row,
            $current,
            $line->target,
            $row !== null ? TranslationUnitRow::hashOf($row->shownIn($this->resolver->effectiveDefaultLanguageId())) : '',
            $row !== null ? TranslationUnitRow::hashOf($current) : '',
        );
    }

    /**
     * @return array{unit_id: string, status: string, reason: string|null, item_label: string, context: string, current_target: string|null, new_target: string|null, source_hash: string, seen_target_hash: string, expected_version: int|null, value: string}
     */
    private function line(
        TranslationExchangeLine $line,
        string $status,
        ?string $reason,
        ?TranslationUnitRow $row,
        ?string $currentTarget,
        ?string $newTarget,
        string $sourceHash,
        string $seenTargetHash,
        ?string $value = null,
    ): array {
        $shownNew = $newTarget === '' ? null : $newTarget;

        return [
            'unit_id' => $line->unitId,
            'status' => $status,
            'reason' => $reason,
            'item_label' => $row !== null ? $row->itemLabel : $line->itemLabel,
            'context' => $row !== null ? $row->context : $line->context,
            'current_target' => $currentTarget,
            'new_target' => $shownNew,
            'source_hash' => $sourceHash,
            'seen_target_hash' => $seenTargetHash,
            'expected_version' => $row?->expectedVersion,
            'value' => $value ?? ($newTarget ?? ''),
        ];
    }

    private function languageIdOfLocale(string $locale): int
    {
        $id = $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM languages WHERE locale = :locale AND deleted_at IS NULL',
            ['locale' => $locale],
            ['locale' => ParameterType::STRING],
        );
        if (!is_int($id) && !is_numeric($id)) {
            throw new ServiceException(
                TranslationReader::ERROR_INVALID_LANGUAGE,
                Response::HTTP_BAD_REQUEST,
                ['code' => TranslationReader::ERROR_INVALID_LANGUAGE, 'locale' => $locale],
            );
        }

        return (int) $id;
    }

    private static function previewPriority(string $status): int
    {
        return match ($status) {
            self::STATUS_REFUSED => 0,
            self::STATUS_SOURCE_CHANGED, self::STATUS_TARGET_CHANGED => 1,
            self::STATUS_NEW, self::STATUS_CHANGED => 2,
            default => 3,
        };
    }
}

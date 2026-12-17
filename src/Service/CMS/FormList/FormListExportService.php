<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\FormList;

use App\Exception\ServiceException;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataService;
use App\Service\CMS\FormFileUploadService;
use App\Service\CMS\Frontend\OptionLabelHydrator;
use App\Service\Core\BaseService;
use Symfony\Component\HttpFoundation\Response;

/**
 * CSV download of the rows a visitor sees in a list: the visible columns, the
 * boundary (own entries and fixed filter), the visitor's search and filters.
 * Written in batches so a large table is never held in memory.
 */
final class FormListExportService extends BaseService
{
    private const BATCH = 500;
    private const BOM = "\xEF\xBB\xBF";

    public function __construct(
        private readonly DataQueryEngine $engine,
        private readonly FormListStateService $stateService,
        private readonly DataService $dataService,
        private readonly OptionLabelHydrator $optionLabels,
        private readonly FormListCurrentFileService $currentFiles,
    ) {
    }

    /**
     * @throws ServiceException 403 export_disabled, 401 sign_in_required
     */
    public function assertAllowed(FormListContext $ctx): void
    {
        if (!$ctx->config->allowExport) {
            throw ServiceException::keyed('export_disabled', 'server.form_list.export_disabled', Response::HTTP_FORBIDDEN);
        }
        if ($ctx->config->ownEntriesOnly && $ctx->userId === null) {
            throw ServiceException::keyed('sign_in_required', 'server.form_list.sign_in_list', Response::HTTP_UNAUTHORIZED);
        }
    }

    /**
     * @param resource $stream
     */
    public function write(FormListContext $ctx, FormListUrlState $url, $stream): void
    {
        fwrite($stream, self::BOM);
        $columns = $ctx->config->columns;
        $headers = [];
        foreach ($columns as $column) {
            $headers[] = $this->guardFormula($column->label !== '' ? $column->label : $column->field);
        }
        fputcsv($stream, $headers, escape: '');

        if ($ctx->tableId === null || $columns === []) {
            return;
        }

        $table = $this->dataService->getDataTableById($ctx->tableId);
        $tableName = $table !== null ? (string) $table->getName() : '';
        $labelMaps = $tableName !== ''
            ? $this->optionLabels->resolveFieldLabelMaps($tableName, $ctx->languageId)
            : [];

        $query = $this->stateService->queryFor($ctx, $url, self::BATCH, 0);
        foreach ($this->engine->batches($query, self::BATCH) as $batch) {
            $rows = $batch;
            if ($tableName !== '') {
                $rows = $this->optionLabels->hydrate($rows, $tableName, $ctx->languageId);
            }
            foreach ($rows as $row) {
                $line = [];
                foreach ($columns as $column) {
                    $line[] = $this->guardFormula($this->cellText($ctx, $row, $column, $labelMaps));
                }
                fputcsv($stream, $line, escape: '');
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array<string, string>> $labelMaps
     */
    private function cellText(FormListContext $ctx, array $row, FormListColumn $column, array $labelMaps): string
    {
        $raw = $row[$column->field] ?? null;
        if ($raw === null) {
            return '';
        }
        $text = is_scalar($raw) ? (string) $raw : '';

        if (
            in_array($column->format, [FormListColumn::FORMAT_FILE, FormListColumn::FORMAT_IMAGE], true)
            || FormFileUploadService::cellHoldsFiles($text)
        ) {
            $recordPublicId = is_string($row['public_id'] ?? null) ? $row['public_id'] : '';
            $files = $this->currentFiles->filesPayload($ctx, $recordPublicId, $column->field, $text);
            $names = [];
            foreach ($files as $file) {
                if ($file['name'] !== '') {
                    $names[] = $file['name'];
                }
            }

            return implode(', ', $names);
        }

        if (isset($labelMaps[$column->field])) {
            $labels = [];
            foreach ($this->codesOf($text) as $code) {
                $labels[] = $labelMaps[$column->field][$code] ?? $code;
            }
            if ($labels !== []) {
                return implode(', ', $labels);
            }
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    private function codesOf(string $value): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $code): bool => $code !== '',
        ));
    }

    /**
     * A leading apostrophe stops a spreadsheet treating the cell as a formula.
     * Numbers that start with `-` or `+` stay as written.
     */
    private function guardFormula(string $value): string
    {
        if ($value === '') {
            return $value;
        }
        $first = $value[0];
        if (!in_array($first, ['=', '+', '-', '@', "\t", "\n", "\r"], true)) {
            return $value;
        }
        if (($first === '-' || $first === '+') && is_numeric($value)) {
            return $value;
        }

        return "'" . $value;
    }
}

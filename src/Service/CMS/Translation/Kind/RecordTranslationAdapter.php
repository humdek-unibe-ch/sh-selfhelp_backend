<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Exception\ServiceException;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataService;
use App\Service\CMS\Translation\Rows;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\CMS\Translation\TranslationWrite;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The cells of translatable columns of records (contract C2): a column of a form table whose input has `translatable`
 * on keeps one cell per real language. Marked-deleted tables, columns and rows are never units.
 *
 * Reads: one query over the translatable columns, their rows and their cells. Rights (contract C8): `admin.data.read`
 * and the read (write: update) grant on the table. The unit carries the record's version (`expected_version`).
 *
 * Writes (contract C9): through {@see DataService::saveData()} with the door `translation`, writing only the
 * translatable columns of the one record as `[{language_id, value}]`. The save names the version the person saw, so
 * a record changed meanwhile answers 409 (`stale_version`). Door `translation` hands nothing to the table's actions.
 */
final class RecordTranslationAdapter implements TranslationKindAdapter
{
    /** The values of the `translatable` property of an input that switch it on (as the form reads them). */
    private const TRUTHY = ['1', 'true', 'yes', 'on'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataService $dataService,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::RECORD;
    }

    public function readPermissions(): array
    {
        return ['admin.data.read'];
    }

    public function updatePermissions(): array
    {
        return ['admin.data.read'];
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        $mayRead = $caller->readsKind(TranslationKind::RECORD);
        $tableFilter = '';
        $params = ['truthy' => self::TRUTHY];
        $types = ['truthy' => ArrayParameterType::STRING];
        if ($itemIds === null) {
            if (!$mayRead) {
                return [];
            }
            $readable = $caller->idsWithBit(LookupService::RESOURCE_TYPES_DATA_TABLE, DataAccessSecurityService::PERMISSION_READ);
            if ($readable === []) {
                return [];
            }
            if ($readable !== null) {
                $tableFilter = ' AND dt.id IN (:tables)';
                $params['tables'] = $readable;
                $types['tables'] = ArrayParameterType::INTEGER;
            }
        } else {
            if ($itemIds === []) {
                return [];
            }
            $tableFilter = ' AND dr.id IN (:rows)';
            $params['rows'] = $itemIds;
            $types['rows'] = ArrayParameterType::INTEGER;
        }

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            "SELECT dt.id AS table_id, dt.name AS table_name, dt.display_name AS table_label,
                    dc.field_key AS field_key, dc.display_name AS column_label,
                    dr.id AS row_id, dr.version AS row_version, ce.id_languages AS language_id, ce.value AS value
             FROM data_cols dc
             INNER JOIN data_tables dt ON dt.id = dc.id_data_tables AND dt.deleted_at IS NULL
             INNER JOIN sections s ON dc.field_key = CONCAT('section_', s.id)
             INNER JOIN section_properties sp ON sp.id_sections = s.id
             INNER JOIN fields f ON f.id = sp.id_fields AND f.name = 'translatable'
             INNER JOIN data_rows dr ON dr.id_data_tables = dt.id AND dr.deleted_at IS NULL
             INNER JOIN data_cells ce ON ce.id_data_rows = dr.id AND ce.id_data_cols = dc.id AND ce.id_languages IS NOT NULL
             WHERE dc.deleted_at IS NULL AND LOWER(TRIM(sp.content)) IN (:truthy)" . $tableFilter . '
             ORDER BY dt.id, dr.id, dc.id, ce.id_languages',
            $params,
            $types,
        );

        /** @var array<string, array{table: int, row: int, version: int, key: string, label: string, table_label: string, values: array<int, string>}> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $tableId = Rows::int($row['table_id'] ?? 0);
            $rowId = Rows::int($row['row_id'] ?? 0);
            $key = Rows::string($row['field_key'] ?? '');
            $id = $rowId . '|' . $key;
            $tableLabel = Rows::string($row['table_label'] ?? '');
            $columnLabel = Rows::string($row['column_label'] ?? '');
            $grouped[$id] ??= [
                'table' => $tableId,
                'row' => $rowId,
                'version' => Rows::int($row['row_version'] ?? 0),
                'key' => $key,
                'label' => $columnLabel !== '' ? $columnLabel : $key,
                'table_label' => $tableLabel !== '' ? $tableLabel : Rows::string($row['table_name'] ?? ''),
                'values' => [],
            ];
            $grouped[$id]['values'][Rows::int($row['language_id'] ?? 0)] = Rows::string($row['value'] ?? '');
        }

        $mayUpdate = $mayRead;
        $units = [];
        foreach ($grouped as $group) {
            $label = $group['table_label'] . ' #' . $group['row'];
            $units[] = new TranslationUnitRow(
                TranslationUnitId::record($group['table'], $group['row'], $group['key']),
                TranslationKind::RECORD,
                $group['row'],
                $label,
                $group['table_label'] . ' › entry ' . $group['row'] . ' › ' . $group['label'],
                TranslationUnitRow::FORMAT_TEXT,
                $group['values'],
                $mayRead && $caller->mayRead(LookupService::RESOURCE_TYPES_DATA_TABLE, $group['table']),
                $mayUpdate && $caller->mayUpdate(LookupService::RESOURCE_TYPES_DATA_TABLE, $group['table']),
                null,
                $group['version'],
                'text',
                null,
                null,
            );
        }

        return array_values(array_filter($units, static fn (TranslationUnitRow $unit): bool => $unit->exists()));
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8');
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        if ($writes === []) {
            return [];
        }
        $first = $writes[0];
        $tableId = $first->unit->tableId;
        $tableName = $this->entityManager->getConnection()->fetchOne(
            'SELECT name FROM data_tables WHERE id = :id AND deleted_at IS NULL',
            ['id' => $tableId],
            ['id' => ParameterType::INTEGER],
        );

        $data = [];
        foreach ($writes as $write) {
            $data[$write->unit->name] = [['language_id' => $languageId, 'value' => $write->value]];
        }

        $reason = null;
        if (!is_string($tableName)) {
            $reason = TranslationRefusal::NOT_FOUND;
        } else {
            try {
                $saved = $this->dataService->saveData(
                    $tableName,
                    $data,
                    LookupService::TRANSACTION_BY_BY_USER,
                    ['record_id' => $first->unit->itemId],
                    false,
                    null,
                    RecordWriteContext::translation($first->expectedVersion),
                );
                if ($saved === false) {
                    $reason = TranslationRefusal::NOT_FOUND;
                }
            } catch (ServiceException $e) {
                $reason = match ($e->getCode()) {
                    Response::HTTP_FORBIDDEN => TranslationRefusal::NO_RIGHT,
                    Response::HTTP_NOT_FOUND => TranslationRefusal::NOT_FOUND,
                    Response::HTTP_CONFLICT => TranslationRefusal::STALE_VERSION,
                    Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                    default => null,
                };
                if ($reason === null) {
                    throw $e;
                }
            }
        }

        $results = [];
        foreach ($writes as $write) {
            $results[$write->unit->unitId] = $reason;
        }

        return $results;
    }
}

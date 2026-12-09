<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Language;
use App\Entity\Section;
use App\Exception\ServiceException;
use App\Repository\SectionRepository;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataTableService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The data tables a bundle carries: on export the column names (and, opt-in, the rows, keyed by human column
 * name) of the tables owned by in-bundle form sections; on import the empty tables are recreated and, opt-in,
 * the sample rows are saved again through the normal form-save path.
 */
class PageBundleDataTables extends BaseService
{
    /** The locale of language-independent data cells ({@see Language::INDEPENDENT_LOCALE}). */
    private const DEFAULT_CELL_LOCALE = 'all';

    public function __construct(
        private readonly SectionRepository $sectionRepository,
        private readonly DataService $dataService,
        private readonly FormRecordReader $formRecords,
        private readonly DataReadService $dataRead,
        private readonly DataTableService $dataTableService,
    ) {
    }

    /**
     * Build the `data_tables[]` bundle block for the given owner form-section
     * ids: column human-names always, and rows (keyed by human name) only when
     * `includeRows` is set. Tables that do not exist yet (form never submitted)
     * are emitted with empty columns so the importer still creates them.
     *
     * @param list<int> $ownerTableIds
     * @param array<int, string> $idToName
     * @return list<array<string, mixed>>
     */
    public function exportOwnedDataTables(array $ownerTableIds, array $idToName, bool $includeRows): array
    {
        $result = [];
        foreach ($ownerTableIds as $ownerId) {
            $ownerName = $idToName[$ownerId] ?? null;
            if ($ownerName === null) {
                continue;
            }

            $dataTable = $this->dataService->getDataTableByName((string) $ownerId);
            $columns = [];
            $rows = [];
            if ($dataTable !== null) {
                $tableId = (int) $dataTable->getId();
                $columns = array_values($this->formRecords->getColumnDisplayLabels($tableId));
                if ($includeRows) {
                    $rows = $this->exportTableRows($tableId, $columns);
                }
            }

            $result[] = [
                'owner_section_name' => $ownerName,
                'columns' => $columns,
                'rows' => $rows,
            ];
        }

        return $result;
    }

    /**
     * Read every record of a form data table and project it down to the human
     * column names (dropping the metadata/projection columns) so the rows are
     * portable and can be re-inserted through the normal form-save path.
     *
     * A cell with no translation is a plain value. A cell that is written per
     * language is a locale map (`{"de-CH":"…","en-GB":"…"}`), which the import
     * saves back cell by cell; reading the default language alone would lose it.
     *
     * @param list<string> $columns
     * @return list<array<string, mixed>>
     */
    private function exportTableRows(int $tableId, array $columns): array
    {
        if ($columns === []) {
            return [];
        }
        $allowed = array_fill_keys($columns, true);

        // All records, all users, excluding soft-deleted, read in batches so the
        // table is never held twice (raw and projected); the immutable
        // `section_<id>` keys are remapped back to their human input names. A
        // batch holds the rows (one per language) of whole records.
        $result = [];
        foreach ($this->dataRead->getDataInBatchesWithAllLanguages($tableId, null, true) as $batch) {
            /** @var array<int, list<array<string, mixed>>> $rowsByRecord */
            $rowsByRecord = [];
            foreach ($this->formRecords->remapEntriesToInputNames($tableId, $batch) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $recordId = $this->asInt($row['record_id'] ?? 0);
                if ($recordId > 0) {
                    $rowsByRecord[$recordId][] = $this->asAssocArray($row);
                }
            }

            foreach ($rowsByRecord as $languageRows) {
                $clean = $this->portableRecord($languageRows, $allowed);
                if ($clean !== []) {
                    $result[] = $clean;
                }
            }
        }

        return $result;
    }

    /**
     * One record of a data table as a bundle row: the rows of its languages
     * merged, a cell written for a language other than the default as a locale map.
     *
     * @param list<array<string, mixed>> $languageRows the record, one row per language that has a cell
     * @param array<string, true> $allowed the human column names of the table
     * @return array<string, mixed>
     */
    private function portableRecord(array $languageRows, array $allowed): array
    {
        $order = [];
        $perLocale = [];
        foreach ($languageRows as $row) {
            $locale = $this->asString($row['language_locale'] ?? '');
            foreach ($row as $key => $value) {
                $name = (string) $key;
                if (!isset($allowed[$name])) {
                    continue;
                }
                $order[$name] = true;
                if ($locale !== '' && is_scalar($value)) {
                    $perLocale[$name][$locale] = $value;
                }
            }
        }

        $clean = [];
        foreach (array_keys($order) as $name) {
            $cells = $perLocale[$name] ?? [];
            if ($cells === []) {
                $clean[$name] = null;
                continue;
            }
            // Only the default language ("all") wrote it: the plain value.
            $translated = array_diff_key($cells, [self::DEFAULT_CELL_LOCALE => true]);
            $clean[$name] = $translated === [] ? $cells[self::DEFAULT_CELL_LOCALE] : $cells;
        }

        return $clean;
    }

    /**
     * Recreate the bundle's owned data tables against the freshly-imported form
     * sections. The empty table is always created (so an `entry-list` binding
     * resolves even with no data); sample rows are re-inserted through the normal
     * form-save path only when `importData` is set and the bundle carries rows.
     *
     * @param array<string, mixed> $bundle
     * @param array<string, int> $sourceNameToNewId
     * @param array<string, int> $localeMap
     */
    public function restoreDataTables(array $bundle, array $sourceNameToNewId, bool $importData, array $localeMap): void
    {
        $dataTables = is_array($bundle['data_tables'] ?? null) ? $bundle['data_tables'] : [];
        foreach ($dataTables as $dataTable) {
            if (!is_array($dataTable)) {
                continue;
            }
            $ownerName = $this->asString($dataTable['owner_section_name'] ?? '');
            if ($ownerName === '') {
                continue;
            }
            $newOwnerId = $sourceNameToNewId[$ownerName] ?? null;
            if ($newOwnerId === null) {
                throw new ServiceException(
                    sprintf('Import failed: bundle data table references owner section "%s" which is not part of this bundle.', $ownerName),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    ['owner_section_name' => $ownerName]
                );
            }

            $ownerSection = $this->sectionRepository->find($newOwnerId);
            if (!$ownerSection instanceof Section) {
                continue;
            }

            // Always materialize the (empty) table so the binding resolves.
            $this->dataTableService->createDataTableForFormSection($ownerSection);

            if (!$importData) {
                continue;
            }

            $rows = is_array($dataTable['rows'] ?? null) ? $dataTable['rows'] : [];
            foreach ($rows as $row) {
                $rowData = $this->normalizeRowForSave($row, $localeMap);
                if ($rowData === []) {
                    continue;
                }
                $saved = $this->dataService->saveData(
                    (string) $newOwnerId,
                    $rowData,
                    LookupService::TRANSACTION_BY_BY_USER,
                    null,
                    false,
                    null,
                    new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_IMPORT)
                );
                if ($saved === false) {
                    throw new ServiceException(
                        sprintf('Import failed: could not insert a sample row into data table for owner section "%s".', $ownerName),
                        Response::HTTP_INTERNAL_SERVER_ERROR,
                        ['owner_section_name' => $ownerName]
                    );
                }
            }
        }
    }

    /**
     * Reduce a bundle row to values the form-save path accepts (it remaps the
     * human names to the new `section_<id>` keys). Scalar fields are stored as
     * plain strings; translatable fields may use a locale map
     * (`{"de-CH":"…","en-GB":"…"}`) or a list of `{language_code, content}`.
     *
     * @param mixed $row
     * @param array<string, int> $localeMap
     * @return array<string, mixed>
     */
    private function normalizeRowForSave(mixed $row, array $localeMap): array
    {
        if (!is_array($row)) {
            return [];
        }
        $clean = [];
        foreach ($row as $key => $value) {
            $name = (string) $key;
            if ($name === '') {
                continue;
            }
            if (is_scalar($value)) {
                $clean[$name] = $value;
                continue;
            }
            if (!is_array($value)) {
                continue;
            }

            $multiLang = $this->normalizeTranslatableBundleValue($value, $localeMap);
            if ($multiLang !== null) {
                $clean[$name] = $multiLang;
            }
        }

        return $clean;
    }

    /**
     * @param array<mixed> $value
     * @param array<string, int> $localeMap
     * @return list<array{language_id: int, value: string}>|null
     */
    private function normalizeTranslatableBundleValue(array $value, array $localeMap): ?array
    {
        if ($value === []) {
            return null;
        }

        // `{ "de-CH": "…", "en-GB": "…" }`
        $isLocaleMap = true;
        $fromLocaleMap = [];
        foreach ($value as $locale => $content) {
            if (!is_string($locale) || !is_scalar($content)) {
                $isLocaleMap = false;
                break;
            }
            $languageId = $localeMap[$locale] ?? null;
            if ($languageId === null) {
                continue;
            }
            $fromLocaleMap[] = [
                'language_id' => $languageId,
                'value' => (string) $content,
            ];
        }
        if ($isLocaleMap && $fromLocaleMap !== []) {
            return $fromLocaleMap;
        }

        // `[ { "language_code": "de-CH", "content": "…" }, … ]`
        if (!isset($value[0]) || !is_array($value[0])) {
            return null;
        }
        $fromList = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                continue;
            }
            $locale = $this->asString($item['language_code'] ?? '');
            $languageId = $localeMap[$locale] ?? null;
            if ($languageId === null) {
                continue;
            }
            $fromList[] = [
                'language_id' => $languageId,
                'value' => $this->asString($item['content'] ?? ''),
            ];
        }

        return $fromList !== [] ? $fromList : null;
    }
}

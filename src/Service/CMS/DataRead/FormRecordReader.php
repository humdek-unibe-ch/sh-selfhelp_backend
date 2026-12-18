<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataRead;

use App\Repository\DataTableRepository;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataQuery\DataSort;
use App\Service\CMS\DataService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\Core\PublicId;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads form records as the form shows them: the current user's record or one
 * record with all languages, stored keys mapped back to the form's input names and
 * the column labels of a table.
 */
class FormRecordReader
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataTableRepository $dataTableRepository,
        private readonly UserContextService $userContextService,
        private readonly CacheService $cache,
        private readonly FormFieldKeyResolver $formFieldKeyResolver,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly DataReadService $dataRead,
        private readonly DataService $dataService,
    ) {
    }

    /**
     * Get the last record of a data table
     *
     * @param string $dataTableName Data table name
     * @return array<array-key, mixed>
     */
    public function getFormRecordData(string $dataTableName): array
    {
        $dataTable = $this->dataTableRepository->findOneBy(['name' => $dataTableName, 'deletedAt' => null]);
        if (!$dataTable) {
            return [];
        }
        $dataTableId = (int) $dataTable->getId();
        $data = $this->dataRead->rows(new DataQuery(
            tableId: $dataTableId,
            ownerScope: DataQuery::OWNER_USER,
            userId: $this->userContextService->getCurrentUser()?->getId(),
            sorts: [new DataSort('record_id', DataSort::DESC)],
            limit: 1,
            excludeDeleted: true,
        ));
        return $data;
    }

    /**
     * Get form record data with all languages
     *
     * @param string $dataTableName Data table name
     * @return array<array-key, mixed>
     */
    public function getFormRecordDataWithAllLanguages(string $dataTableName): array
    {
        $dataTable = $this->dataTableRepository->findOneBy(['name' => $dataTableName, 'deletedAt' => null]);
        if (!$dataTable) {
            return [];
        }

        $dataTableId = (int) $dataTable->getId();
        $currentUser = $this->userContextService->getCurrentUser();
        $userId = $currentUser ? $currentUser->getId() : null;

        if (!$userId) {
            return []; // No user, no form record data
        }

        $cacheKey = "form_record_data_{$dataTableName}_{$userId}";

        $records = $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $dataTableId)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getList($cacheKey, function () use ($dataTableId, $userId) {
                return $this->dataRead->rows(new DataQuery(
                    tableId: $dataTableId,
                    ownerScope: DataQuery::OWNER_USER,
                    userId: $userId,
                    sorts: [new DataSort('record_id', DataSort::DESC)],
                    limit: 1,
                    excludeDeleted: true,
                    allLanguages: true,
                ));
            });

        // Records are stored keyed by the immutable section-id field_key; rename
        // them back to the current human input name for prefill (issue #56).
        // Applied after the cache read so a rename reflects immediately. The same goes for the
        // record version the person's next save must name (`expected_version`).
        return $this->toPublicRows($this->dataService->withRecordVersions($this->remapRecordKeysToInputNames($dataTableName, $records)));
    }

    /**
     * Record-scoped variant of {@see getFormRecordDataWithAllLanguages} for the
     * form-record edit mode (issue #30): load ONE specific record (all
     * languages) for prefill, identified by its record id (typically taken
     * from a route parameter via the style's `load_record_from` field).
     *
     * Permission mirrors {@see FormController::updateForm} through
     * DataAccessSecurityService::canUpdateOwnedRecord: the user's own record
     * always loads; with $ownEntriesOnly=true a foreign record never loads;
     * with $ownEntriesOnly=false a foreign record loads only when the user
     * holds UPDATE permission on the form's data table. A record the user may
     * not edit prefills nothing (empty array).
     *
     * @param bool $withVersion Add the record's current version to every row (`_version`, see
     *   {@see DataService::withRecordVersions()}); a caller that already knows the version (an entry list)
     *   passes false and saves the query
     * @return array<array-key, mixed>
     */
    public function getFormRecordDataForRecord(string $dataTableName, int $recordId, bool $ownEntriesOnly, bool $withVersion = true): array
    {
        $dataTable = $this->dataTableRepository->findOneBy(['name' => $dataTableName, 'deletedAt' => null]);
        if (!$dataTable || $recordId <= 0) {
            return [];
        }

        $dataTableId = (int) $dataTable->getId();
        $currentUser = $this->userContextService->getCurrentUser();
        $userId = $currentUser ? (int) $currentUser->getId() : null;

        if ($userId === null) {
            return []; // No user, no record prefill
        }

        // Table-bound lookup (F127): a record of another table never prefills here.
        $recordOwnerId = $this->dataService->getRecordOwnerId($dataTableId, $recordId);
        $isOwnRecord = $recordOwnerId !== null && $recordOwnerId === $userId;
        if (!$isOwnRecord) {
            $hasUpdatePermission = $this->dataAccessSecurityService->hasPermission(
                $userId,
                'data_table',
                $dataTableId,
                DataAccessSecurityService::PERMISSION_UPDATE
            );
            // own_entries_only=true blocks foreign records outright here (the
            // query below is user-unscoped when own_entries_only=false only).
            if ($ownEntriesOnly || !$this->dataAccessSecurityService->canUpdateOwnedRecord(false, false, $hasUpdatePermission)) {
                return [];
            }
        }

        $cacheKey = "form_record_data_{$dataTableName}_{$userId}_r{$recordId}";

        $records = $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $dataTableId)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getList($cacheKey, function () use ($dataTableId, $recordId) {
                return $this->dataRead->rows((new DataQuery(
                    tableId: $dataTableId,
                    ownerScope: DataQuery::OWNER_ANY,
                    limit: 1,
                    excludeDeleted: true,
                    allLanguages: true,
                ))->forRecord($recordId));
            });

        $records = $this->remapRecordKeysToInputNames($dataTableName, $records);

        return $this->toPublicRows($withVersion ? $this->dataService->withRecordVersions($records) : $records);
    }

    /**
     * Participant-facing prefill rows: `record_id` and `id_users` are public ids;
     * integer ids and the extra `public_id` / `owner_public_id` keys are removed.
     * Call after {@see DataService::withRecordVersions()} (it needs the integer).
     *
     * @param array<array-key, mixed> $records
     * @return array<array-key, mixed>
     */
    private function toPublicRows(array $records): array
    {
        $out = [];
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                $out[$index] = $record;
                continue;
            }
            $publicId = $record['public_id'] ?? null;
            if (is_string($publicId) && PublicId::isValid($publicId)) {
                $record['record_id'] = $publicId;
            } else {
                unset($record['record_id']);
            }
            unset($record['public_id']);
            if (array_key_exists('owner_public_id', $record) || array_key_exists('id_users', $record)) {
                $owner = $record['owner_public_id'] ?? null;
                $record['id_users'] = is_string($owner) && PublicId::isValid($owner) ? $owner : null;
                unset($record['owner_public_id']);
            }
            $out[$index] = $record;
        }

        return $out;
    }

    /**
     * Remap grid-style entries (keyed by `field_key`) back to the current
     * human input name for display, so a renamed input shows the new label and
     * one logical column instead of section ids. No-op for non-form data tables
     * (e.g. SurveyJS tables keep `question.name` headers).
     *
     * @param array<array-key, mixed> $entries
     * @return array<array-key, mixed>
     */
    public function remapEntriesToInputNames(int $dataTableId, array $entries): array
    {
        $dataTable = $this->dataTableRepository->find($dataTableId);
        if (!$dataTable) {
            return $entries;
        }

        return $this->remapRecordKeysToInputNames((string) $dataTable->getName(), $entries);
    }

    /**
     * Reverse of {@see DataService::mapFormFieldKeys()} for reads: rename each record's
     * `section_<id>` data keys back to the current human input name so the
     * frontend/mobile (which bind by input name) prefill unchanged. Metadata
     * keys pass through. No-op for non-form tables.
     *
     * @param array<array-key, mixed> $records
     * @return array<array-key, mixed>
     */
    private function remapRecordKeysToInputNames(string $tableName, array $records): array
    {
        $keyToName = $this->formFieldKeyResolver->getFieldKeyToName($tableName);
        if ($keyToName === []) {
            return $records;
        }

        $out = [];
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                $out[$index] = $record;
                continue;
            }
            $mapped = [];
            foreach ($record as $key => $value) {
                $key = (string) $key;
                if (isset($keyToName[$key])) {
                    $mapped[$keyToName[$key]] = $value;
                    continue;
                }
                // Contract 3 suffixes built before remap (data-view row tokens):
                // section_12__url / __files / __links → portrait__url / …
                foreach (['__url', '__files', '__links'] as $suffix) {
                    if (str_ends_with($key, $suffix)) {
                        $base = substr($key, 0, -strlen($suffix));
                        if (isset($keyToName[$base])) {
                            $mapped[$keyToName[$base] . $suffix] = $value;
                            continue 2;
                        }
                    }
                }
                $mapped[$key] = $value;
            }
            $out[$index] = $mapped;
        }

        return $out;
    }

    /**
     * `field_key => display_name` for a data table's curated columns, so
     * renderers can show human labels as headers while
     * keying cells by the immutable `field_key` (issue #56 v2). `display_name`
     * falls back to the `field_key` when not curated. Standard projection
     * columns (record_id, entry_date, …) are not included — they render under
     * their own key. Cached per table and invalidated on column changes.
     *
     * @return array<string, string>
     */
    public function getColumnDisplayLabels(int $dataTableId): array
    {
        if ($dataTableId <= 0) {
            return [];
        }

        return $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $dataTableId)
            ->getList("column_display_labels_{$dataTableId}", function () use ($dataTableId) {
                $rows = $this->entityManager->getConnection()->executeQuery(
                    'SELECT field_key, display_name FROM data_cols WHERE id_data_tables = :id AND deleted_at IS NULL ORDER BY field_key',
                    ['id' => $dataTableId],
                    ['id' => \Doctrine\DBAL\ParameterType::INTEGER]
                )->fetchAllAssociative();

                $labels = [];
                foreach ($rows as $row) {
                    $fieldKey = isset($row['field_key']) && is_scalar($row['field_key']) ? (string) $row['field_key'] : '';
                    if ($fieldKey === '') {
                        continue;
                    }
                    $displayName = isset($row['display_name']) && is_scalar($row['display_name']) ? (string) $row['display_name'] : '';
                    $labels[$fieldKey] = $displayName !== '' ? $displayName : $fieldKey;
                }

                return $labels;
            });
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataRead;

use App\Entity\User;
use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Common\DataTableFilterService;
use App\Service\CMS\DataQuery\AnalysisScope;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataQuery\DataQueryException;
use App\Service\CMS\LegacyDataTableReader;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the rows of a data table with the filter-fragment behaviour (the legacy
 * read: access scope, group filter, all languages, stable batches). The read that
 * takes a structured query is {@see \App\Service\CMS\DataQuery\DataQueryEngine}.
 */
class DataReadService
{
    public function __construct(
        private readonly LegacyDataTableReader $legacyDataTableReader,
        private readonly UserContextService $userContextService,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly LoggerInterface $logger,
        private readonly DataTableFilterService $dataTableFilterService,
    ) {
    }

    /**
     * Fetch data records from a data table with the legacy filter-fragment behavior.
     * Mirrors the old get_data($dataTableId, $filter, $own_entries_only, $user_id, $db_first, $exclude_deleted) logic;
     * the fragment is translated to the structured filter of the data query engine and never pasted into SQL.
     *
     * - If the filter contains dynamic placeholders ("{{"), it will be ignored
     * - When ownEntriesOnly is true and userId is not provided, current user is used (or -1 if not available)
     * - When ownEntriesOnly is false and userId is not provided, -1 is used to fetch all users
     * - When dbFirst is true, the first row (or empty array) is returned
     *
     * @return array<array-key, mixed>
     */
    public function getData(
        int $dataTableId,
        string $filter = '',
        bool $ownEntriesOnly = true,
        ?int $userId = null,
        bool $dbFirst = false,
        bool $excludeDeleted = true,
        int $languageId = DataQuery::NO_LANGUAGE,
        string $selectedColumns = '',
        ?AnalysisScope $analysis = null,
    ): array {
        try {
            $rawFilter = $filter;
            // Guard: reject malformed or unsafe dynamic filter attempts (return no rows).
            if (str_contains($rawFilter, '{{')) {
                return $dbFirst ? [] : [];
            }

            if ($rawFilter !== '' && !$this->dataTableFilterService->isSafeFilterFragment($rawFilter)) {
                return $dbFirst ? [] : [];
            }

            $filter = $this->dataTableFilterService->guardForStoredProcedure($rawFilter);
            if ($rawFilter !== '' && $filter === '') {
                return $dbFirst ? [] : [];
            }

            $selectedColumns = $this->dataTableFilterService->sanitizeSelectedColumns($selectedColumns);

            // Resolve whose records are read. A visitor who is not signed in has no
            // records of their own, so an own-entries read returns nothing (the stored
            // procedures read every record for them).
            $resolvedUserId = $userId;
            if ($resolvedUserId === null) {
                if ($ownEntriesOnly) {
                    $currentUser = $this->userContextService->getCurrentUser();
                    if ($currentUser === null) {
                        return [];
                    }
                    $resolvedUserId = (int) $currentUser->getId();
                } else {
                    $resolvedUserId = -1; // all users
                }
            }

            $rows = $this->legacyDataTableReader->getDataTableWithFilter(
                $dataTableId,
                $resolvedUserId,
                $filter,
                $excludeDeleted,
                $languageId,
                $this->cmsPreferenceService->getDefaultTimezoneCode(),
                $selectedColumns,
                $analysis,
            );

            if ($dbFirst) {
                return isset($rows[0]) ? $rows[0] : [];
            }

            return $rows;
        } catch (DataQueryException $e) {
            // A stored filter that has no structured form reads nothing, like an unsafe or unresolved one.
            $this->logger->warning('Data read skipped: ' . $e->displayText(), ['dataTableId' => $dataTableId]);

            return [];
        } catch (\Throwable $e) {
            throw ServiceException::withText(
                'failed_fetch_data',
                'Failed to fetch data: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'dataTableId' => $dataTableId]
            );
        }
    }

    /**
     * Fetch data records from a data table with user group filtering.
     * Used for non-admin users who should only see data from users in their accessible groups.
     * The accessible users are determined server-side based on current user's permissions.
     *
     * @param int $dataTableId Data table ID
     * @param int $currentUserId Current user ID making the request
     * @param string $filter Filter string
     * @param bool $excludeDeleted Whether to exclude deleted records
     * @param int $languageId Language ID for translations
     * @return list<array<string, mixed>>
     */
    public function getDataWithUserGroupFilter(
        int $dataTableId,
        int $currentUserId,
        string $filter = '',
        bool $excludeDeleted = true,
        int $languageId = DataQuery::NO_LANGUAGE,
        ?AnalysisScope $analysis = null,
    ): array {
        try {
            $rawFilter = $filter;
            // Guard: reject malformed or unsafe dynamic filter attempts (return no rows).
            if (str_contains($rawFilter, '{{')) {
                return [];
            }

            if ($rawFilter !== '' && !$this->dataTableFilterService->isSafeFilterFragment($rawFilter)) {
                return [];
            }

            $filter = $this->dataTableFilterService->guardForStoredProcedure($rawFilter);
            if ($rawFilter !== '' && $filter === '') {
                return [];
            }

            $rows = $this->legacyDataTableReader->getDataTableWithUserGroupFilter(
                $dataTableId,
                $currentUserId,
                $filter,
                $excludeDeleted,
                $languageId,
                $this->cmsPreferenceService->getDefaultTimezoneCode(),
                $analysis,
            );

            return $rows;
        } catch (DataQueryException $e) {
            // A stored filter that has no structured form reads nothing, like an unsafe or unresolved one.
            $this->logger->warning('Data read skipped: ' . $e->displayText(), ['dataTableId' => $dataTableId]);

            return [];
        } catch (\Throwable $e) {
            throw ServiceException::withText(
                'failed_fetch_data_user_group',
                'Failed to fetch data with user group filter: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'dataTableId' => $dataTableId]
            );
        }
    }

    /**
     * The records {@see getData()} returns for an unfiltered read of a table, in
     * stable batches: exports and background work read a table of any size
     * without collecting it in memory. Records, order and shape are those of
     * the single read; the caller decides which users' records it may read.
     *
     * @param int|null $userId only this user's records; null (or below one) reads every user's
     * @return \Generator<int, list<array<string, mixed>>>
     */
    public function getDataInBatches(
        int $dataTableId,
        ?int $userId = null,
        bool $excludeDeleted = true,
        int $languageId = DataQuery::NO_LANGUAGE,
        int $batchSize = 500,
        ?AnalysisScope $analysis = null,
    ): \Generator {
        try {
            yield from $this->legacyDataTableReader->batchesWithFilter(
                $dataTableId,
                $userId ?? -1,
                '',
                $excludeDeleted,
                $languageId,
                $this->cmsPreferenceService->getDefaultTimezoneCode(),
                '',
                $batchSize,
                $analysis,
            );
        } catch (DataQueryException $e) {
            $this->logger->warning('Data read skipped: ' . $e->displayText(), ['dataTableId' => $dataTableId]);
        } catch (\Throwable $e) {
            throw ServiceException::withText(
                'failed_fetch_data',
                'Failed to fetch data: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'dataTableId' => $dataTableId]
            );
        }
    }

    /**
     * The rows {@see getDataWithAllLanguages()} returns for an unfiltered read of a
     * table: one row per record and language, in stable batches. Exports read a
     * table of any size with its translated cells, without collecting it in memory.
     *
     * @param int|null $userId only this user's records; null (or below one) reads every user's
     * @return \Generator<int, list<array<string, mixed>>>
     */
    public function getDataInBatchesWithAllLanguages(
        int $dataTableId,
        ?int $userId = null,
        bool $excludeDeleted = true,
        int $batchSize = 500,
    ): \Generator {
        try {
            yield from $this->legacyDataTableReader->batchesWithAllLanguages(
                $dataTableId,
                $userId ?? -1,
                '',
                $excludeDeleted,
                $this->cmsPreferenceService->getDefaultTimezoneCode(),
                $batchSize,
            );
        } catch (DataQueryException $e) {
            $this->logger->warning('Data read skipped: ' . $e->displayText(), ['dataTableId' => $dataTableId]);
        } catch (\Throwable $e) {
            throw ServiceException::withText(
                'failed_fetch_data_languages',
                'Failed to fetch data with all languages: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'dataTableId' => $dataTableId]
            );
        }
    }

    /**
     * The records {@see getDataWithUserGroupFilter()} returns, in stable batches.
     *
     * @return \Generator<int, list<array<string, mixed>>>
     */
    public function getDataInBatchesWithUserGroupFilter(
        int $dataTableId,
        int $currentUserId,
        bool $excludeDeleted = true,
        int $languageId = DataQuery::NO_LANGUAGE,
        int $batchSize = 500,
        ?AnalysisScope $analysis = null,
    ): \Generator {
        try {
            yield from $this->legacyDataTableReader->batchesWithUserGroupFilter(
                $dataTableId,
                $currentUserId,
                '',
                $excludeDeleted,
                $languageId,
                $this->cmsPreferenceService->getDefaultTimezoneCode(),
                $batchSize,
                $analysis,
            );
        } catch (DataQueryException $e) {
            $this->logger->warning('Data read skipped: ' . $e->displayText(), ['dataTableId' => $dataTableId]);
        } catch (\Throwable $e) {
            throw ServiceException::withText(
                'failed_fetch_data_user_group',
                'Failed to fetch data with user group filter: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'dataTableId' => $dataTableId]
            );
        }
    }

    /**
     * Fetch data records from a data table with all languages returned.
     * This method returns all language versions for each record.
     *
     * @param int $dataTableId Data table ID
     * @param string $filter Filter string
     * @param bool $ownEntriesOnly Whether to restrict to user's own entries
     * @param int|null $userId User ID for filtering
     * @param bool $dbFirst Return only first record
     * @param bool $excludeDeleted Whether to exclude deleted records
     * @return array<array-key, mixed>
     */
    public function getDataWithAllLanguages(
        int $dataTableId,
        string $filter = '',
        bool $ownEntriesOnly = true,
        ?int $userId = null,
        bool $dbFirst = false,
        bool $excludeDeleted = true
    ): array {
        try {
            $rawFilter = $filter;
            // Guard: reject malformed or unsafe dynamic filter attempts (return no rows).
            if (str_contains($rawFilter, '{{')) {
                return $dbFirst ? [] : [];
            }

            if ($rawFilter !== '' && !$this->dataTableFilterService->isSafeFilterFragment($rawFilter)) {
                return $dbFirst ? [] : [];
            }

            $filter = $this->dataTableFilterService->guardForStoredProcedure($rawFilter);
            if ($rawFilter !== '' && $filter === '') {
                return $dbFirst ? [] : [];
            }

            // Resolve whose records are read. A visitor who is not signed in has no
            // records of their own, so an own-entries read returns nothing (the stored
            // procedures read every record for them).
            $resolvedUserId = $userId;
            if ($resolvedUserId === null) {
                if ($ownEntriesOnly) {
                    $currentUser = $this->userContextService->getCurrentUser();
                    if ($currentUser === null) {
                        return [];
                    }
                    $resolvedUserId = (int) $currentUser->getId();
                } else {
                    $resolvedUserId = -1; // all users
                }
            }

            $rows = $this->legacyDataTableReader->getDataTableWithAllLanguages(
                $dataTableId,
                $resolvedUserId,
                $filter,
                $excludeDeleted,
                $this->cmsPreferenceService->getDefaultTimezoneCode()
            );

            if ($dbFirst) {
                return isset($rows[0]) ? $rows[0] : [];
            }

            return $rows;
        } catch (DataQueryException $e) {
            // A stored filter that has no structured form reads nothing, like an unsafe or unresolved one.
            $this->logger->warning('Data read skipped: ' . $e->displayText(), ['dataTableId' => $dataTableId]);

            return [];
        } catch (\Throwable $e) {
            throw ServiceException::withText(
                'failed_fetch_data_languages',
                'Failed to fetch data with all languages: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'dataTableId' => $dataTableId]
            );
        }
    }
}

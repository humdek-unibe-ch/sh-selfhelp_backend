<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataRead;

use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\DataQuery\AnalysisScope;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataQuery\DataQueryException;
use App\Service\CMS\DataQuery\DataQueryResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the rows of a data table through {@see DataQueryEngine}.
 */
class DataReadService
{
    public function __construct(
        private readonly DataQueryEngine $engine,
        private readonly UserContextService $userContextService,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Rows of one structured query.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(DataQuery $query): array
    {
        return $this->run($query)->rows;
    }

    /**
     * The result of one structured query, including the total when asked for.
     */
    public function run(DataQuery $query): DataQueryResult
    {
        try {
            return $this->engine->run($query);
        } catch (DataQueryException $e) {
            $this->logger->warning('Data read skipped: ' . $e->displayText(), ['dataTableId' => $query->tableId]);

            return new DataQueryResult([], $query->withTotal ? 0 : null);
        } catch (\Throwable $e) {
            throw ServiceException::withText(
                'failed_fetch_data',
                'Failed to fetch data: ' . $e->getMessage(),
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ['previous' => $e, 'dataTableId' => $query->tableId]
            );
        }
    }

    /**
     * Complete unfiltered read of a table. A leftover SQL-like filter reads nothing.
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
        unset($selectedColumns);
        if ($filter !== '') {
            return $dbFirst ? [] : [];
        }

        $resolvedUserId = $userId;
        if ($resolvedUserId === null) {
            if ($ownEntriesOnly) {
                $currentUser = $this->userContextService->getCurrentUser();
                if ($currentUser === null) {
                    return [];
                }
                $resolvedUserId = (int) $currentUser->getId();
            } else {
                $resolvedUserId = -1;
            }
        }

        $ownerScope = $resolvedUserId > 0 ? DataQuery::OWNER_USER : DataQuery::OWNER_ANY;
        $rows = $this->rows(new DataQuery(
            tableId: $dataTableId,
            ownerScope: $ownerScope,
            userId: $ownerScope === DataQuery::OWNER_USER ? $resolvedUserId : null,
            limit: null,
            excludeDeleted: $excludeDeleted,
            languageId: $languageId,
            timezone: $this->cmsPreferenceService->getDefaultTimezoneCode(),
            analysis: $analysis,
        ));

        if ($dbFirst) {
            return isset($rows[0]) ? $rows[0] : [];
        }

        return $rows;
    }

    /**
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
        if ($filter !== '') {
            return [];
        }

        return $this->rows(new DataQuery(
            tableId: $dataTableId,
            ownerScope: DataQuery::OWNER_GROUPS,
            userId: $currentUserId,
            limit: null,
            excludeDeleted: $excludeDeleted,
            languageId: $languageId,
            timezone: $this->cmsPreferenceService->getDefaultTimezoneCode(),
            analysis: $analysis,
        ));
    }

    /**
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
        $ownerScope = $userId !== null && $userId > 0 ? DataQuery::OWNER_USER : DataQuery::OWNER_ANY;
        yield from $this->engine->batches(new DataQuery(
            tableId: $dataTableId,
            ownerScope: $ownerScope,
            userId: $ownerScope === DataQuery::OWNER_USER ? $userId : null,
            limit: null,
            excludeDeleted: $excludeDeleted,
            languageId: $languageId,
            timezone: $this->cmsPreferenceService->getDefaultTimezoneCode(),
            analysis: $analysis,
        ), $batchSize);
    }

    /**
     * @param int|null $userId only this user's records; null (or below one) reads every user's
     * @return \Generator<int, list<array<string, mixed>>>
     */
    public function getDataInBatchesWithAllLanguages(
        int $dataTableId,
        ?int $userId = null,
        bool $excludeDeleted = true,
        int $batchSize = 500,
    ): \Generator {
        $ownerScope = $userId !== null && $userId > 0 ? DataQuery::OWNER_USER : DataQuery::OWNER_ANY;
        yield from $this->engine->batches(new DataQuery(
            tableId: $dataTableId,
            ownerScope: $ownerScope,
            userId: $ownerScope === DataQuery::OWNER_USER ? $userId : null,
            limit: null,
            excludeDeleted: $excludeDeleted,
            languageId: DataQuery::NO_LANGUAGE,
            allLanguages: true,
            timezone: $this->cmsPreferenceService->getDefaultTimezoneCode(),
        ), $batchSize);
    }

    /**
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
        yield from $this->engine->batches(new DataQuery(
            tableId: $dataTableId,
            ownerScope: DataQuery::OWNER_GROUPS,
            userId: $currentUserId,
            limit: null,
            excludeDeleted: $excludeDeleted,
            languageId: $languageId,
            timezone: $this->cmsPreferenceService->getDefaultTimezoneCode(),
            analysis: $analysis,
        ), $batchSize);
    }

    /**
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
        if ($filter !== '') {
            return $dbFirst ? [] : [];
        }

        $resolvedUserId = $userId;
        if ($resolvedUserId === null) {
            if ($ownEntriesOnly) {
                $currentUser = $this->userContextService->getCurrentUser();
                if ($currentUser === null) {
                    return [];
                }
                $resolvedUserId = (int) $currentUser->getId();
            } else {
                $resolvedUserId = -1;
            }
        }

        $ownerScope = $resolvedUserId > 0 ? DataQuery::OWNER_USER : DataQuery::OWNER_ANY;
        $rows = $this->rows(new DataQuery(
            tableId: $dataTableId,
            ownerScope: $ownerScope,
            userId: $ownerScope === DataQuery::OWNER_USER ? $resolvedUserId : null,
            limit: null,
            excludeDeleted: $excludeDeleted,
            languageId: DataQuery::NO_LANGUAGE,
            allLanguages: true,
            timezone: $this->cmsPreferenceService->getDefaultTimezoneCode(),
        ));

        if ($dbFirst) {
            return isset($rows[0]) ? $rows[0] : [];
        }

        return $rows;
    }
}

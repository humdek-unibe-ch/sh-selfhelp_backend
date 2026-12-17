<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataService;
use App\Service\Core\BaseService;
use App\Service\Sync\ClockBoundaries;
use Psr\Clock\ClockInterface;

/**
 * The cache of the rendered parts of a page: the data tables a page reads (they scope its cache entries, so a
 * save on a table retires them) and the entry that never outlives the clock.
 */
class PageRenderCache extends BaseService
{
    public function __construct(
        private readonly CacheService $cache,
        private readonly ClockBoundaries $clockBoundaries,
        private readonly DataService $dataService,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Cached value that never outlives the clock: the entry stores the moment time next changes its
     * result, and an entry past that moment is dropped and built again. The moment also reaches the
     * scope around the call, so a cache hit reports it just as a build does.
     *
     * @param callable(): mixed $compute
     */
    public function rememberUntilClockChanges(CacheService $cache, string $key, callable $compute): mixed
    {
        $value = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $envelope = $cache->getItem($key, function () use ($compute): array {
                $built = $this->clockBoundaries->collect($compute);

                return ['value' => $built['value'], 'valid_until' => $built['valid_until']];
            });

            $until = $envelope['valid_until'];
            if ($attempt === 0 && $until !== null && $until <= $this->clock->now()->getTimestamp()) {
                $cache->invalidateItem($key);
                continue;
            }

            $this->clockBoundaries->note($until);
            $value = $envelope['value'];
            break;
        }

        return $value;
    }

    /**
     * Extract data table dependencies from sections (with caching)
     *
     * @param list<array<string, mixed>> $flatSections Flat sections array from repository
     * @param int $pageId The page ID for caching key
     * @return array<int, array{has_current_user_config: bool, has_global_config: bool}> Associative array with data table IDs as keys and config info as values
     */
    public function extractDataTableDependencies(array $flatSections, int $pageId): array
    {
        $cacheKey = "page_data_table_deps_{$pageId}";

        return $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
            ->getList($cacheKey, function () use ($flatSections) {
                /** @var array<int, array{has_current_user_config: bool, has_global_config: bool}> $dataTableConfigs */
                $dataTableConfigs = [];

                foreach ($flatSections as $section) {
                    if (isset($section['data_config'])) {
                        // Parse data_config as JSON string to array
                        $dataConfigArray = is_string($section['data_config'])
                            ? json_decode($section['data_config'], true)
                            : $section['data_config'];

                        if (is_array($dataConfigArray)) {
                            // data_config is an array of configuration objects, process each one
                            foreach ($dataConfigArray as $config) {
                                if (is_array($config) && isset($config['table'])) {
                                    $tableName = $this->asString($config['table']);

                                    // Get data table by name to get its ID
                                    try {
                                        $dataTable = $this->dataService->getDataTableByName($tableName);
                                        if ($dataTable) {
                                            $dataTableId = (int) $dataTable->getId();
                                            $currentUser = $config['current_user'] ?? true; // Default to true

                                            // If we haven't seen this data table before, initialize it
                                            if (!isset($dataTableConfigs[$dataTableId])) {
                                                $dataTableConfigs[$dataTableId] = [
                                                    'has_current_user_config' => false,
                                                    'has_global_config' => false
                                                ];
                                            }

                                            // Track if this table has current_user configurations
                                            if ($currentUser) {
                                                $dataTableConfigs[$dataTableId]['has_current_user_config'] = true;
                                            } else {
                                                $dataTableConfigs[$dataTableId]['has_global_config'] = true;
                                            }
                                        }
                                    } catch (\Exception $e) {
                                        // If there's an error getting the data table, continue without it
                                        // This prevents cache failures due to missing/invalid data tables
                                    }
                                }
                            }
                        }
                    }
                }

                // A list (entry-form-list, data-view) is not registered: its rows are read after the page cache
                // (rule 3.6b), so a saved record does not touch the cached page.
                //
                // A record form (form-record) prefills the person's own record from the table named after the
                // section, and the prefill carries the record's version: a save names that version and is
                // refused when it is old. So a cached prefill has to go with the record it shows.
                foreach ($flatSections as $section) {
                    $rawSectionId = $section['id'] ?? null;
                    $sectionId = is_numeric($rawSectionId) ? (int) $rawSectionId : 0;
                    if ($sectionId <= 0 || ($section['style_name'] ?? null) !== StyleNames::STYLE_FORM_RECORD) {
                        continue;
                    }
                    try {
                        $ownTable = $this->dataService->getDataTableByName((string) $sectionId);
                    } catch (\Exception) {
                        // A table that cannot be read cannot be a dependency; the page still renders.
                        $ownTable = null;
                    }
                    if ($ownTable !== null) {
                        $this->registerOwnRecordsDependency($dataTableConfigs, (int) $ownTable->getId());
                    }
                }

                return $dataTableConfigs;
            });
    }

    /**
     * Note that a page shows the person's own records of a data table: the cached page is scoped to the table and to
     * the person.
     *
     * @param array<int, array{has_current_user_config: bool, has_global_config: bool}> $dataTableConfigs
     */
    private function registerOwnRecordsDependency(array &$dataTableConfigs, int $dataTableId): void
    {
        $dataTableConfigs[$dataTableId] ??= ['has_current_user_config' => false, 'has_global_config' => false];
        $dataTableConfigs[$dataTableId]['has_current_user_config'] = true;
    }

    /**
     * The page cache scoped by every data table the page reads: a table everyone sees scopes the entry to the
     * table, a table of the person's own records scopes it to the table and to the person, so a save on the
     * table retires the entry.
     *
     * @param array<int, array{has_current_user_config: bool, has_global_config: bool}> $dataTableConfigs from {@see extractDataTableDependencies()}
     */
    public function withDataTableScopes(CacheService $cache, array $dataTableConfigs, int $userId): CacheService
    {
        foreach ($dataTableConfigs as $dataTableId => $config) {
            // Always add data table scope for global configs (current_user: false)
            if ($config['has_global_config']) {
                $cache = $cache->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $dataTableId);
            }

            // For user-specific configs (current_user: true), add user-data-table combined scope
            if ($config['has_current_user_config']) {
                $cache = $cache
                    ->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $dataTableId)
                    ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
            }
        }

        return $cache;
    }
}

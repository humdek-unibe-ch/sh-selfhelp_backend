<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

use App\Entity\DataCell;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one reader of the generic data store (`data_tables`, `data_cols`,
 * `data_rows`, `data_cells`).
 *
 * How a read runs:
 *  1. The columns of the table are read (key, id, declared value type).
 *  2. One query selects the candidate record ids: the table, the owner scope,
 *     the deleted rows, the filters, the search and the sort. Each column that
 *     a filter, search or sort uses is reached by a primary-key lookup of its
 *     cell; no pivot over the table is built.
 *  3. The page of ids is cut (LIMIT/OFFSET) before any cell is read.
 *  4. The cells of that page, for the projected columns only, are read and
 *     placed into rows.
 *
 * Semantics (frozen, tested in FormListQueryTest):
 *  - Language: a cell in the requested language wins; a missing one falls back
 *    to the cell without a language (`language_key` 0, {@see DataCell::NO_LANGUAGE_KEY}), then
 *    to the effective default language (the CMS setting, else the language
 *    with the lowest id; {@see TranslationResolver::chain()}). A cell is missing
 *    when it holds no text (NULL or empty, the meaning of "empty" in
 *    {@see DataFilter}); a stored empty text is still returned when no language
 *    of the chain holds a value, so a blank record value stays blank. A read
 *    without a language starts at the cell without a language. Filter, sort,
 *    search and the values of a row follow this one order. The legacy
 *    procedures returned the larger of the two texts when both existed; that
 *    is corrected here.
 *  - Types: comparisons and sorting read the text of a cell as the column's
 *    declared type (text, number, date, datetime, boolean). A value that cannot
 *    be read as that type is treated like a missing one and sorts last.
 *  - Missing, empty and null: see {@see DataFilter}.
 *  - Order: the requested sort keys, then the record id (same direction as the
 *    first key). Without a sort the order is the record id ascending.
 *  - Owner scope: OWNER_USER with no user matches nothing.
 *  - Deleted: soft-deleted records (trigger type `deleted`) are left out unless
 *    the query keeps them.
 *
 * Results are cached per table: any write to the table bumps the table scope,
 * so a cached page never outlives a change of its data. The effective default
 * language id is part of every cache key, so a preference change cannot serve
 * a stale fallback. Queries that depend on group grants are not cached.
 *
 * The parts: {@see DataQueryPlanner} builds the plan of a read, {@see DataQueryExpressions}
 * turns columns, filters and search into SQL, {@see DataQueryHydrator} places the cells of a
 * page into rows and {@see DataQueryAggregator} runs the aggregations. This class keeps the
 * entry points (`run`, `count`, `facet`, `first`, `batches`, `aggregate`, `compile`) and the cache.
 */
class DataQueryEngine extends BaseService
{
    /** Part of every cache key; raise it when the shape of a cached result changes. */
    private const ENGINE_VERSION = 5; // 5: L → cell without a language → effective-default cell fallback (language_key), an empty cell falls through

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheService $cache,
        private readonly TranslationResolver $translationResolver,
        private readonly DataQueryPlanner $planner,
        private readonly DataQueryExpressions $expressions,
        private readonly DataQueryHydrator $hydrator,
        private readonly DataQueryAggregator $aggregator,
    ) {
    }

    /**
     * Run a query and return its rows (and the total when asked for).
     */
    public function run(DataQuery $query): DataQueryResult
    {
        // The default language is read once: it fixes the cache key and the language chain of this read.
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $chain = $this->planner->languageChain($query, $defaultLanguageId);

        if ($query->ownerScope === DataQuery::OWNER_GROUPS) {
            return $this->execute($query, $chain);
        }

        $key = 'dq_' . self::ENGINE_VERSION . '_' . sha1(serialize($query) . $this->cacheKeyDefaultSuffix($defaultLanguageId));
        /** @var array{rows: list<array<string, mixed>>, total: int|null} $cached */
        $cached = $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $query->tableId)
            ->getList($key, function () use ($query, $chain): array {
                $result = $this->execute($query, $chain);

                return ['rows' => $result->rows, 'total' => $result->total];
            });

        return new DataQueryResult($cached['rows'], $cached['total']);
    }

    /**
     * Number of records the query matches, ignoring its page window.
     */
    public function count(DataQuery $query): int
    {
        return $this->countWithChain($query, $this->planner->languageChain($query));
    }

    /**
     * @param list<int> $chain languages a cell is read from, in order
     */
    private function countWithChain(DataQuery $query, array $chain): int
    {
        $columns = $this->columnsFor($query);
        $plan = $this->planner->plan($query, $columns, forCount: true, chain: $chain);
        $sql = 'SELECT COUNT(*) FROM data_rows r' . $plan->joinSql() . ' WHERE ' . $plan->whereSql();

        return $this->asInt($this->connection()->fetchOne($sql, $plan->params, $plan->types));
    }

    /**
     * The values one column holds in the records the query matches, most
     * frequent first, with the number of records that hold each. Empty values
     * are left out. Filters, search and the owner scope of the query apply, so
     * a visitor is only ever offered values of records the visitor may see.
     *
     * @return list<array{value: string, count: int}>
     */
    public function facet(DataQuery $query, string $column, int $limit = 50): array
    {
        $limit = max(1, min($limit, DataQueryLimits::MAX_LIST_VALUES));
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $chain = $this->planner->languageChain($query, $defaultLanguageId);
        $key = 'dqf_' . self::ENGINE_VERSION . '_' . sha1(serialize([$query, $column, $limit]) . $this->cacheKeyDefaultSuffix($defaultLanguageId));
        $compute = function () use ($query, $column, $limit, $chain): array {
            $columns = $this->columnsFor($query);
            if (!isset($columns[$column])) {
                throw new DataQueryException(sprintf('Unknown column "%s".', $column));
            }
            $plan = $this->planner->plan($query, $columns, forCount: true, chain: $chain);
            $expression = $this->expressions->cellText($plan, $columns[$column]['id']);
            $sql = 'SELECT ' . $expression . ' AS facet_value, COUNT(DISTINCT r.id) AS facet_count FROM data_rows r'
                . $plan->joinSql() . ' WHERE ' . $plan->whereSql() . ' AND ' . $expression . " <> ''"
                . ' GROUP BY facet_value ORDER BY facet_count DESC, facet_value ASC LIMIT ' . $limit;

            $values = [];
            foreach ($this->connection()->fetchAllAssociative($sql, $plan->params, $plan->types) as $row) {
                $values[] = ['value' => $this->asString($row['facet_value']), 'count' => $this->asInt($row['facet_count'])];
            }

            return $values;
        };

        if ($query->ownerScope === DataQuery::OWNER_GROUPS) {
            return $compute();
        }

        /** @var list<array{value: string, count: int}> $values */
        $values = $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $query->tableId)
            ->getList($key, $compute);

        return $values;
    }

    /**
     * Group the records a query matches and compute numbers per group (contract C17,
     * {@see AggregateSpec}): counts, sums, averages, minimums and maximums, optionally per value of
     * up to two columns and per calendar period of a date column.
     *
     * The records are the ones `run()` would read: the same table, owner scope, deleted records,
     * filters and search (the sort and the page window do not apply). The answer is typed values,
     * never raw rows: numbers are `int` or `float`, a yes/no column is `bool`, a date is
     * `YYYY-MM-DD`, a date with time is `YYYY-MM-DD HH:MM:SS` (UTC); `null` stands for "no value".
     * A cell that cannot be read as the type of its column counts as no value, like in a filter.
     * Rows are ordered by the group values, values missing last. The result is not cached; a caller
     * that asks often keeps it in a cache category of its own.
     *
     * @return list<array<string, mixed>> one row per group: the group-by keys, the bucket under the key of its column, then the metrics under their names
     *
     * @throws \InvalidArgumentException when the spec does not fit the columns of the table (unknown column, `sum` of a text column, ...)
     * @throws DataQueryException when the query itself is invalid or the data has more groups than `maxGroups`
     */
    public function aggregate(DataQuery $query, AggregateSpec $spec): array
    {
        return $this->aggregator->aggregate($query, $spec, $this->columnsFor($query));
    }

    /**
     * The first row of the query, or null.
     *
     * @return array<string, mixed>|null
     */
    public function first(DataQuery $query): ?array
    {
        $result = $this->run($query->withPage(1, 0));

        return $result->rows[0] ?? null;
    }

    /**
     * Read every matching record in stable batches, without collecting them in
     * memory first. Used by exports and background jobs. Without sort keys the
     * batches follow the record id (keyset), so records written meanwhile never
     * shift a batch; with sort keys they follow the sort and the record id.
     *
     * @return \Generator<int, list<array<string, mixed>>>
     */
    public function batches(DataQuery $query, int $batchSize = 500): \Generator
    {
        $batchSize = max(1, min($batchSize, DataQueryLimits::MAX_BATCH_SIZE));
        // One language chain for every batch of the export: the default language is read once.
        $chain = $this->planner->languageChain($query);

        if ($query->sorts === []) {
            $lastId = 0;
            while (true) {
                $window = new DataQuery(
                    tableId: $query->tableId,
                    ownerScope: $query->ownerScope,
                    userId: $query->userId,
                    filter: new DataFilterGroup(DataFilterGroup::MODE_AND, [
                        $query->filter,
                        new DataFilter('record_id', DataFilter::OP_GT, $lastId),
                    ]),
                    search: $query->search,
                    sorts: [],
                    limit: $batchSize,
                    offset: 0,
                    columns: $query->columns,
                    excludeDeleted: $query->excludeDeleted,
                    languageId: $query->languageId,
                    allLanguages: $query->allLanguages,
                    timezone: $query->timezone,
                    withTotal: false,
                    optionalColumns: $query->optionalColumns,
                    analysis: $query->analysis,
                );
                $rows = $this->execute($window, $chain)->rows;
                if ($rows === []) {
                    return;
                }
                yield $rows;

                $ids = array_map(fn (array $row): int => $this->asInt($row['record_id']), $rows);
                $lastId = max($ids);
                if (count(array_unique($ids)) < $batchSize) {
                    return;
                }
            }
        }

        $offset = $query->offset;
        while (true) {
            $rows = $this->execute($query->withPage($batchSize, $offset), $chain)->rows;
            if ($rows === []) {
                return;
            }
            yield $rows;
            $offset += $batchSize;
            if (count(array_unique(array_map(fn (array $row): int => $this->asInt($row['record_id']), $rows))) < $batchSize) {
                return;
            }
        }
    }

    /**
     * Columns of a table keyed by `field_key`: id and declared value type.
     *
     * @return array<string, array{id: int, type: string}>
     */
    public function columnsOf(int $tableId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.id, c.field_key, lv.lookup_code AS value_type'
            . ' FROM data_cols c LEFT JOIN lookups lv ON lv.id = c.id_value_type'
            . ' WHERE c.id_data_tables = :table AND c.field_key IS NOT NULL AND c.deleted_at IS NULL ORDER BY c.id',
            ['table' => $tableId],
            ['table' => ParameterType::INTEGER],
        );

        $columns = [];
        foreach ($rows as $row) {
            $type = is_string($row['value_type'] ?? null) ? $row['value_type'] : LookupService::DATA_COL_VALUE_TYPES_TEXT;
            $columns[$this->asString($row['field_key'])] = ['id' => $this->asInt($row['id']), 'type' => $type];
        }

        return $columns;
    }

    /**
     * The columns a query is planned against: the stored ones, plus the optional
     * ones nobody has stored yet. Those have no `data_cols` row (id 0) and so no
     * cells: they read as empty, never as an error, and a filter, a search or a
     * sort on them simply finds nothing to match.
     *
     * @return array<string, array{id: int, type: string}>
     */
    private function columnsFor(DataQuery $query): array
    {
        $columns = $this->columnsOf($query->tableId);
        foreach ($query->optionalColumns as $key => $type) {
            if (!isset($columns[$key])) {
                $columns[$key] = ['id' => 0, 'type' => $type];
            }
        }

        return $columns;
    }

    /**
     * The SQL and parameters of the candidate-id query, for query-plan evidence
     * and tests. Nothing is executed.
     *
     * Author-time checks pass the columns the table WILL have (the inputs of its
     * form that were never submitted have no `data_cols` row yet), so a filter on
     * them is validated before the first record exists. The SQL of such a query
     * is only checked, never run.
     *
     * @param array<string, array{id: int, type: string}>|null $columns columns to plan against instead of the stored ones
     * @return array{sql: string, params: array<string, mixed>}
     */
    public function compile(DataQuery $query, ?array $columns = null): array
    {
        $columns ??= $this->columnsOf($query->tableId);
        $plan = $this->planner->plan($query, $columns, forCount: false);

        return ['sql' => $this->candidateSql($query, $plan), 'params' => $plan->params];
    }

    /**
     * @param list<int>|null $chain languages a cell is read from, in order; read from the default language when null
     */
    private function execute(DataQuery $query, ?array $chain = null): DataQueryResult
    {
        $columns = $this->columnsFor($query);
        $plan = $this->planner->plan($query, $columns, forCount: false, chain: $chain);

        $idValues = $this->connection()->fetchFirstColumn($this->candidateSql($query, $plan), $plan->params, $plan->types);
        $ids = array_map(fn (mixed $id): int => $this->asInt($id), $idValues);

        $total = null;
        if ($query->withTotal) {
            $total = $this->countWithChain($query, $plan->chain);
        }

        return new DataQueryResult($this->hydrator->hydrate($query, $ids, $columns, $plan->chain), $total);
    }

    private function candidateSql(DataQuery $query, QueryPlan $plan): string
    {
        $sql = 'SELECT r.id FROM data_rows r' . $plan->joinSql() . ' WHERE ' . $plan->whereSql() . ' ORDER BY ' . implode(', ', $plan->orderBy);
        if ($query->limit !== null) {
            $sql .= ' LIMIT ' . max(0, $query->limit) . ' OFFSET ' . max(0, $query->offset);
        }

        return $sql;
    }

    /** Suffix so a cached result is never reused after the effective default language changes. */
    private function cacheKeyDefaultSuffix(int $defaultLanguageId): string
    {
        return '|d:' . $defaultLanguageId;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

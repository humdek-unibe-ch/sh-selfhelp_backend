<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

use App\Entity\Language;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\DeletedFilter;
use App\Service\Core\LookupService;
use Doctrine\DBAL\ArrayParameterType;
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
 *    to the language-independent cell ({@see Language::INDEPENDENT_ID}), then
 *    to the effective default language (the CMS setting, else the real language
 *    with the lowest id; {@see TranslationResolver::chain()}). A cell is missing
 *    when it holds no text (NULL or empty, the meaning of "empty" in
 *    {@see DataFilter}); a stored empty text is still returned when no language
 *    of the chain holds a value, so a blank record value stays blank. A read
 *    without a language starts at the language-independent cell. Filter, sort,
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
 */
class DataQueryEngine extends BaseService
{
    /** Part of every cache key; raise it when the shape of a cached result changes. */
    private const ENGINE_VERSION = 4; // 4: L → independent → effective-default cell fallback, an empty cell falls through

    /** Row fields a filter or sort may name besides the table's columns. */
    private const ROW_FIELDS = [
        'record_id' => ['expr' => 'r.id', 'type' => 'number'],
        'id_users' => ['expr' => 'r.id_users', 'type' => 'number'],
        'id_action_trigger_types' => ['expr' => 'r.id_action_trigger_types', 'type' => 'number'],
        'entry_date' => ['expr' => 'r.`timestamp`', 'type' => 'datetime'],
        'user_name' => ['expr' => '(SELECT u.`name` FROM users u WHERE u.id = r.id_users)', 'type' => 'text'],
        'user_code' => ['expr' => '(SELECT MIN(vc.code) FROM validation_codes vc WHERE vc.id_users = r.id_users)', 'type' => 'text'],
        'triggerType' => ['expr' => '(SELECT l.lookup_code FROM lookups l WHERE l.id = r.id_action_trigger_types)', 'type' => 'text'],
    ];

    private const LIKE_ESCAPE = " ESCAPE '\\\\'";

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupService $lookupService,
        private readonly CacheService $cache,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /**
     * Run a query and return its rows (and the total when asked for).
     */
    public function run(DataQuery $query): DataQueryResult
    {
        // The default language is read once: it fixes the cache key and the language chain of this read.
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $chain = $this->languageChain($query, $defaultLanguageId);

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
        return $this->countWithChain($query, $this->languageChain($query));
    }

    /**
     * @param list<int> $chain languages a cell is read from, in order
     */
    private function countWithChain(DataQuery $query, array $chain): int
    {
        $columns = $this->columnsFor($query);
        $plan = $this->plan($query, $columns, forCount: true, chain: $chain);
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
        $chain = $this->languageChain($query, $defaultLanguageId);
        $key = 'dqf_' . self::ENGINE_VERSION . '_' . sha1(serialize([$query, $column, $limit]) . $this->cacheKeyDefaultSuffix($defaultLanguageId));
        $compute = function () use ($query, $column, $limit, $chain): array {
            $columns = $this->columnsFor($query);
            if (!isset($columns[$column])) {
                throw new DataQueryException(sprintf('Unknown column "%s".', $column));
            }
            $plan = $this->plan($query, $columns, forCount: true, chain: $chain);
            $expression = $this->cellText($plan, $columns[$column]['id']);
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
        $columns = $this->columnsFor($query);
        $this->assertAggregateSpecFits($spec, $columns);

        $plan = $this->plan($query, $columns, forCount: true);

        /** @var array<string, array{key: string, type: string}> $groups alias => the key it is shown under, and its value type */
        $groups = [];
        $select = [];
        foreach ($spec->groupBy as $index => $key) {
            $ref = $this->reference($key, $plan, $columns);
            $select[] = $this->aggregateOperand($ref) . ' AS g' . $index;
            $groups['g' . $index] = ['key' => $key, 'type' => $ref['type']];
        }
        if ($spec->dateBucket !== null) {
            $ref = $this->reference($spec->dateBucket['column'], $plan, $columns);
            $typed = $this->aggregateOperand($ref);
            $select[] = $this->bucketExpression($typed, $spec->dateBucket['unit']) . ' AS gb';
            $groups['gb'] = ['key' => $spec->dateBucket['column'], 'type' => LookupService::DATA_COL_VALUE_TYPES_DATE];
            // A record without a readable date belongs to no period.
            $plan->where[] = '(' . $typed . ' IS NOT NULL)';
        }

        /** @var list<string> $metricTypes the value type of each metric's column (text for a plain count) */
        $metricTypes = [];
        foreach ($spec->metrics as $index => $metric) {
            $type = LookupService::DATA_COL_VALUE_TYPES_NUMBER;
            if ($metric['column'] === null) {
                $select[] = 'COUNT(*) AS m' . $index;
            } else {
                $ref = $this->reference($metric['column'], $plan, $columns);
                $type = $ref['type'];
                $select[] = strtoupper($metric['fn']) . '(' . $this->aggregateOperand($ref) . ') AS m' . $index;
            }
            $metricTypes[$index] = $type;
        }

        $sql = 'SELECT ' . implode(', ', $select) . ' FROM data_rows r' . $plan->joinSql() . ' WHERE ' . $plan->whereSql();
        if ($groups !== []) {
            $order = [];
            foreach (array_keys($groups) as $alias) {
                $order[] = '(' . $alias . ' IS NULL) ASC';
                $order[] = $alias . ' ASC';
            }
            // One more than allowed, so that "too many" can be told from "exactly the limit".
            $sql .= ' GROUP BY ' . implode(', ', array_keys($groups)) . ' ORDER BY ' . implode(', ', $order)
                . ' LIMIT ' . ($spec->maxGroups + 1);
        }

        $rows = $this->connection()->fetchAllAssociative($sql, $plan->params, $plan->types);
        if (count($rows) > $spec->maxGroups) {
            throw new DataQueryException(
                sprintf('The aggregation has more than %d groups; group by less or raise maxGroups (at most %d).', $spec->maxGroups, AggregateSpec::MAX_GROUPS_LIMIT),
                ['max_groups' => $spec->maxGroups]
            );
        }

        $result = [];
        foreach ($rows as $row) {
            $out = [];
            foreach ($groups as $alias => $group) {
                $out[$group['key']] = $this->aggregateValue($row[$alias] ?? null, $group['type']);
            }
            foreach ($spec->metrics as $index => $metric) {
                $value = $row['m' . $index] ?? null;
                $out[$metric['as']] = match ($metric['fn']) {
                    AggregateSpec::FN_COUNT => $this->asInt($value),
                    AggregateSpec::FN_AVG => $value === null ? null : (float) $this->asString($value),
                    AggregateSpec::FN_SUM => $this->numberOf($value),
                    default => $this->aggregateValue($value, $metricTypes[$index]),
                };
            }
            $result[] = $out;
        }

        return $result;
    }

    /**
     * Check an aggregation spec against the columns of the table.
     *
     * @param array<string, array{id: int, type: string}> $columns
     *
     * @throws \InvalidArgumentException
     */
    private function assertAggregateSpecFits(AggregateSpec $spec, array $columns): void
    {
        $typeOf = function (string $key) use ($columns): string {
            if (isset(self::ROW_FIELDS[$key])) {
                return self::ROW_FIELDS[$key]['type'];
            }
            if (isset($columns[$key])) {
                return $columns[$key]['type'];
            }

            throw new \InvalidArgumentException(sprintf('Unknown column "%s".', $key));
        };

        foreach ($spec->groupBy as $key) {
            $typeOf($key);
        }

        if ($spec->dateBucket !== null) {
            $type = $typeOf($spec->dateBucket['column']);
            if (!in_array($type, [LookupService::DATA_COL_VALUE_TYPES_DATE, LookupService::DATA_COL_VALUE_TYPES_DATETIME], true)) {
                throw new \InvalidArgumentException(sprintf('The date bucket needs a date or date-time column; "%s" is %s.', $spec->dateBucket['column'], $type));
            }
        }

        foreach ($spec->metrics as $metric) {
            if ($metric['column'] === null) {
                continue;
            }
            $type = $typeOf($metric['column']);
            $allowed = match ($metric['fn']) {
                AggregateSpec::FN_SUM, AggregateSpec::FN_AVG => [LookupService::DATA_COL_VALUE_TYPES_NUMBER],
                AggregateSpec::FN_MIN, AggregateSpec::FN_MAX => [
                    LookupService::DATA_COL_VALUE_TYPES_NUMBER,
                    LookupService::DATA_COL_VALUE_TYPES_DATE,
                    LookupService::DATA_COL_VALUE_TYPES_DATETIME,
                ],
                default => null,
            };
            if ($allowed !== null && !in_array($type, $allowed, true)) {
                throw new \InvalidArgumentException(sprintf(
                    '"%s" needs a column of type %s; "%s" is %s.',
                    $metric['fn'],
                    implode(', ', $allowed),
                    $metric['column'],
                    $type
                ));
            }
        }
    }

    /**
     * The value of a column as an aggregation reads it: the typed value (NULL when missing or
     * unreadable). For grouping and counting, text is trimmed and empty text is "no value".
     *
     * @param array{text: string, type: string, system: bool} $ref
     */
    private function aggregateOperand(array $ref): string
    {
        $this->assertKnownType($ref['type']);
        $textual = in_array($ref['type'], [LookupService::DATA_COL_VALUE_TYPES_TEXT, LookupService::DATA_COL_VALUE_TYPES_FILE], true);
        if ($textual) {
            return 'NULLIF(TRIM(' . $ref['text'] . "), '')";
        }

        // A system field is already typed; a cell is text that is read as the declared type.
        return $ref['system'] ? $ref['text'] : $this->typedExpression($ref['text'], $ref['type']);
    }

    /**
     * The first day of the calendar period (UTC) that a typed date or datetime falls into.
     */
    private function bucketExpression(string $typed, string $unit): string
    {
        $day = 'DATE(' . $typed . ')';

        return match ($unit) {
            AggregateSpec::UNIT_DAY => $day,
            AggregateSpec::UNIT_WEEK => 'DATE_SUB(' . $day . ', INTERVAL WEEKDAY(' . $day . ') DAY)',
            AggregateSpec::UNIT_MONTH => 'DATE_SUB(' . $day . ', INTERVAL (DAYOFMONTH(' . $day . ') - 1) DAY)',
            AggregateSpec::UNIT_YEAR => 'MAKEDATE(YEAR(' . $day . '), 1)',
            default => throw new \InvalidArgumentException(sprintf('Unknown date bucket unit "%s".', $unit)),
        };
    }

    /**
     * A value from an aggregation row as the PHP value its type names.
     */
    private function aggregateValue(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            LookupService::DATA_COL_VALUE_TYPES_NUMBER => $this->numberOf($value),
            LookupService::DATA_COL_VALUE_TYPES_BOOLEAN => $this->asInt($value) === 1,
            default => $this->asString($value),
        };
    }

    /**
     * A SQL decimal as `int` when it has no fraction, else `float`; null stays null.
     */
    private function numberOf(mixed $value): int|float|null
    {
        if ($value === null) {
            return null;
        }

        $text = $this->asString($value);
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }
        if (preg_match('/^-?[0-9]{1,18}$/D', $text) === 1) {
            return (int) $text;
        }

        return (float) $text;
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
        $chain = $this->languageChain($query);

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
     * Whether a name is a row field (`record_id`, `entry_date`, ...) rather
     * than a column of the table.
     */
    public static function isRowField(string $name): bool
    {
        return isset(self::ROW_FIELDS[$name]);
    }

    /**
     * The row fields a filter or sort may name besides the columns, with their value types.
     *
     * @return array<string, string> field name => value type
     */
    public static function rowFields(): array
    {
        return array_map(static fn (array $definition): string => $definition['type'], self::ROW_FIELDS);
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
        $plan = $this->plan($query, $columns, forCount: false);

        return ['sql' => $this->candidateSql($query, $plan), 'params' => $plan->params];
    }

    // -- execution ----------------------------------------------------------------

    /**
     * @param list<int>|null $chain languages a cell is read from, in order; read from the default language when null
     */
    private function execute(DataQuery $query, ?array $chain = null): DataQueryResult
    {
        $columns = $this->columnsFor($query);
        $plan = $this->plan($query, $columns, forCount: false, chain: $chain);

        $idValues = $this->connection()->fetchFirstColumn($this->candidateSql($query, $plan), $plan->params, $plan->types);
        $ids = array_map(fn (mixed $id): int => $this->asInt($id), $idValues);

        $total = null;
        if ($query->withTotal) {
            $total = $this->countWithChain($query, $plan->chain);
        }

        return new DataQueryResult($this->hydrate($query, $ids, $columns, $plan->chain), $total);
    }

    private function candidateSql(DataQuery $query, QueryPlan $plan): string
    {
        $sql = 'SELECT r.id FROM data_rows r' . $plan->joinSql() . ' WHERE ' . $plan->whereSql() . ' ORDER BY ' . implode(', ', $plan->orderBy);
        if ($query->limit !== null) {
            $sql .= ' LIMIT ' . max(0, $query->limit) . ' OFFSET ' . max(0, $query->offset);
        }

        return $sql;
    }

    // -- planning -----------------------------------------------------------------

    /**
     * @param array<string, array{id: int, type: string}> $columns
     * @param list<int>|null $chain languages a cell is read from, in order; read from the default language when null
     */
    private function plan(DataQuery $query, array $columns, bool $forCount, ?array $chain = null): QueryPlan
    {
        $this->assertBounds($query);

        $plan = new QueryPlan($query->timezone, $chain ?? $this->languageChain($query));
        $plan->where[] = 'r.id_data_tables = ' . $plan->bind($query->tableId, ParameterType::INTEGER);

        $this->addOwnerScope($plan, $query);

        if ($query->excludeDeleted) {
            // Contract C3: the deletion marker is `deleted_at`; this is the one place the readers of the store check it.
            $plan->where[] = DeletedFilter::Exclude->sql('r');
        }

        // An analysis read (data browser, export) leaves out the records of test users (C11) and the excluded
        // records (C12) unless the caller asked for them. Every other read passes no scope and sees everything.
        if ($query->analysis !== null) {
            if (!$query->analysis->includeTest) {
                $plan->where[] = 'NOT EXISTS (SELECT 1 FROM users tu WHERE tu.id = r.id_users AND tu.is_test = 1)';
            }
            if (!$query->analysis->includeExcluded) {
                $plan->where[] = 'r.excluded_at IS NULL';
            }
        }

        $nodes = 0;
        if (!$query->filter->isEmpty()) {
            $plan->where[] = $this->groupSql($query->filter, $plan, $columns, 1, $nodes);
        }

        if ($query->search !== null) {
            $plan->where[] = $this->searchSql($query->search, $plan, $columns);
        }

        if (!$forCount) {
            $this->addSorts($plan, $query, $columns);
        }

        return $plan;
    }

    private function assertBounds(DataQuery $query): void
    {
        if ($query->limit !== null && ($query->limit < 0 || $query->offset < 0)) {
            throw new DataQueryException('The page window must not be negative.');
        }
        if (count($query->sorts) > DataQueryLimits::MAX_SORTS) {
            throw new DataQueryException(sprintf('At most %d sort keys are allowed.', DataQueryLimits::MAX_SORTS));
        }
        if ($query->columns !== null && count($query->columns) > DataQueryLimits::MAX_PROJECTED_COLUMNS) {
            throw new DataQueryException(sprintf('At most %d columns can be read at once.', DataQueryLimits::MAX_PROJECTED_COLUMNS));
        }
    }

    private function effectiveLanguage(DataQuery $query): int
    {
        return $query->languageId > 0 ? $query->languageId : Language::INDEPENDENT_ID;
    }

    /**
     * The languages a cell is read from, in order: the requested language, the
     * language-independent row, the effective default language. A read without
     * a language starts at the language-independent row.
     *
     * @return list<int>
     */
    private function languageChain(DataQuery $query, ?int $defaultLanguageId = null): array
    {
        return TranslationResolver::chainFor(
            $this->effectiveLanguage($query),
            $defaultLanguageId ?? $this->translationResolver->effectiveDefaultLanguageId(),
            withIndependent: true,
        );
    }

    /** Suffix so a cached result is never reused after the effective default language changes. */
    private function cacheKeyDefaultSuffix(int $defaultLanguageId): string
    {
        return '|d:' . $defaultLanguageId;
    }

    private function addOwnerScope(QueryPlan $plan, DataQuery $query): void
    {
        if ($query->ownerScope === DataQuery::OWNER_ANY) {
            return;
        }

        $userId = $query->userId;
        if ($userId === null || $userId <= 0) {
            // Own-only reads without a signed-in user match nothing.
            $plan->where[] = '1 = 0';

            return;
        }

        if ($query->ownerScope === DataQuery::OWNER_USER) {
            $plan->where[] = 'r.id_users = ' . $plan->bind($userId, ParameterType::INTEGER);

            return;
        }

        if ($query->ownerScope !== DataQuery::OWNER_GROUPS) {
            throw new DataQueryException('Unknown owner scope.');
        }

        $groupType = $this->lookupService->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_GROUP);
        if ($groupType === null) {
            $plan->where[] = '1 = 0';

            return;
        }
        $plan->where[] = 'r.id_users IN (SELECT ug.id_users FROM rel_groups_users ug WHERE ug.id_groups IN ('
            . 'SELECT rda.resource_id FROM role_data_access rda'
            . ' INNER JOIN rel_roles_users ur ON ur.id_roles = rda.id_roles'
            . ' INNER JOIN roles rr ON rr.id = rda.id_roles AND rr.deleted_at IS NULL'
            . ' INNER JOIN `groups` gg ON gg.id = rda.resource_id AND gg.deleted_at IS NULL'
            . ' WHERE ur.id_users = ' . $plan->bind($userId, ParameterType::INTEGER)
            . ' AND rda.id_resource_types = ' . $plan->bind($groupType, ParameterType::INTEGER)
            . ' AND rda.crud_permissions > 0))';
    }

    /**
     * @param array<string, array{id: int, type: string}> $columns
     */
    private function groupSql(DataFilterGroup $group, QueryPlan $plan, array $columns, int $depth, int &$nodes): string
    {
        if ($depth > DataQueryLimits::MAX_FILTER_DEPTH) {
            throw new DataQueryException(sprintf('Filters may be nested at most %d levels deep.', DataQueryLimits::MAX_FILTER_DEPTH));
        }
        if (!in_array($group->mode, [DataFilterGroup::MODE_AND, DataFilterGroup::MODE_OR], true)) {
            throw new DataQueryException('A filter group combines its filters with "and" or "or".');
        }

        $parts = [];
        foreach ($group->children as $child) {
            $nodes++;
            if ($nodes > DataQueryLimits::MAX_FILTER_NODES) {
                throw new DataQueryException(sprintf('At most %d filters are allowed.', DataQueryLimits::MAX_FILTER_NODES));
            }
            $parts[] = $child instanceof DataFilterGroup
                ? $this->groupSql($child, $plan, $columns, $depth + 1, $nodes)
                : $this->filterSql($child, $plan, $columns);
        }

        if ($parts === []) {
            return '1 = 1';
        }

        return '(' . implode($group->mode === DataFilterGroup::MODE_OR ? ' OR ' : ' AND ', $parts) . ')';
    }

    /**
     * @param array<string, array{id: int, type: string}> $columns
     */
    private function filterSql(DataFilter $filter, QueryPlan $plan, array $columns): string
    {
        $ref = $this->reference($filter->column, $plan, $columns);
        $type = $filter->valueType ?? $ref['type'];
        $this->assertKnownType($type);

        if (in_array($filter->operator, DataFilter::TEXT_ONLY_OPERATORS, true)) {
            return $this->likeSql($filter, $plan, $ref['text']);
        }

        if ($filter->operator === DataFilter::OP_EMPTY) {
            return '(' . $ref['text'] . ' IS NULL OR ' . $ref['text'] . " = '')";
        }
        if ($filter->operator === DataFilter::OP_NOT_EMPTY) {
            return '(' . $ref['text'] . ' IS NOT NULL AND ' . $ref['text'] . " <> '')";
        }

        if ($type === LookupService::DATA_COL_VALUE_TYPES_BOOLEAN && !in_array($filter->operator, [DataFilter::OP_EQ, DataFilter::OP_NEQ], true)) {
            throw new DataQueryException('A yes/no column can only be compared with "eq" or "neq".');
        }

        $typed = $ref['system'] ? $ref['text'] : $this->typedExpression($ref['text'], $type);
        // The value text of a system field of another declared type still has to
        // be read as that type (a legacy filter may compare entry_date with text).
        if ($ref['system'] && $type !== $ref['type']) {
            $typed = $this->typedExpression($ref['text'], $type);
        }

        $value = fn (mixed $one): string => $this->valueSql($plan, $one, $type, $filter->column);

        return match ($filter->operator) {
            DataFilter::OP_EQ => $typed . ' = ' . $value($filter->value),
            DataFilter::OP_NEQ => '(' . $typed . ' IS NULL OR ' . $typed . ' <> ' . $value($filter->value) . ')',
            DataFilter::OP_GT => $typed . ' > ' . $value($filter->value),
            DataFilter::OP_GTE => $typed . ' >= ' . $value($filter->value),
            DataFilter::OP_LT => $typed . ' < ' . $value($filter->value),
            DataFilter::OP_LTE => $typed . ' <= ' . $value($filter->value),
            DataFilter::OP_BETWEEN => $this->betweenSql($filter, $typed, $value),
            DataFilter::OP_IN => $typed . ' IN (' . implode(', ', array_map($value, $this->listValue($filter, null))) . ')',
            DataFilter::OP_NOT_IN => '(' . $typed . ' IS NULL OR ' . $typed . ' NOT IN (' . implode(', ', array_map($value, $this->listValue($filter, null))) . '))',
            default => throw new DataQueryException(sprintf('Unknown filter operator "%s".', $filter->operator)),
        };
    }

    /**
     * @param callable(mixed): string $value turns one filter value into a typed, bound SQL operand
     */
    private function betweenSql(DataFilter $filter, string $typed, callable $value): string
    {
        $bounds = $this->listValue($filter, 2);

        return '(' . $typed . ' BETWEEN ' . $value($bounds[0]) . ' AND ' . $value($bounds[1]) . ')';
    }

    private function likeSql(DataFilter $filter, QueryPlan $plan, string $text): string
    {
        $value = $filter->value;
        if (!is_scalar($value) || is_bool($value)) {
            throw new DataQueryException(sprintf('The "%s" operator needs one text value.', $filter->operator));
        }
        $needle = $this->boundedText((string) $value, $filter->column);
        $escaped = addcslashes($needle, '\\%_');
        $pattern = match ($filter->operator) {
            DataFilter::OP_STARTS_WITH => $escaped . '%',
            DataFilter::OP_ENDS_WITH => '%' . $escaped,
            default => '%' . $escaped . '%',
        };

        return $text . ' LIKE ' . $plan->bind($pattern) . self::LIKE_ESCAPE;
    }

    /**
     * @param array<string, array{id: int, type: string}> $columns
     */
    private function searchSql(DataSearch $search, QueryPlan $plan, array $columns): string
    {
        $term = trim($search->term);
        $length = mb_strlen($term);
        if ($length < DataQueryLimits::SEARCH_MIN_LENGTH || $length > DataQueryLimits::SEARCH_MAX_LENGTH) {
            throw new DataQueryException(sprintf(
                'A search needs between %d and %d characters.',
                DataQueryLimits::SEARCH_MIN_LENGTH,
                DataQueryLimits::SEARCH_MAX_LENGTH
            ));
        }
        if ($search->columns === [] || count($search->columns) > DataQueryLimits::MAX_SEARCH_COLUMNS) {
            throw new DataQueryException(sprintf('A search covers between 1 and %d columns.', DataQueryLimits::MAX_SEARCH_COLUMNS));
        }

        $pattern = $plan->bind('%' . addcslashes($term, '\\%_') . '%');
        $parts = [];
        foreach (array_unique($search->columns) as $columnKey) {
            if (!isset($columns[$columnKey])) {
                throw new DataQueryException(sprintf('Unknown column "%s" in the search.', $columnKey));
            }
            $parts[] = $this->cellText($plan, $columns[$columnKey]['id']) . ' LIKE ' . $pattern . self::LIKE_ESCAPE;
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * @param array<string, array{id: int, type: string}> $columns
     */
    private function addSorts(QueryPlan $plan, DataQuery $query, array $columns): void
    {
        $firstDirection = 'ASC';
        foreach ($query->sorts as $index => $sort) {
            $direction = strtolower($sort->direction) === DataSort::DESC ? 'DESC' : 'ASC';
            if ($index === 0) {
                $firstDirection = $direction;
            }
            $ref = $this->reference($sort->column, $plan, $columns);
            $this->assertKnownType($ref['type']);
            $typed = $ref['system'] ? $ref['text'] : $this->typedExpression($ref['text'], $ref['type']);
            // Rows without a usable value always come last, in both directions.
            $plan->orderBy[] = '(' . $typed . ' IS NULL) ASC';
            $plan->orderBy[] = $typed . ' ' . $direction;
        }
        $plan->orderBy[] = 'r.id ' . $firstDirection;
    }

    // -- columns and typed expressions ---------------------------------------------

    /**
     * @param array<string, array{id: int, type: string}> $columns
     * @return array{text: string, type: string, system: bool}
     */
    private function reference(string $column, QueryPlan $plan, array $columns): array
    {
        if (isset(self::ROW_FIELDS[$column])) {
            $expression = $column === 'entry_date' ? $plan->entryDateExpression() : self::ROW_FIELDS[$column]['expr'];

            return ['text' => $expression, 'type' => self::ROW_FIELDS[$column]['type'], 'system' => true];
        }
        if (!isset($columns[$column])) {
            throw new DataQueryException(sprintf('Unknown column "%s".', $column));
        }

        return ['text' => $this->cellText($plan, $columns[$column]['id']), 'type' => $columns[$column]['type'], 'system' => false];
    }

    /**
     * The text of a column for each row, read along the language chain of the
     * plan (requested language, language-independent row, effective default
     * language): the first cell that holds text. When no cell of the chain
     * holds text, the first stored one is returned (a blank record value stays
     * blank instead of turning into NULL). Each cell is one primary-key lookup.
     * {@see self::pickCell()} is the same rule for the values of a row.
     */
    private function cellText(QueryPlan $plan, int $columnId): string
    {
        if (isset($plan->cellExpressions[$columnId])) {
            return $plan->cellExpressions[$columnId];
        }

        $index = count($plan->cellExpressions);
        $aliases = [];
        foreach ($plan->chain as $position => $languageId) {
            $alias = 'c' . $index . 'l' . $position;
            $plan->joins[] = ' LEFT JOIN data_cells ' . $alias . ' ON ' . $alias . '.id_data_rows = r.id AND '
                . $alias . '.id_data_cols = ' . $columnId . ' AND ' . $alias . '.id_languages = ' . $languageId;
            $aliases[] = $alias;
        }

        // The chain always starts with a language: the requested one, or the language-independent row.
        if (count($aliases) === 1) {
            return $plan->cellExpressions[$columnId] = $aliases[0] . '.value';
        }

        // Inside out: the first stored cell, then "the first cell that holds text, else what follows" per language.
        $last = count($aliases) - 1;
        $expression = $aliases[$last] . '.value';
        for ($position = $last - 1; $position >= 0; $position--) {
            $expression = 'IF(' . $aliases[$position] . '.id_data_rows IS NOT NULL, ' . $aliases[$position] . '.value, ' . $expression . ')';
        }
        for ($position = $last; $position >= 0; $position--) {
            $expression = 'IF(CHAR_LENGTH(' . $aliases[$position] . '.value) > 0, ' . $aliases[$position] . '.value, ' . $expression . ')';
        }

        return $plan->cellExpressions[$columnId] = $expression;
    }

    /**
     * The value of one cell of a row, read along the language chain: the first
     * stored text that is not empty, else the first stored one, else null.
     * The same rule as {@see self::cellText()}, so a value shown, filtered and
     * sorted by is the same value.
     *
     * @param array<int, mixed> $storedByLanguage stored text of the cell by language id
     * @param list<int> $chain
     */
    private static function pickCell(array $storedByLanguage, array $chain): mixed
    {
        foreach ($chain as $languageId) {
            $stored = $storedByLanguage[$languageId] ?? null;
            if ($stored !== null && $stored !== '') {
                return $stored;
            }
        }
        foreach ($chain as $languageId) {
            if (array_key_exists($languageId, $storedByLanguage)) {
                return $storedByLanguage[$languageId];
            }
        }

        return null;
    }

    private function assertKnownType(string $type): void
    {
        $known = [
            LookupService::DATA_COL_VALUE_TYPES_TEXT,
            LookupService::DATA_COL_VALUE_TYPES_NUMBER,
            LookupService::DATA_COL_VALUE_TYPES_DATE,
            LookupService::DATA_COL_VALUE_TYPES_DATETIME,
            LookupService::DATA_COL_VALUE_TYPES_BOOLEAN,
            // File cells name uploaded files: compared and sorted as text.
            LookupService::DATA_COL_VALUE_TYPES_FILE,
        ];
        if (!in_array($type, $known, true)) {
            throw new DataQueryException(sprintf('Unknown value type "%s".', $type));
        }
    }

    /**
     * The cell text read as a value type; NULL when it is missing or not
     * readable as that type. {@see DataColValueType::sql()} holds the rule, next to its PHP twin.
     */
    private function typedExpression(string $text, string $type): string
    {
        return DataColValueType::sql($text, $type);
    }

    /**
     * A value of a filter, checked for its type and bound as a parameter.
     */
    private function valueSql(QueryPlan $plan, mixed $value, string $type, string $column): string
    {
        if (!is_scalar($value) && $value !== null) {
            throw new DataQueryException(sprintf('The value for "%s" must be a single value.', $column));
        }
        if ($value === null) {
            throw new DataQueryException(sprintf('The filter on "%s" needs a value.', $column));
        }

        switch ($type) {
            case LookupService::DATA_COL_VALUE_TYPES_NUMBER:
                if (is_bool($value) || !is_numeric($value) || !is_finite((float) $value)) {
                    throw new DataQueryException(sprintf('The value for "%s" must be a number.', $column));
                }

                return 'CAST(' . $plan->bind((string) $value) . ' AS DECIMAL(30,10))';
            case LookupService::DATA_COL_VALUE_TYPES_DATE:
                $text = trim((string) $value, ' ');
                if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $text) !== 1 || DataColValueType::dayOf($text) === null) {
                    throw new DataQueryException(sprintf('The value for "%s" must be a date that exists (YYYY-MM-DD).', $column));
                }

                return 'CAST(' . $plan->bind($text) . ' AS DATE)';
            case LookupService::DATA_COL_VALUE_TYPES_DATETIME:
                // The same reading as a stored cell: a zone (Z or an offset) names an instant, no zone is a UTC clock time.
                $instant = DataColValueType::instantOf((string) $value);
                if ($instant === null) {
                    throw new DataQueryException(sprintf('The value for "%s" must be a date with time that exists (YYYY-MM-DD HH:MM, optionally with Z or an offset).', $column));
                }

                return 'CAST(' . $plan->bind($instant) . ' AS DATETIME)';
            case LookupService::DATA_COL_VALUE_TYPES_BOOLEAN:
                $flag = is_bool($value) ? $value : match (strtolower(trim((string) $value))) {
                    '1', 'true', 'yes', 'on' => true,
                    '0', 'false', 'no', 'off' => false,
                    default => null,
                };
                if ($flag === null) {
                    throw new DataQueryException(sprintf('The value for "%s" must be yes or no.', $column));
                }

                return $plan->bind($flag ? 1 : 0, ParameterType::INTEGER);
            default:
                return $plan->bind($this->boundedText((string) $value, $column));
        }
    }

    private function boundedText(string $text, string $column): string
    {
        if (mb_strlen($text) > DataQueryLimits::MAX_VALUE_LENGTH) {
            throw new DataQueryException(sprintf('The value for "%s" is longer than %d characters.', $column, DataQueryLimits::MAX_VALUE_LENGTH));
        }

        return $text;
    }

    /**
     * @return list<mixed>
     */
    private function listValue(DataFilter $filter, ?int $exactly): array
    {
        $value = $filter->value;
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw new DataQueryException(sprintf('The "%s" operator needs a list of values.', $filter->operator));
        }
        if ($exactly !== null && count($value) !== $exactly) {
            throw new DataQueryException(sprintf('The "%s" operator needs exactly %d values.', $filter->operator, $exactly));
        }
        if (count($value) > DataQueryLimits::MAX_LIST_VALUES) {
            throw new DataQueryException(sprintf('At most %d values are allowed in a list.', DataQueryLimits::MAX_LIST_VALUES));
        }

        return $value;
    }

    // -- hydration ----------------------------------------------------------------

    /**
     * @param list<int> $ids record ids of the page, in order
     * @param array<string, array{id: int, type: string}> $columns
     * @param list<int> $chain languages a cell is read from, in order
     * @return list<array<string, mixed>>
     */
    private function hydrate(DataQuery $query, array $ids, array $columns, array $chain): array
    {
        if ($ids === []) {
            return [];
        }

        $projected = $query->columns === null ? array_keys($columns) : array_values(array_unique($query->columns));
        $columnIds = [];
        foreach ($projected as $key) {
            if (!isset($columns[$key])) {
                throw new DataQueryException(sprintf('Unknown column "%s".', $key));
            }
            $columnIds[$columns[$key]['id']] = $key;
        }

        $meta = $this->metaRows($ids, $query->timezone, $query->analysis !== null);

        if ($query->allLanguages) {
            return $this->hydrateAllLanguages($ids, $meta, $columnIds, $projected);
        }

        /** @var array<int, array<string, array<int, mixed>>> $stored record id => column key => language id => stored text */
        $stored = [];
        if ($columnIds !== []) {
            $cells = $this->connection()->fetchAllAssociative(
                'SELECT c.id_data_rows AS rid, c.id_data_cols AS cid, c.id_languages AS lid, c.`value` AS cell_value'
                . ' FROM data_cells c WHERE c.id_data_rows IN (:ids) AND c.id_data_cols IN (:cols) AND c.id_languages IN (:langs)',
                ['ids' => $ids, 'cols' => array_keys($columnIds), 'langs' => $chain],
                ['ids' => ArrayParameterType::INTEGER, 'cols' => ArrayParameterType::INTEGER, 'langs' => ArrayParameterType::INTEGER],
            );
            foreach ($cells as $cell) {
                $stored[$this->asInt($cell['rid'])][$columnIds[$this->asInt($cell['cid'])]][$this->asInt($cell['lid'])] = $cell['cell_value'];
            }
        }

        $rows = [];
        foreach ($ids as $id) {
            if (!isset($meta[$id])) {
                continue;
            }
            $row = $meta[$id];
            foreach ($projected as $key) {
                $row[$key] = self::pickCell($stored[$id][$key] ?? [], $chain);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * One row per record and language that has at least one cell.
     *
     * @param list<int> $ids
     * @param array<int, array<string, mixed>> $meta
     * @param array<int, string> $columnIds column id => key
     * @param list<string> $projected
     * @return list<array<string, mixed>>
     */
    private function hydrateAllLanguages(array $ids, array $meta, array $columnIds, array $projected): array
    {
        $cells = $this->connection()->fetchAllAssociative(
            'SELECT c.id_data_rows AS rid, c.id_data_cols AS cid, c.id_languages AS lid, c.`value` AS cell_value,'
            . ' lang.locale AS language_locale, lang.`language` AS language_name'
            . ' FROM data_cells c LEFT JOIN languages lang ON lang.id = c.id_languages'
            . ' WHERE c.id_data_rows IN (:ids)'
            . ($columnIds === [] ? '' : ' AND c.id_data_cols IN (:cols)')
            . ' ORDER BY c.id_data_rows, c.id_languages',
            $columnIds === [] ? ['ids' => $ids] : ['ids' => $ids, 'cols' => array_keys($columnIds)],
            $columnIds === [] ? ['ids' => ArrayParameterType::INTEGER] : ['ids' => ArrayParameterType::INTEGER, 'cols' => ArrayParameterType::INTEGER],
        );

        /** @var array<int, array<int, array{id_languages: int, language_locale: mixed, language_name: mixed, values: array<string, mixed>}>> $byRecordAndLanguage */
        $byRecordAndLanguage = [];
        foreach ($cells as $cell) {
            $rid = $this->asInt($cell['rid']);
            $lid = $this->asInt($cell['lid']);
            if (!isset($byRecordAndLanguage[$rid][$lid])) {
                $byRecordAndLanguage[$rid][$lid] = [
                    'id_languages' => $lid,
                    'language_locale' => $cell['language_locale'],
                    'language_name' => $cell['language_name'],
                    'values' => [],
                ];
            }
            $columnKey = $columnIds[$this->asInt($cell['cid'])] ?? null;
            if ($columnKey !== null) {
                $byRecordAndLanguage[$rid][$lid]['values'][$columnKey] = $cell['cell_value'];
            }
        }

        $rows = [];
        foreach ($ids as $id) {
            if (!isset($meta[$id], $byRecordAndLanguage[$id])) {
                continue;
            }
            foreach ($byRecordAndLanguage[$id] as $languageRow) {
                $row = $meta[$id];
                $row['id_languages'] = $languageRow['id_languages'];
                $row['language_locale'] = $languageRow['language_locale'];
                $row['language_name'] = $languageRow['language_name'];
                foreach ($projected as $key) {
                    $row[$key] = $languageRow['values'][$key] ?? null;
                }
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Record fields of a page of ids, keyed by record id.
     *
     * @param list<int> $ids
     * @param bool $marks add the analysis marks `_is_test`, `_excluded_at` and `_excluded_reason` (an analysis read)
     * @return array<int, array<string, mixed>>
     */
    private function metaRows(array $ids, string $timezone, bool $marks = false): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT r.id AS record_id, convert_entry_date_timezone(r.`timestamp`, :tz) AS entry_date, r.id_users,'
            . ' u.`name` AS user_name, (SELECT MIN(vc.code) FROM validation_codes vc WHERE vc.id_users = u.id) AS user_code,'
            . ' r.id_action_trigger_types, l.lookup_code AS triggerType'
            . ($marks
                ? ', COALESCE(u.is_test, 0) AS _is_test, convert_entry_date_timezone(r.excluded_at, :tz) AS _excluded_at,'
                    . ' r.excluded_reason AS _excluded_reason'
                : '')
            . ' FROM data_rows r'
            . ' LEFT JOIN users u ON u.id = r.id_users'
            . ' LEFT JOIN lookups l ON l.id = r.id_action_trigger_types'
            . ' WHERE r.id IN (:ids)',
            ['tz' => $timezone, 'ids' => $ids],
            ['tz' => ParameterType::STRING, 'ids' => ArrayParameterType::INTEGER],
        );

        $meta = [];
        foreach ($rows as $row) {
            $meta[$this->asInt($row['record_id'])] = $row;
        }

        return $meta;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Groups the records a query matches and computes numbers per group (contract C17,
 * {@see AggregateSpec}). {@see DataQueryEngine::aggregate()} is the entry point; this
 * class builds the aggregation SQL, runs it and types the values.
 */
class DataQueryAggregator extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataQueryPlanner $planner,
        private readonly DataQueryExpressions $expressions,
    ) {
    }

    /**
     * The aggregation {@see DataQueryEngine::aggregate()} answers, against the columns of the table the engine read.
     *
     * @param array<string, array{id: int, type: string}> $columns
     * @return list<array<string, mixed>>
     *
     * @throws \InvalidArgumentException when the spec does not fit the columns of the table
     * @throws DataQueryException when the query itself is invalid or the data has more groups than `maxGroups`
     */
    public function aggregate(DataQuery $query, AggregateSpec $spec, array $columns): array
    {
        $this->assertAggregateSpecFits($spec, $columns);

        $plan = $this->planner->plan($query, $columns, forCount: true);

        /** @var array<string, array{key: string, type: string}> $groups alias => the key it is shown under, and its value type */
        $groups = [];
        $select = [];
        foreach ($spec->groupBy as $index => $key) {
            $ref = $this->expressions->reference($key, $plan, $columns);
            $select[] = $this->aggregateOperand($ref) . ' AS g' . $index;
            $groups['g' . $index] = ['key' => $key, 'type' => $ref['type']];
        }
        if ($spec->dateBucket !== null) {
            $ref = $this->expressions->reference($spec->dateBucket['column'], $plan, $columns);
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
                $ref = $this->expressions->reference($metric['column'], $plan, $columns);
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
            if (isset(DataQueryExpressions::ROW_FIELDS[$key])) {
                return DataQueryExpressions::ROW_FIELDS[$key]['type'];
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
        $this->expressions->assertKnownType($ref['type']);
        $textual = in_array($ref['type'], [LookupService::DATA_COL_VALUE_TYPES_TEXT, LookupService::DATA_COL_VALUE_TYPES_FILE], true);
        if ($textual) {
            return 'NULLIF(TRIM(' . $ref['text'] . "), '')";
        }

        // A system field is already typed; a cell is text that is read as the declared type.
        return $ref['system'] ? $ref['text'] : $this->expressions->typedExpression($ref['text'], $ref['type']);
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

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

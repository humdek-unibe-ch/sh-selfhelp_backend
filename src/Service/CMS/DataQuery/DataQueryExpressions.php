<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

use App\Service\Core\LookupService;
use Doctrine\DBAL\ParameterType;

/**
 * Turns what a query names into SQL: the cell a column or row field is, the typed
 * comparison of it, the filter groups and the search text. {@see DataColValueType}
 * holds the typed reading, {@see DataFilter} the meaning of missing, empty and
 * null. The row fields (`record_id`, `entry_date`, ...) a filter or sort may name
 * besides the columns of the table are listed here too.
 */
class DataQueryExpressions
{
    /** Row fields a filter or sort may name besides the table's columns. */
    public const ROW_FIELDS = [
        'record_id' => ['expr' => 'r.id', 'type' => 'number'],
        'public_id' => ['expr' => 'r.public_id', 'type' => 'text'],
        'id_users' => ['expr' => 'r.id_users', 'type' => 'number'],
        'id_action_trigger_types' => ['expr' => 'r.id_action_trigger_types', 'type' => 'number'],
        'entry_date' => ['expr' => 'r.`timestamp`', 'type' => 'datetime'],
        'user_name' => ['expr' => '(SELECT u.`name` FROM users u WHERE u.id = r.id_users)', 'type' => 'text'],
        'user_code' => ['expr' => '(SELECT MIN(vc.code) FROM validation_codes vc WHERE vc.id_users = r.id_users)', 'type' => 'text'],
        'triggerType' => ['expr' => '(SELECT l.lookup_code FROM lookups l WHERE l.id = r.id_action_trigger_types)', 'type' => 'text'],
    ];

    private const LIKE_ESCAPE = " ESCAPE '\\\\'";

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
     * @param array<string, array{id: int, type: string}> $columns
     * @return array{text: string, type: string, system: bool}
     */
    public function reference(string $column, QueryPlan $plan, array $columns): array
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
     * plan (requested language, the cell without a language, effective default
     * language): the first cell that holds text. When no cell of the chain
     * holds text, the first stored one is returned (a blank record value stays
     * blank instead of turning into NULL). Each cell is one unique-key lookup
     * on `language_key` (the language id, or 0 for a cell without a language).
     * {@see DataQueryHydrator::pickCell()} is the same rule for the values of a row.
     */
    public function cellText(QueryPlan $plan, int $columnId): string
    {
        if (isset($plan->cellExpressions[$columnId])) {
            return $plan->cellExpressions[$columnId];
        }

        $index = count($plan->cellExpressions);
        $aliases = [];
        foreach ($plan->chain as $position => $languageId) {
            $alias = 'c' . $index . 'l' . $position;
            $plan->joins[] = ' LEFT JOIN data_cells ' . $alias . ' ON ' . $alias . '.id_data_rows = r.id AND '
                . $alias . '.id_data_cols = ' . $columnId . ' AND ' . $alias . '.language_key = ' . $languageId;
            $aliases[] = $alias;
        }

        // The chain always has the cell without a language (key 0), so it has at least one link.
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

    public function assertKnownType(string $type): void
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
    public function typedExpression(string $text, string $type): string
    {
        return DataColValueType::sql($text, $type);
    }

    /**
     * @param array<string, array{id: int, type: string}> $columns
     */
    public function groupSql(DataFilterGroup $group, QueryPlan $plan, array $columns, int $depth, int &$nodes): string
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
    public function searchSql(DataSearch $search, QueryPlan $plan, array $columns): string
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
}

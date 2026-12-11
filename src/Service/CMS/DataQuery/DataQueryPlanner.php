<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

use App\Entity\DataCell;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\LookupService;
use App\Util\DeletedFilter;
use Doctrine\DBAL\ParameterType;

/**
 * Builds the plan of one read ({@see QueryPlan}): the language chain, the owner
 * scope, the deleted records, the filter, the search and the sort, as joins, where
 * parts and parameters. No cell is read here; {@see DataQueryExpressions} turns the
 * columns and filters into SQL, {@see DataQueryEngine} runs the plan.
 */
class DataQueryPlanner
{
    public function __construct(
        private readonly LookupService $lookupService,
        private readonly TranslationResolver $translationResolver,
        private readonly DataQueryExpressions $expressions,
    ) {
    }

    /**
     * @param array<string, array{id: int, type: string}> $columns
     * @param list<int>|null $chain languages a cell is read from, in order; read from the default language when null
     */
    public function plan(DataQuery $query, array $columns, bool $forCount, ?array $chain = null): QueryPlan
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
            $plan->where[] = $this->expressions->groupSql($query->filter, $plan, $columns, 1, $nodes);
        }

        if ($query->search !== null) {
            $plan->where[] = $this->expressions->searchSql($query->search, $plan, $columns);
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

    /**
     * The language keys a cell is read from, in order: the requested language,
     * 0 (the cell without a language), the effective default language. A read
     * without a language starts at the cell without a language.
     *
     * @return list<int>
     */
    public function languageChain(DataQuery $query, ?int $defaultLanguageId = null): array
    {
        $languages = TranslationResolver::chainFor(
            $query->languageId,
            $defaultLanguageId ?? $this->translationResolver->effectiveDefaultLanguageId(),
        );
        $chain = [];
        foreach ($languages as $languageId) {
            if ($languageId === $query->languageId) {
                $chain[] = $languageId;
            }
        }
        $chain[] = DataCell::NO_LANGUAGE_KEY;
        foreach ($languages as $languageId) {
            if ($languageId !== $query->languageId) {
                $chain[] = $languageId;
            }
        }

        return $chain;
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
    private function addSorts(QueryPlan $plan, DataQuery $query, array $columns): void
    {
        $firstDirection = 'ASC';
        foreach ($query->sorts as $index => $sort) {
            $direction = strtolower($sort->direction) === DataSort::DESC ? 'DESC' : 'ASC';
            if ($index === 0) {
                $firstDirection = $direction;
            }
            $ref = $this->expressions->reference($sort->column, $plan, $columns);
            $this->expressions->assertKnownType($ref['type']);
            $typed = $ref['system'] ? $ref['text'] : $this->expressions->typedExpression($ref['text'], $ref['type']);
            // Rows without a usable value always come last, in both directions.
            $plan->orderBy[] = '(' . $typed . ' IS NULL) ASC';
            $plan->orderBy[] = $typed . ' ' . $direction;
        }
        $plan->orderBy[] = 'r.id ' . $firstDirection;
    }
}

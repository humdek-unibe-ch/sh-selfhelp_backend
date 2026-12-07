<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Action;

use App\Service\Core\ConditionService;

/**
 * Evaluates action-runtime conditions across root actions, blocks, jobs, and reminders.
 *
 * A condition has one shape, the one the action editor saves and the admin API accepts
 * ({@see \App\Service\CMS\Admin\ActionConditionValidator}): an empty string for none, otherwise the JSON text of the
 * rule the condition builder made. `null` (no condition configured) passes too. Anything else is an error, never a
 * pass: a condition the planner cannot read must not let the level through.
 *
 * {@see evaluate()} answers with the values the expression was judged on and tells "not met" from "could not be
 * evaluated" (F330, F342); {@see passes()} is the boolean shortcut for callers that need neither.
 */
class ActionConditionEvaluatorService
{
    public function __construct(
        private readonly ConditionService $conditionService
    ) {
    }

    /**
     * Determine whether a configured condition passes for the supplied user context.
     *
     * @param mixed $condition
     *   The condition read from action configuration or scheduled-job metadata.
     * @param int|null $userId
     *   The user id used to resolve condition variables.
     * @param string $section
     *   A descriptive section label used in downstream debug/error reporting.
     *
     * @return bool
     *   `true` when the condition is empty or evaluates truthy, otherwise `false`.
     */
    public function passes(mixed $condition, ?int $userId, string $section): bool
    {
        return $this->evaluate($condition, $userId, $section)->passed;
    }

    /**
     * Evaluate a configured condition and report what it was judged on.
     *
     * @param mixed $condition
     *   The condition read from action configuration or scheduled-job metadata: the editor's text, or `null`.
     */
    public function evaluate(mixed $condition, ?int $userId, string $section): ConditionOutcome
    {
        if ($condition === null) {
            return ConditionOutcome::ok();
        }

        if (!is_string($condition)) {
            return ConditionOutcome::failed(
                'The condition is not the text the condition builder saves (JSON text, or an empty string for none).',
                []
            );
        }

        $condition = trim($condition);
        if ($condition === '') {
            return ConditionOutcome::ok();
        }

        return $this->outcomeOf($this->conditionService->evaluateCondition($condition, $userId, $section));
    }

    /**
     * @param array<string, mixed> $answer what {@see ConditionService::evaluateCondition()} returned
     */
    private function outcomeOf(array $answer): ConditionOutcome
    {
        $inputs = [];
        if (is_array($answer['inputs'] ?? null)) {
            foreach ($answer['inputs'] as $name => $value) {
                $inputs[(string) $name] = $value;
            }
        }

        if (($answer['error'] ?? false) === true) {
            $detail = $answer['fields'] ?? null;

            return ConditionOutcome::failed(is_string($detail) && $detail !== '' ? $detail : 'The condition could not be evaluated.', $inputs);
        }

        return new ConditionOutcome((bool) ($answer['result'] ?? false), null, $inputs);
    }
}

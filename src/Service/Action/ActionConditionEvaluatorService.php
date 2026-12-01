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
 * This service keeps legacy condition payloads compatible with the Symfony
 * scheduler by accepting empty strings, raw JSON strings, direct JsonLogic
 * arrays, and wrapped `jsonLogic` payloads.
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
     * @param array<string, mixed>|string|null $condition
     *   The condition payload read from action configuration or scheduled-job metadata.
     * @param int|null $userId
     *   The user id used to resolve condition variables.
     * @param string $section
     *   A descriptive section label used in downstream debug/error reporting.
     *
     * @return bool
     *   `true` when the condition is empty or evaluates truthy, otherwise `false`.
     */
    public function passes(array|string|null $condition, ?int $userId, string $section): bool
    {
        return $this->evaluate($condition, $userId, $section)->passed;
    }

    /**
     * Evaluate a configured condition and report what it was judged on.
     *
     * @param array<string, mixed>|string|null $condition
     *   The condition payload read from action configuration or scheduled-job metadata.
     */
    public function evaluate(array|string|null $condition, ?int $userId, string $section): ConditionOutcome
    {
        if ($condition === null) {
            return ConditionOutcome::ok();
        }

        if (is_string($condition)) {
            $condition = trim($condition);
            if ($condition === '') {
                return ConditionOutcome::ok();
            }

            $decoded = json_decode($condition, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $condition = $decoded;
            } else {
                return $this->outcomeOf($this->conditionService->evaluateCondition($condition, $userId, $section));
            }
        }

        if (!is_array($condition)) {
            $scalarCondition = is_string($condition) ? $condition : null;

            return $this->outcomeOf($this->conditionService->evaluateCondition($scalarCondition, $userId, $section));
        }

        if ($condition === []) {
            return ConditionOutcome::ok();
        }

        $jsonLogic = $condition[ActionConfig::JSON_LOGIC] ?? $condition;
        if ($jsonLogic === null || $jsonLogic === '' || $jsonLogic === []) {
            return ConditionOutcome::ok();
        }
        if (!is_array($jsonLogic) && !is_string($jsonLogic)) {
            return ConditionOutcome::ok();
        }

        return $this->outcomeOf($this->conditionService->evaluateCondition($jsonLogic, $userId, $section));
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

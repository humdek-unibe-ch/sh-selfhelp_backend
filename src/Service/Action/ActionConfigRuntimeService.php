<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Action;

use App\Service\Core\BaseService;
use App\Service\Core\InterpolationService;
use App\Util\ActionConfig;

/**
 * Builds runtime-ready action configuration from the stored admin JSON of one version of an action.
 *
 * This includes overwrite-variable application, interpolation and repeat counting. Which blocks a participant gets is
 * decided by {@see ActionRandomizer}, never here, and nothing in this class writes: a dry run builds the same
 * runtime config as a real plan.
 */
class ActionConfigRuntimeService extends BaseService
{
    public function __construct(
        private readonly InterpolationService $interpolationService,
    ) {
    }

    /**
     * Coerce a mixed JSON-config section into a string-keyed array.
     *
     * @return array<string, mixed>
     */
    private function toConfigArray(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }

    /**
     * Prepare the stored config of an action version for one trigger event.
     *
     * @param array<string, mixed> $config
     *   The decoded `config` of the pinned version of the action.
     * @param array<string, mixed> $submittedValues
     *   The values of the triggering record, used for overwrite-variable application and interpolation.
     *
     * @return array<string, mixed>
     *   The runtime-ready config, or an empty array when the action has no config.
     */
    public function buildRuntimeConfig(array $config, array $submittedValues): array
    {
        if ($config === []) {
            return [];
        }

        $config = $this->applyOverwriteVariables($config, $submittedValues);

        // The submitted-value pass renders form/record placeholders that are
        // known once per action run. Per-recipient scopes ({{recipient.*}},
        // {{mail.*}}) must NOT be consumed here: Mustache blanks unknown
        // variables, so a recipient template like "{{recipient.email}};x@y.z"
        // would collapse to ";x@y.z" before the recipient is ever known. We
        // therefore feed those scopes a self-referential passthrough so the
        // placeholders survive verbatim into the per-recipient render done by
        // ActionScheduler
        $interpolated = $this->interpolationService->interpolateArray(
            $config,
            $submittedValues,
            $this->deferredRecipientScopes()
        );

        return $this->toConfigArray($interpolated);
    }

    /**
     * Self-referential context for scopes that are rendered per recipient.
     *
     * Each known sub-key maps back to its own `{{scope.key}}` placeholder so the
     * early submitted-value interpolation preserves it instead of emptying it.
     *
     * @return array<string, array<string, string>>
     */
    private function deferredRecipientScopes(): array
    {
        $passthrough = static function (string $scope, string ...$keys): array {
            $map = [];
            foreach ($keys as $key) {
                $map[$key] = '{{' . $scope . '.' . $key . '}}';
            }

            return $map;
        };

        return [
            'recipient' => $passthrough('recipient', 'email', 'name', 'user_name', 'code', 'timezone'),
            'mail' => $passthrough('mail', 'link', 'code'),
        ];
    }

    /**
     * Determine how many iterations the current action should execute.
     *
     * @param array<string, mixed> $config
     *   The runtime action config.
     * @param int $firstJobDateCount
     *   The number of dates generated for the first job in the action.
     *
     * @return int
     *   The number of block/job iterations to run.
     */
    public function getIterationCount(array $config, int $firstJobDateCount = 1): int
    {
        if (($config[ActionConfig::REPEAT_UNTIL_DATE] ?? false) === true) {
            return max(1, $firstJobDateCount);
        }

        if (($config[ActionConfig::REPEAT] ?? false) === true) {
            $repeater = $this->asArray($config[ActionConfig::REPEATER] ?? null);

            return max(1, $this->asInt($repeater[ActionConfig::OCCURRENCES] ?? 1));
        }

        return 1;
    }

    /**
     * Apply configured overwrite variables to job schedule settings.
     *
     * The submitter's own schedule choice: when the action enables `overwrite_variables`, a value of the submitted
     * record with the name of a selected schedule field (`send_after`, `send_after_type`, `send_on_day_at`,
     * `custom_time`) replaces that field of every job. It chooses when the participant's own reminders arrive; it
     * never chooses who receives anything (F344).
     *
     * @param array<string, mixed> $config
     *   The decoded action config.
     * @param array<string, mixed> $submittedValues
     *   Submitted values that may replace selected schedule fields.
     *
     * @return array<string, mixed>
     *   The config with overwrite-variable substitutions applied when enabled.
     */
    private function applyOverwriteVariables(array $config, array $submittedValues): array
    {
        if (($config[ActionConfig::OVERWRITE_VARIABLES] ?? false) !== true) {
            return $config;
        }

        $selectedVariables = $config[ActionConfig::SELECTED_OVERWRITE_VARIABLES] ?? [];
        if (!is_array($selectedVariables)) {
            return $config;
        }

        $blocks = $this->asArray($config[ActionConfig::BLOCKS] ?? null);
        foreach ($blocks as $blockIndex => $block) {
            if (!is_array($block)) {
                continue;
            }

            $jobs = $this->asArray($block[ActionConfig::JOBS] ?? null);
            foreach ($jobs as $jobIndex => $job) {
                if (!is_array($job)) {
                    continue;
                }

                foreach ($selectedVariables as $variable) {
                    if (!is_string($variable) || !array_key_exists($variable, $submittedValues)) {
                        continue;
                    }

                    $scheduleTime = $this->toConfigArray($job[ActionConfig::SCHEDULE_TIME] ?? null);
                    $scheduleTime[$variable] = $submittedValues[$variable];
                    $job[ActionConfig::SCHEDULE_TIME] = $scheduleTime;
                }

                $jobs[$jobIndex] = $job;
            }

            $block[ActionConfig::JOBS] = $jobs;
            $blocks[$blockIndex] = $block;
        }

        $config[ActionConfig::BLOCKS] = $blocks;

        return $config;
    }
}

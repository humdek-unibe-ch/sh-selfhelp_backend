<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Service\Action\ActionConfig;
use App\Service\Core\BaseService;

/**
 * The one shape of a condition in an action config.
 *
 * The action editor saves every condition (the action's, a block's, a job's, a reminder's and the `on_job_execute` one
 * of a job or reminder) as text: an empty string for none, otherwise the JSON of the rule the condition builder made
 * (the builder may encode it more than once). The planner and the job runner read only that text, so a condition in
 * another shape (an object, a list, `null`, a number) would be skipped or misread when the action runs. It is refused
 * when the action is SAVED instead.
 */
class ActionConditionValidator extends BaseService
{
    /** How many times the builder's text may be wrapped in another JSON string, like {@see \App\Service\Core\ConditionService}. */
    private const MAX_ENCODINGS = 5;

    /**
     * @param array<mixed> $config the decoded action config
     *
     * @throws \App\Exception\ServiceException 400 naming the path of a condition that is not the editor's text
     */
    public function assertShape(array $config): void
    {
        $this->assertOne($config, 'condition');

        foreach ($this->asArray($config[ActionConfig::BLOCKS] ?? null) as $blockIndex => $block) {
            $block = $this->asArray($block);
            $blockPath = sprintf('blocks.%s', $blockIndex);
            $this->assertOne($block, $blockPath . '.condition');

            foreach ($this->asArray($block[ActionConfig::JOBS] ?? null) as $jobIndex => $job) {
                $job = $this->asArray($job);
                $jobPath = sprintf('%s.jobs.%s', $blockPath, $jobIndex);
                $this->assertOne($job, $jobPath . '.condition');
                $this->assertOne($this->asArray($job[ActionConfig::ON_JOB_EXECUTE] ?? null), $jobPath . '.on_job_execute.condition');

                foreach ($this->asArray($job[ActionConfig::REMINDERS] ?? null) as $reminderIndex => $reminder) {
                    $reminder = $this->asArray($reminder);
                    $reminderPath = sprintf('%s.reminders.%s', $jobPath, $reminderIndex);
                    $this->assertOne($reminder, $reminderPath . '.condition');
                    $this->assertOne($this->asArray($reminder[ActionConfig::ON_JOB_EXECUTE] ?? null), $reminderPath . '.on_job_execute.condition');
                }
            }
        }
    }

    /**
     * @param array<mixed> $holder the object that may carry a `condition` key
     * @param string $path where the condition sits, for the message
     */
    private function assertOne(array $holder, string $path): void
    {
        if (!array_key_exists(ActionConfig::CONDITION, $holder)) {
            return;
        }

        $condition = $holder[ActionConfig::CONDITION];
        if (!is_string($condition)) {
            $this->throwBadRequest(sprintf(
                'The condition at "%s" must be the text the condition builder saves (JSON text, or an empty string for none), not %s.',
                $path,
                get_debug_type($condition)
            ));
        }

        $condition = trim($condition);
        if ($condition === '') {
            return;
        }

        $decoded = $condition;
        for ($level = 0; $level < self::MAX_ENCODINGS && is_string($decoded); ++$level) {
            $decoded = json_decode($decoded, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->throwBadRequest(sprintf('The condition at "%s" is not valid JSON text: %s.', $path, json_last_error_msg()));
            }
        }
        if (!is_array($decoded)) {
            $this->throwBadRequest(sprintf('The condition at "%s" must be the JSON of a rule, not %s.', $path, get_debug_type($decoded)));
        }
    }
}

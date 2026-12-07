<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Service\Action\ActionConfig;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;

/**
 * A skip says exactly why (contract C5, step 20, P3-A17): every condition the planner judges (action, block, job) writes
 * the values of the variables it read into the trigger log, so a person reading the log sees "language was 1" and not
 * only "the condition was false". The values are those of the moment of the trigger.
 *
 * The condition is on the participant's language (a number every participant has), the variable a score would be in a
 * study: {"==": [{"var": "language"}, 99999]} is false for everyone and names `language` and its value.
 */
final class ActionConditionInputsTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    /** @return string a condition, as the action editor saves it (the JSON text of the rule), that is false for every participant */
    private static function neverTrue(): string
    {
        return '{"==":[{"var":"language"},99999]}';
    }

    /** @return array<string, mixed> the outcome the one trigger of the action left in its log */
    private function onlyOutcome(int $actionId): array
    {
        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs);

        return $this->json($logs[0]['outcome']);
    }

    /** @return array<string, mixed> */
    private function entry(mixed $list, int $index = 0): array
    {
        self::assertIsArray($list);
        $entry = $list[$index] ?? null;
        self::assertIsArray($entry);
        $result = [];
        foreach ($entry as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    public function testAFalseActionConditionNamesItsInputs(): void
    {
        $actionId = (int) $this->action('qa_inputs_action', $this->config(
            [$this->block('qainputsblock01', [$this->emailJob('qainputsjob0001')])],
            [ActionConfig::CONDITION => self::neverTrue()],
        ))->getId();

        $this->saveRecord($this->participant('inputs.action'));

        $outcome = $this->onlyOutcome($actionId);
        self::assertFalse($outcome['planned']);
        self::assertSame('condition_false', $outcome['reason']);
        self::assertSame(['language' => $this->languageId()], $outcome['inputs'], 'The log names the variable and the value it was judged on.');
        self::assertSame([], $this->jobRows($actionId));
    }

    public function testAFalseBlockConditionNamesItsInputsOnTheBlock(): void
    {
        $actionId = (int) $this->action('qa_inputs_block', $this->config([
            $this->block('qainputsblock02', [$this->emailJob('qainputsjob0002')], [ActionConfig::CONDITION => self::neverTrue()]),
        ]))->getId();

        $this->saveRecord($this->participant('inputs.block'));

        $outcome = $this->onlyOutcome($actionId);
        self::assertFalse($outcome['planned']);
        $block = $this->entry($outcome['blocks']);
        self::assertSame('condition_false', $block['reason']);
        self::assertSame(['language' => $this->languageId()], $block['inputs']);
    }

    public function testAFalseJobConditionNamesItsInputsOnTheJobAndTheOtherJobStillRuns(): void
    {
        $actionId = (int) $this->action('qa_inputs_job', $this->config([
            $this->block('qainputsblock03', [
                $this->emailJob('qainputsjob0003', 'skipped', 'skipped', null, [ActionConfig::CONDITION => self::neverTrue()]),
                $this->emailJob('qainputsjob0004', 'planned', 'planned'),
            ]),
        ]))->getId();

        $this->saveRecord($this->participant('inputs.job'));

        $outcome = $this->onlyOutcome($actionId);
        self::assertTrue($outcome['planned'], 'The job without a condition is planned.');
        $block = $this->entry($outcome['blocks']);
        $jobs = $block['jobs'];
        self::assertIsArray($jobs);
        $skipped = [];
        foreach ($jobs as $job) {
            self::assertIsArray($job);
            if (($job['reason'] ?? null) === 'condition_false') {
                $skipped[] = $job;
            }
        }
        self::assertCount(1, $skipped);
        self::assertSame(['language' => $this->languageId()], $skipped[0]['inputs']);
        self::assertCount(1, $this->jobRows($actionId), 'Only the job that was not skipped exists.');
    }
}

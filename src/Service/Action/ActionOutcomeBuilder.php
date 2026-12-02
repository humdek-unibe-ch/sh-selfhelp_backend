<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

/**
 * Collects the account of one plan, block by block (the `blocks` of a `TriggerOutcome`, contract C5).
 *
 * For every block it says whether the participant got it (`picked`) and, when not, why (`condition_false`,
 * `condition_error`); for every job and recipient of a picked block it lists the jobs created (or, in a dry run, what
 * they would have been), the reason when nothing was created, the reminders whose condition did not hold, and the values
 * every condition was judged on (`inputs`). A block or job that comes up again (the next iteration of a repeated action)
 * adds to the same entry.
 */
final class ActionOutcomeBuilder
{
    /** @var array<int, array{picked: bool, reason: string|null, inputs: array<string, mixed>}> */
    private array $blocks = [];

    /**
     * @var array<int, array<string, array{
     *     index: int,
     *     recipient_user_id: int,
     *     job_ids: list<int>,
     *     reason: string|null,
     *     inputs: array<string, mixed>,
     *     reminders: list<array{index: int, reason: string, inputs: array<string, mixed>}>,
     *     preview: list<array<string, mixed>>
     * }>>
     */
    private array $jobs = [];

    /** The block takes part in the plan (it exists in the pinned version). */
    public function block(int $block): void
    {
        $this->blocks[$block] ??= ['picked' => true, 'reason' => null, 'inputs' => []];
    }

    /** The participant did not get the block: the draw picked others. */
    public function blockNotPicked(int $block): void
    {
        $entry = $this->blocks[$block] ?? ['picked' => true, 'reason' => null, 'inputs' => []];
        $entry['picked'] = false;
        $this->blocks[$block] = $entry;
    }

    /**
     * The block's own condition kept it out.
     *
     * @param array<string, mixed> $inputs
     */
    public function blockSkipped(int $block, string $reason, array $inputs): void
    {
        $this->blocks[$block] = ['picked' => false, 'reason' => $reason, 'inputs' => $inputs];
    }

    /**
     * Nothing was planned for this job and recipient.
     *
     * @param array<string, mixed> $inputs
     */
    public function jobSkipped(int $block, int $job, int $recipientUserId, string $reason, array $inputs = []): void
    {
        [$key, $slot] = $this->slot($block, $job, $recipientUserId);
        $slot['reason'] = $reason;
        if ($inputs !== []) {
            $slot['inputs'] = $inputs;
        }
        $this->jobs[$block][$key] = $slot;
    }

    /**
     * A job exists (created, or described in a dry run).
     *
     * @param array<string, mixed> $preview what a dry run reports; empty for a created job
     */
    public function jobPlanned(int $block, int $job, int $recipientUserId, ?int $jobId, array $preview): void
    {
        [$key, $slot] = $this->slot($block, $job, $recipientUserId);
        if ($jobId !== null) {
            $slot['job_ids'][] = $jobId;
        } else {
            $slot['preview'][] = $preview;
        }
        $this->jobs[$block][$key] = $slot;
    }

    /**
     * A reminder of the job was not planned because its own condition did not hold.
     *
     * @param array<string, mixed> $inputs
     */
    public function reminderSkipped(int $block, int $job, int $recipientUserId, int $reminderIndex, string $reason, array $inputs): void
    {
        [$key, $slot] = $this->slot($block, $job, $recipientUserId);
        $slot['reminders'][] = ['index' => $reminderIndex, 'reason' => $reason, 'inputs' => $inputs];
        $this->jobs[$block][$key] = $slot;
    }

    /**
     * The account as the `blocks` of the trigger outcome: only what has something to say is present.
     *
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        ksort($this->blocks);
        $out = [];
        foreach ($this->blocks as $index => $block) {
            $entry = ['index' => $index, 'picked' => $block['picked']];
            if ($block['reason'] !== null) {
                $entry['reason'] = $block['reason'];
            }
            if ($block['inputs'] !== []) {
                $entry['inputs'] = $block['inputs'];
            }

            $jobs = [];
            foreach ($this->jobs[$index] ?? [] as $job) {
                $jobEntry = ['index' => $job['index'], 'recipient_user_id' => $job['recipient_user_id'], 'job_ids' => $job['job_ids']];
                if ($job['reason'] !== null) {
                    $jobEntry['reason'] = $job['reason'];
                }
                if ($job['inputs'] !== []) {
                    $jobEntry['inputs'] = $job['inputs'];
                }
                if ($job['reminders'] !== []) {
                    $jobEntry['reminders'] = $job['reminders'];
                }
                if ($job['preview'] !== []) {
                    $jobEntry['preview'] = $job['preview'];
                }
                $jobs[] = $jobEntry;
            }
            $entry['jobs'] = $jobs;
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * The key and the entry of a job and recipient (a fresh entry when there is none yet); the block exists afterwards.
     *
     * @return array{0: string, 1: array{
     *     index: int,
     *     recipient_user_id: int,
     *     job_ids: list<int>,
     *     reason: string|null,
     *     inputs: array<string, mixed>,
     *     reminders: list<array{index: int, reason: string, inputs: array<string, mixed>}>,
     *     preview: list<array<string, mixed>>
     * }}
     */
    private function slot(int $block, int $job, int $recipientUserId): array
    {
        $this->block($block);
        $key = $job . ':' . $recipientUserId;

        return [$key, $this->jobs[$block][$key] ?? [
            'index' => $job,
            'recipient_user_id' => $recipientUserId,
            'job_ids' => [],
            'reason' => null,
            'inputs' => [],
            'reminders' => [],
            'preview' => [],
        ]];
    }
}

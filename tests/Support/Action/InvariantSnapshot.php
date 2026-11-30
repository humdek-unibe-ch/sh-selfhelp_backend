<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Action;

/**
 * What the scheduling invariant test looks at for one action at one moment: its jobs (everything that identifies or
 * describes one), the picks of its participants, how many versions and trigger logs it has, and whether it is paused.
 *
 * @phpstan-type JobState array{status: string, reason: string, date: string, user: int|null, action_ref: string, record_ref: string, position: string, arm: string, attempt: int, subject: string}
 */
final class InvariantSnapshot
{
    /**
     * @param array<int, JobState> $jobs by job id
     * @param array<int, string> $assignments the picked block keys (JSON) by participant id
     */
    public function __construct(
        public readonly array $jobs,
        public readonly array $assignments,
        public readonly int $revisions,
        public readonly int $logs,
        public readonly bool $paused,
    ) {
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

/**
 * What {@see ActionSchedulerService::schedule()} did for one action: the jobs, the block by block account of how it
 * got there (the `blocks` of a `TriggerOutcome`, contract C5) and the reasons that kept something from being planned.
 */
final readonly class ActionPlanResult
{
    /**
     * @param list<PlannedJob> $jobs
     * @param list<array<string, mixed>> $blocks
     * @param list<string> $reasons e.g. `plugin_missing`, `condition_error`, `missing_record_date`
     */
    public function __construct(
        public array $jobs,
        public array $blocks,
        public array $reasons = [],
    ) {
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Entity\ScheduledJob;

/**
 * One job of a plan: the row that was created, or, in a dry run (nothing is written), the description of the row that
 * would have been.
 */
final readonly class PlannedJob
{
    /**
     * @param array<string, mixed> $preview what a dry run reports (type, recipient, date, rendered subject); empty for a created job
     */
    public function __construct(
        public ?ScheduledJob $job,
        public array $preview = [],
    ) {
    }

    /** The id of the created job; null in a dry run. */
    public function id(): ?int
    {
        return $this->job?->getId();
    }
}

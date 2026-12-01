<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

use App\Service\Security\CallerHoldingsService;
use App\Service\Security\DataAccessSecurityService;

/**
 * What the person who opens the timeline may see of it: the one place the timeline asks "may this caller read that?".
 *
 * Every answer comes from {@see CallerHoldingsService}, the holdings of the caller loaded once per request. The
 * answers are never written to the audit log: a refusal here only blurs one line of the timeline, it does not refuse
 * the request, so it is not a decision worth an audit row (the request itself was decided, and audited, before).
 *
 * - A record line is clear when the caller holds the read right on the table the record belongs to.
 * - The lines of the automation (jobs, trigger skips) are clear when the caller holds the permission to read scheduled
 *   jobs, and they hide the arm and the texts of a randomized action from a caller who is blinded (contracts C10, C19).
 * - A timeline narrowed to one action is asked for only by a caller who may view that action (the view grant on it, as
 *   the action list needs).
 * - Who is blinded is decided by the caller of this class: the people who may see the arms see them.
 */
final class TimelineViewer
{
    /** @var array<int, bool> table id => whether the caller reads it */
    private array $tables = [];

    /** @var array<int, bool> action id => whether the caller may view it */
    private array $actions = [];

    public function __construct(
        public readonly int $callerId,
        public readonly bool $mayReadJobs,
        public readonly bool $blinded,
        private readonly CallerHoldingsService $holdings,
        private readonly int $tableTypeId,
        private readonly int $actionTypeId,
    ) {
    }

    /** True when the caller holds the read right on the table (the superuser always does). */
    public function mayReadTable(int $tableId): bool
    {
        return $this->tables[$tableId] ??= $this->holdings->holdsGrantBits(
            $this->callerId,
            $this->tableTypeId,
            $tableId,
            DataAccessSecurityService::PERMISSION_READ,
        );
    }

    /** True when the caller holds the view (read) grant on the action (the superuser always does). */
    public function mayViewAction(int $actionId): bool
    {
        return $this->actions[$actionId] ??= $this->holdings->holdsGrantBits(
            $this->callerId,
            $this->actionTypeId,
            $actionId,
            DataAccessSecurityService::PERMISSION_READ,
        );
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

/**
 * What happened, as the participant timeline names it (contract C7, with the analysis marks of C12). The value is the
 * `kind` clients receive and the `kinds` filter accepts.
 */
enum TimelineKind: string
{
    case RecordSaved = 'record_saved';
    case RecordDeleted = 'record_deleted';
    case RecordRestored = 'record_restored';
    case RecordExcluded = 'record_excluded';
    case RecordIncluded = 'record_included';
    case JobPlanned = 'job_planned';
    case JobSent = 'job_sent';
    case JobFailed = 'job_failed';
    case JobSkipped = 'job_skipped';
    case JobCancelled = 'job_cancelled';
    case JobConverted = 'job_converted';
    case JobOpened = 'job_opened';
    case Activity = 'activity';
    case TriggerSkipped = 'trigger_skipped';
    case GroupJoined = 'group_joined';
    case GroupLeft = 'group_left';
    case RoleAdded = 'role_added';
    case RoleRemoved = 'role_removed';

    /** @return list<string> every kind, as the filter spells it */
    public static function values(): array
    {
        return array_map(static fn (self $kind): string => $kind->value, self::cases());
    }

    /** The events of the automation (actions, triggers, jobs): the ones the right to read scheduled jobs opens. */
    public function isAutomation(): bool
    {
        return match ($this) {
            self::JobPlanned, self::JobSent, self::JobFailed, self::JobSkipped, self::JobCancelled, self::JobConverted, self::JobOpened, self::TriggerSkipped => true,
            default => false,
        };
    }

    public function isRecord(): bool
    {
        return match ($this) {
            self::RecordSaved, self::RecordDeleted, self::RecordRestored, self::RecordExcluded, self::RecordIncluded => true,
            default => false,
        };
    }

    public function isMembership(): bool
    {
        return match ($this) {
            self::GroupJoined, self::GroupLeft, self::RoleAdded, self::RoleRemoved => true,
            default => false,
        };
    }
}

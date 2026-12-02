<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

/**
 * A job's schedule cannot be worked out, and the reason is a fact about the data, not a fault of the system
 * (contract C5, step 10): the record has no date in the field the schedule reads (`missing_record_date`) or the value
 * is no date (`invalid_record_date`). The planner plans nothing for that job, names the reason in the trigger log and
 * opens an attention item; the rest of the action is planned as usual.
 */
final class ActionScheduleException extends \RuntimeException
{
    public const MISSING_RECORD_DATE = 'missing_record_date';
    public const INVALID_RECORD_DATE = 'invalid_record_date';

    public function __construct(
        public readonly string $reason,
        public readonly string $fieldKey = '',
    ) {
        parent::__construct($reason . ($fieldKey !== '' ? ' (' . $fieldKey . ')' : ''));
    }
}

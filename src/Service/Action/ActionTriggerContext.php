<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Action;

use App\Entity\DataRow;
use App\Entity\DataTable;

/**
 * Immutable value object describing one action trigger event, as the planner sees it.
 *
 * For a record trigger the table, the row and the values of the record version named by `recordRef` are set; for a
 * trigger that has no record (a group change, a registration, inactivity, a time trigger) `dataTable` and `dataRow` are
 * null and `submittedValues` holds only what the trigger itself knows. Every service of the planning run operates on
 * the same normalized payload.
 */
final class ActionTriggerContext
{
    /**
     * @param array<string, mixed> $submittedValues
     *   The normalized values associated with the trigger (the record's values, plus `record_id`, `id_users`, `trigger_type`).
     * @param string|null $recordRef
     *   Which version of the record triggered this (`record:<id>@v<n>`, C26); null when there is no record.
     * @param array<string, mixed> $extra
     *   What a non-record trigger adds (`group_id`, `period_key`).
     */
    public function __construct(
        public readonly ?DataTable $dataTable,
        public readonly ?DataRow $dataRow,
        public readonly array $submittedValues,
        public readonly string $triggerType,
        public readonly ?int $userId,
        public readonly string $transactionBy,
        public readonly ?string $recordRef = null,
        public readonly array $extra = [],
    ) {
    }
}

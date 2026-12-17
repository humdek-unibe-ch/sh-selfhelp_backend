<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Action;

use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Repository\UserRepository;

/**
 * Builds the normalized trigger context passed into the action runtime.
 *
 * Normalization adds convenience fields such as `record_id`, `id_users`, and
 * `trigger_type` so interpolation and recipient resolution can use a stable payload.
 */
class ActionContextBuilderService
{
    public function __construct(
        private readonly UserRepository $users,
    ) {
    }

    /**
     * @param array<string, mixed> $submittedValues
     *   The values of the record version that triggered the action (or what a trigger without a record knows).
     * @param string|null $recordRef
     *   Which version of the record triggered this (`record:<id>@v<n>`, C26).
     * @param array<string, mixed> $extra
     *   What a trigger without a record adds (`group_id`, `period_key`).
     *
     * @return ActionTriggerContext
     *   The normalized action trigger context used by the planner.
     */
    public function build(
        ?DataTable $dataTable,
        ?DataRow $dataRow,
        array $submittedValues,
        string $triggerType,
        ?int $userId,
        string $transactionBy,
        ?string $recordRef = null,
        array $extra = [],
    ): ActionTriggerContext {
        $normalizedValues = $submittedValues;
        $normalizedValues['record_id'] = $dataRow?->getPublicId();
        $normalizedValues['id_users'] = $userId === null ? null : $this->users->findPublicIdById($userId);
        $normalizedValues['trigger_type'] = $triggerType;

        return new ActionTriggerContext(
            $dataTable,
            $dataRow,
            $normalizedValues,
            $triggerType,
            $userId,
            $transactionBy,
            $recordRef,
            $extra,
        );
    }
}

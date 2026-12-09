<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Action;

use App\Repository\UserRepository;
use App\Util\ActionConfig;

/**
 * Resolves the recipient user ids for an action execution.
 *
 * Recipients are the triggering user, or the members of the selected target groups. Nothing in a submission can
 * name another recipient: the code-based impersonation of earlier versions is gone (contract C6, F344).
 */
class ActionRecipientResolverService
{
    public function __construct(
        private readonly UserRepository $userRepository
    ) {
    }

    /**
     * Resolve the final list of recipient user ids for the current action run.
     *
     * @param array<string, mixed> $runtimeConfig
     *   The fully interpolated runtime action config.
     * @param array<string, mixed> $submittedValues
     *   The values of the triggering record (not used to choose recipients).
     * @param int|null $sourceUserId
     *   The triggering user id, when the action originated from a user save event.
     *
     * @return int[]
     *   A normalized list of positive recipient user ids.
     */
    public function resolve(array $runtimeConfig, array $submittedValues, ?int $sourceUserId): array
    {
        $users = [];

        if (($runtimeConfig[ActionConfig::TARGET_GROUPS] ?? false) === true) {
            $groupNames = [];
            $selectedGroups = $runtimeConfig[ActionConfig::SELECTED_TARGET_GROUPS] ?? [];
            if (is_array($selectedGroups)) {
                foreach ($selectedGroups as $value) {
                    if (is_string($value) && $value !== '') {
                        $groupNames[] = $value;
                    }
                }
            }
            $users = $this->userRepository->findIdsByGroupNames($groupNames);
        } elseif ($sourceUserId !== null) {
            $users = [$sourceUserId];
        }

        $users = array_values(array_unique(array_map('intval', $users)));
        return array_values(array_filter($users, static fn(int $userId): bool => $userId > 0));
    }
}

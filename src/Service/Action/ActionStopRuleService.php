<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Entity\Action;
use App\Repository\ActionRepository;
use App\Util\ActionConfig;

/**
 * The stop rules of an action (contract C5, step 8): reasons to stop sending a participant what the action queued.
 *
 *  - `form_finished` (`data_table_id`): a finished save of that table by the participant cancels the action's queued
 *    jobs about them. Called in the transaction of the record save.
 *  - `group_left` (`group_id`): the participant leaving that group cancels them. Called in the transaction of the
 *    membership change.
 *  - `date` (`at`): a job whose time is after the date is not run; it ends `skipped` with reason `stopped` when the
 *    runner reaches it ({@see isStoppedByDate()}).
 *
 * A cancelled job is marked deleted with reason `stopped`; a skipped one has status `skipped`. Nothing is removed.
 */
final class ActionStopRuleService
{
    public function __construct(
        private readonly ActionRepository $actions,
        private readonly ActionCleanupService $cleanup,
    ) {
    }

    /**
     * A participant finished a form of a table: cancel the queued jobs of the actions that stop on it.
     *
     * @return int how many jobs were cancelled
     */
    public function onFormFinished(int $tableId, int $userId, string $transactionBy): int
    {
        return $this->apply(ActionConfig::STOP_RULE_FORM_FINISHED, 'data_table_id', $tableId, $userId, $transactionBy);
    }

    /**
     * A participant left a group: cancel the queued jobs of the actions that stop on it.
     *
     * @return int how many jobs were cancelled
     */
    public function onGroupLeft(int $userId, int $groupId, string $transactionBy): int
    {
        return $this->apply(ActionConfig::STOP_RULE_GROUP_LEFT, 'group_id', $groupId, $userId, $transactionBy);
    }

    /**
     * Whether a `date` stop rule of the action keeps a job planned for `$runAt` from running.
     *
     * @param array<string, mixed> $config the action's config (as saved in the version the job was planned from)
     */
    public static function isStoppedByDate(array $config, \DateTimeInterface $runAt): bool
    {
        foreach (self::rulesOf($config) as $rule) {
            if (($rule['kind'] ?? null) !== ActionConfig::STOP_RULE_DATE || !is_string($rule['at'] ?? null)) {
                continue;
            }
            try {
                $stopAt = new \DateTimeImmutable($rule['at'], new \DateTimeZone('UTC'));
            } catch (\Exception) {
                continue;
            }
            if ($runAt > $stopAt) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stop rules in an action config, as a list of arrays.
     *
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    public static function rulesOf(array $config): array
    {
        $rules = $config[ActionConfig::STOP_RULES] ?? null;
        if (!is_array($rules)) {
            return [];
        }
        $out = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $entry = [];
            foreach ($rule as $key => $value) {
                $entry[(string) $key] = $value;
            }
            $out[] = $entry;
        }

        return $out;
    }

    private function apply(string $kind, string $field, int $subjectId, int $userId, string $transactionBy): int
    {
        $cancelled = 0;
        foreach ($this->actions->findLiveWithStopRules() as $action) {
            if (!$this->stopsOn($action, $kind, $field, $subjectId)) {
                continue;
            }
            $cancelled += $this->cleanup->cancelQueuedForActionAndSubject((int) $action->getId(), $userId, $transactionBy, ActionCleanupService::REASON_STOPPED);
        }

        return $cancelled;
    }

    private function stopsOn(Action $action, string $kind, string $field, int $subjectId): bool
    {
        $decoded = json_decode((string) $action->getConfig(), true);
        if (!is_array($decoded)) {
            return false;
        }
        $config = [];
        foreach ($decoded as $key => $value) {
            $config[(string) $key] = $value;
        }
        foreach (self::rulesOf($config) as $rule) {
            if (($rule['kind'] ?? null) === $kind && is_numeric($rule[$field] ?? null) && (int) $rule[$field] === $subjectId) {
                return true;
            }
        }

        return false;
    }
}

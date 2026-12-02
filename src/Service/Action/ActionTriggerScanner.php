<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Entity\Action;
use App\Repository\ActionRepository;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\LookupService;
use App\Service\Core\UserClock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Finds the participants a time-based trigger applies to and queues their planning jobs (contract C5, step 7).
 *
 *  - `user_inactive`: a user whose last sign-in is at least `inactive_days` old on their own clock, and for whom the
 *    action has no trigger log since that sign-in, triggers once. One trigger per inactivity period: signing in again
 *    starts a new period.
 *  - `time`: once per local day, from `time.at` on, for each member of `group_ids` (any user when none are named), in the
 *    member's own timezone and on their own clock, on the weekdays in `time.days_of_week` (every day when none).
 *
 * Both are called by core recurring jobs ({@see CoreRecurringJobs}) and queue the same `action_plan` job as any other
 * trigger, with the action pinned at the version it has now (C16). A paused action is not scanned: nothing happens, so
 * there is nothing to log. Every clock decision asks {@see UserClock} with the user (rule 11: a test participant's clock
 * may be ahead).
 */
final class ActionTriggerScanner
{
    /** How many participants one action triggers per scan; the rest follow at the next scan. */
    private const BATCH = 500;

    private const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    public function __construct(
        private readonly ActionRepository $actions,
        private readonly ActionPlanQueue $queue,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserClock $clock,
        private readonly CmsPreferenceService $preferences,
    ) {
    }

    /**
     * Queue the plan of every participant an inactivity trigger applies to.
     *
     * @return int how many participants were triggered
     */
    public function scanInactive(): int
    {
        $triggered = 0;
        foreach ($this->actions->findLiveByTrigger(LookupService::ACTION_TRIGGER_TYPES_USER_INACTIVE) as $action) {
            if ($action->isPaused()) {
                continue;
            }
            $days = $this->intOf($action->getTriggerConfig()['inactive_days'] ?? null);
            if ($days < 1) {
                continue;
            }

            $sql = 'SELECT u.id AS id, u.last_login AS last_login
                      FROM users u
                     WHERE u.blocked = 0
                       AND u.last_login IS NOT NULL
                       AND u.last_login <= DATE_SUB(DATE_ADD(:now, INTERVAL u.test_clock_offset_seconds SECOND), INTERVAL :days DAY)
                       AND NOT EXISTS (
                           SELECT 1 FROM action_trigger_logs l
                            WHERE l.id_actions = :action AND l.id_users = u.id AND l.occurred_at > u.last_login
                       )';
            $params = ['now' => $this->clock->realNow()->format('Y-m-d H:i:s'), 'days' => $days, 'action' => (int) $action->getId()];
            $types = [];
            $groupIds = $this->queue->groupIdsOf($action);
            if ($groupIds !== []) {
                $sql .= ' AND EXISTS (SELECT 1 FROM rel_groups_users gu WHERE gu.id_users = u.id AND gu.id_groups IN (:groups))';
                $params['groups'] = $groupIds;
                $types['groups'] = ArrayParameterType::INTEGER;
            }
            $sql .= ' ORDER BY u.id LIMIT ' . self::BATCH;

            foreach ($this->connection()->fetchAllAssociative($sql, $params, $types) as $row) {
                $userId = $this->intOf($row['id'] ?? null);
                if ($userId < 1) {
                    continue;
                }
                // The trigger log of this period is written when the plan runs. A plan that is queued but has not run
                // yet is this period's trigger: a second scan must not queue another one.
                $lastLogin = $this->textOf($row['last_login'] ?? '');
                if ($lastLogin !== '' && $this->planQueued((int) $action->getId(), $userId, new \DateTimeImmutable($lastLogin, new \DateTimeZone('UTC')))) {
                    continue;
                }
                $this->queue->queueForUser(
                    LookupService::ACTION_TRIGGER_TYPES_USER_INACTIVE,
                    $userId,
                    LookupService::TRANSACTION_BY_BY_SYSTEM,
                    ['inactive_days' => $days, 'period_key' => 'login:' . $this->textOf($row['last_login'] ?? '')],
                    [$action],
                );
                ++$triggered;
            }
        }

        return $triggered;
    }

    /**
     * Queue the plan of every participant whose local time of day has come for a time trigger.
     *
     * @return int how many participants were triggered
     */
    public function scanTime(): int
    {
        $triggered = 0;
        foreach ($this->actions->findLiveByTrigger(LookupService::ACTION_TRIGGER_TYPES_TIME) as $action) {
            if ($action->isPaused()) {
                continue;
            }
            $time = $action->getTriggerConfig()['time'] ?? null;
            $at = is_array($time) && is_string($time['at'] ?? null) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time['at']) === 1 ? $time['at'] : null;
            if ($at === null) {
                continue;
            }
            $weekdays = $this->weekdaysOf($time);

            foreach ($this->members($action) as $member) {
                $local = $this->clock->now($member['id'])->setTimezone($this->zoneOf($member['timezone']));
                if ($weekdays !== [] && !in_array(self::DAYS[(int) $local->format('w')], $weekdays, true)) {
                    continue;
                }
                if ($local->format('H:i') < $at) {
                    continue;
                }

                $localDate = $local->format('Y-m-d');
                $periodStartUtc = new \DateTimeImmutable($localDate . ' 00:00:00', $local->getTimezone());
                if ($this->alreadyTriggered((int) $action->getId(), $member['id'], $periodStartUtc->setTimezone(new \DateTimeZone('UTC')))) {
                    continue;
                }

                $this->queue->queueForUser(
                    LookupService::ACTION_TRIGGER_TYPES_TIME,
                    $member['id'],
                    LookupService::TRANSACTION_BY_BY_SYSTEM,
                    ['local_date' => $localDate, 'period_key' => 'day:' . $localDate, 'at' => $at],
                    [$action],
                );
                ++$triggered;
            }
        }

        return $triggered;
    }

    /**
     * The participants of a time-triggered action: members of its groups, or every user when it names none.
     *
     * @return list<array{id: int, timezone: string|null}>
     */
    private function members(Action $action): array
    {
        $sql = 'SELECT u.id AS id, tz.lookup_code AS timezone
                  FROM users u
                  LEFT JOIN lookups tz ON tz.id = u.id_timezones
                 WHERE u.blocked = 0';
        $params = [];
        $types = [];
        $groupIds = $this->queue->groupIdsOf($action);
        if ($groupIds !== []) {
            $sql .= ' AND EXISTS (SELECT 1 FROM rel_groups_users gu WHERE gu.id_users = u.id AND gu.id_groups IN (:groups))';
            $params['groups'] = $groupIds;
            $types['groups'] = ArrayParameterType::INTEGER;
        }
        $sql .= ' ORDER BY u.id';

        $members = [];
        foreach ($this->connection()->fetchAllAssociative($sql, $params, $types) as $row) {
            $id = $this->intOf($row['id'] ?? null);
            if ($id > 0) {
                $members[] = ['id' => $id, 'timezone' => is_string($row['timezone'] ?? null) ? $row['timezone'] : null];
            }
        }

        return $members;
    }

    /** Whether the action already triggered for the participant in the local day that began at `$sinceUtc`, planned or failed. */
    private function alreadyTriggered(int $actionId, int $userId, \DateTimeImmutable $sinceUtc): bool
    {
        return $this->connection()->fetchOne(
            'SELECT 1 FROM action_trigger_logs WHERE id_actions = :action AND id_users = :user AND occurred_at >= :since LIMIT 1',
            ['action' => $actionId, 'user' => $userId, 'since' => $sinceUtc->format('Y-m-d H:i:s')],
        ) !== false || $this->planQueued($actionId, $userId, $sinceUtc);
    }

    /** A planning job of the same trigger that has not run yet counts as the trigger of that day. */
    private function planQueued(int $actionId, int $userId, \DateTimeImmutable $sinceUtc): bool
    {
        return $this->connection()->fetchOne(
            "SELECT 1
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = 'jobTypes' AND jt.lookup_code = :type
         INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = 'scheduledJobsStatus' AND st.lookup_code IN ('queued', 'running')
              WHERE sj.id_subject_users = :user
                AND sj.date_to_be_executed >= :since
                AND JSON_SEARCH(sj.config, 'one', :pattern, NULL, '\$.actions[*].action_ref') IS NOT NULL
              LIMIT 1",
            [
                'type' => LookupService::JOB_TYPES_ACTION_PLAN,
                'user' => $userId,
                'since' => $sinceUtc->format('Y-m-d H:i:s'),
                'pattern' => 'action:' . $actionId . '@v%',
            ],
        ) !== false;
    }

    /**
     * @param array<mixed> $time
     * @return list<string> lower-case three-letter weekdays
     */
    private function weekdaysOf(array $time): array
    {
        $days = $time['days_of_week'] ?? null;
        if (!is_array($days)) {
            return [];
        }
        $out = [];
        foreach ($days as $day) {
            $short = is_string($day) ? strtolower(substr(trim($day), 0, 3)) : '';
            if (in_array($short, self::DAYS, true)) {
                $out[] = $short;
            }
        }

        return array_values(array_unique($out));
    }

    /** The zone of a member: their own, else the platform default (asked only when a member has none), else UTC. */
    private function zoneOf(?string $timezone): \DateTimeZone
    {
        return $this->zoneNamed($timezone)
            ?? $this->zoneNamed($this->preferences->getDefaultTimezoneCode())
            ?? new \DateTimeZone('UTC');
    }

    private function zoneNamed(?string $name): ?\DateTimeZone
    {
        if ($name === null || $name === '') {
            return null;
        }
        try {
            return new \DateTimeZone($name);
        } catch (\Exception) {
            return null;
        }
    }

    private function intOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function textOf(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

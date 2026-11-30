<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

use App\Service\Action\ActionBlinding;
use Doctrine\DBAL\Connection;

/**
 * The skips of the participant timeline: an action fired for the participant and planned nothing (contract C5, C7).
 *
 * A trigger that planned jobs is no line of its own: its jobs are (`job_planned`, linked to the record that caused
 * them). A trigger that planned nothing would leave no trace on the timeline otherwise, and "why did the participant not
 * get the message" is the question the timeline is opened for. One bounded query reads the newest skips of the
 * participant with the action name joined in.
 *
 * A skip of a randomized action shows a blinded caller the action-level reason and nothing else: no block, no value a
 * condition was judged on (contract C10, C19).
 *
 * A request narrowed to one action (`action_id`) reads only the skips of that action, before the `LIMIT` of the query
 * ({@see TimelineSql::action()}).
 */
final class TriggerTimelineSource
{
    public const NEUTRAL_TITLE = 'An action you cannot read';

    /** What a reason code of the trigger log says in words. An unknown code is shown as its words. */
    private const REASON_TEXT = [
        'condition_false' => 'its condition was not met',
        'condition_error' => 'its condition could not be judged',
        'no_recipient' => 'nobody was left to send to',
        'paused' => 'the action was paused',
        'stopped' => 'a stop rule applied',
        'error' => 'planning failed',
        'arm_removed' => 'the participant\'s arm no longer exists in this version',
        'plugin_missing' => 'the plugin of a job is not installed',
        'missing_record_date' => 'the record has no date to plan from',
        'invalid_record_date' => 'the record date cannot be read',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly ActionBlinding $blinding,
    ) {
    }

    /**
     * @return list<TimelineEvent> up to `limit + 1` skips, newest first, inside the window
     */
    public function collect(int $userId, TimelineWindow $window, TimelineViewer $viewer): array
    {
        if (!$window->wants(TimelineKind::TriggerSkipped)) {
            return [];
        }

        $parameters = ['user' => $userId];
        $sql = sprintf(
            'SELECT l.id, l.id_actions, l.action_ref, l.record_ref, l.trigger_type, l.occurred_at, l.outcome, a.name AS action_name'
            . ' FROM action_trigger_logs l'
            . ' LEFT JOIN actions a ON a.id = l.id_actions'
            . ' WHERE l.id_users = :user'
            // A log still being written holds `planned: false` and no reason yet; only a finished skip names its reason.
            . " AND JSON_EXTRACT(l.outcome, '$.planned') = CAST('false' AS JSON) AND JSON_EXTRACT(l.outcome, '$.reason') IS NOT NULL"
            . '%s%s ORDER BY l.occurred_at DESC, l.id DESC LIMIT %d',
            TimelineSql::action('l.id_actions', $window, 'trg', $parameters),
            TimelineSql::window('l.occurred_at', 'l.id', TimelinePosition::RANK_TRIGGER, $window, 'trg', $parameters),
            $window->limit + 1,
        );

        $rows = $this->connection->fetchAllAssociative($sql, $parameters);
        $randomized = $viewer->blinded
            ? $this->blinding->randomizedAmong($this->actionIds($rows))
            : [];

        $events = [];
        foreach ($rows as $row) {
            $event = $this->event(TimelineSql::keyed($row), $viewer, $randomized);
            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     *
     * @return list<int>
     */
    private function actionIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = TimelineSql::intOrNull($row['id_actions'] ?? null);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, true> $randomized the actions a blinded caller may not see the arms of
     */
    private function event(array $row, TimelineViewer $viewer, array $randomized): ?TimelineEvent
    {
        $seconds = TimelineSql::seconds($row['occurred_at']);
        if ($seconds === null) {
            return null;
        }

        $logId = TimelineSql::int($row['id']);
        $actionId = TimelineSql::int($row['id_actions']);
        $recordRef = TimelineSql::text($row['record_ref']);
        $position = new TimelinePosition($seconds, TimelinePosition::RANK_TRIGGER, $logId);
        $id = sprintf('trigger_log:%d:skipped', $logId);
        $meta = ['trigger_log_id' => $logId, 'record_ref' => $recordRef];

        if (!$viewer->mayReadJobs) {
            return new TimelineEvent($position, $id, TimelineKind::TriggerSkipped, ['user_id' => null, 'label' => null, 'kind' => 'system'], [], self::NEUTRAL_TITLE, null, false, [], $meta);
        }

        $outcome = TimelineSql::keyed(TimelineSql::json($row['outcome']) ?? []);
        if (isset($randomized[$actionId]) || ($viewer->blinded && ActionBlinding::outcomeIsRandomized($outcome))) {
            $outcome = $this->blinding->blindOutcome($outcome);
        }

        $reason = is_string($outcome['reason'] ?? null) ? $outcome['reason'] : null;
        $actionName = TimelineSql::text($row['action_name']) ?? 'action ' . $actionId;
        $actionRef = TimelineSql::text($row['action_ref']);

        $refs = ['trigger_log_id' => $logId, 'action_id' => $actionId];
        if ($actionRef !== null) {
            $refs['action_ref'] = $actionRef;
        }
        if ($recordRef !== null) {
            $refs['record_ref'] = $recordRef;
        }

        return new TimelineEvent(
            $position,
            $id,
            TimelineKind::TriggerSkipped,
            TimelineActor::system(),
            $refs,
            sprintf('The action "%s" planned nothing: %s', self::clip($actionName), $this->reasonText($reason)),
            [
                'action' => ['id' => $actionId, 'name' => $actionName, 'ref' => $actionRef],
                'trigger' => TimelineSql::text($row['trigger_type']),
                'reason' => $reason,
                'arm' => $this->arm($outcome),
                'blocks' => $this->blocks($outcome),
            ],
            true,
            [],
            $meta,
        );
    }

    /**
     * What each block of the action decided and which of its jobs found no one to plan for, without the values a
     * condition was judged on (the trigger log of the action keeps those).
     *
     * @param array<string, mixed> $outcome
     *
     * @return list<array{index: int, picked: bool|null, reason: string|null, jobs: list<array{index: int, recipient_user_id: int|null, reason: string}>}>
     */
    private function blocks(array $outcome): array
    {
        $blocks = [];
        $list = $outcome['blocks'] ?? [];
        foreach (is_array($list) ? $list : [] as $position => $block) {
            if (!is_array($block)) {
                continue;
            }

            $jobs = [];
            $stored = $block['jobs'] ?? [];
            foreach (is_array($stored) ? $stored : [] as $job) {
                if (is_array($job) && is_string($job['reason'] ?? null)) {
                    $jobs[] = [
                        'index' => TimelineSql::int($job['index'] ?? 0),
                        'recipient_user_id' => TimelineSql::intOrNull($job['recipient_user_id'] ?? null),
                        'reason' => $job['reason'],
                    ];
                }
            }

            $blocks[] = [
                'index' => TimelineSql::int($block['index'] ?? $position),
                'picked' => is_bool($block['picked'] ?? null) ? $block['picked'] : null,
                'reason' => is_string($block['reason'] ?? null) ? $block['reason'] : null,
                'jobs' => $jobs,
            ];
        }

        return $blocks;
    }

    /**
     * The block keys a randomized plan picked for the participant; null when the plan drew none or the arm is hidden from
     * the caller (a blinded outcome carries no arm).
     *
     * @param array<string, mixed> $outcome
     *
     * @return list<string>|null
     */
    private function arm(array $outcome): ?array
    {
        $arm = $outcome['arm'] ?? null;
        if (!is_array($arm)) {
            return null;
        }

        return array_values(array_filter($arm, is_string(...)));
    }

    private function reasonText(?string $reason): string
    {
        if ($reason === null) {
            return 'no reason was recorded';
        }

        return self::REASON_TEXT[$reason] ?? str_replace('_', ' ', $reason);
    }

    private static function clip(string $text): string
    {
        return mb_strlen($text) > 100 ? mb_substr($text, 0, 99) . '…' : $text;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

use App\Entity\ScheduledJobRecipient;
use App\Service\Action\ActionBlinding;
use App\Service\CMS\OnBehalf\UserLabel;
use App\Service\Core\LookupService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The job events of the participant timeline: every scheduled job of the participant, and every job made about them for
 * somebody else, becomes up to two lines (planned, and what became of it) plus a line for each time its texts were
 * brought to a newer version of the action (contract C5, C7, C16).
 *
 * - `job_planned`: the job exists. Its time is the time it was planned; it says when it is due.
 * - `job_sent` / `job_failed` / `job_skipped`: the job ended; the time is the time it ended. A delivery that could not
 *   be confirmed counts as failed. The internal planning jobs (`action_plan`) are no lines, except one that failed.
 * - `job_cancelled`: a person cancelled or removed the job, or an erasure did; the time comes from the journal of the
 *   job (`transactions`), or, for an erasure, from the time the job was redacted.
 * - `job_converted`: the texts of a queued job were replaced by those of a newer version of the action.
 * - `job_opened`: the recipient opened the push; the time is `opened_at`.
 *
 * Five bounded queries (one per stream) read the newest rows of each stream with the recipient, the action and the
 * lookups joined in, so a page costs the same however many events it holds. The two streams that read `transactions`
 * start from the jobs of the participant and look the rows up by table and row (`idx_transactions_table_entry`).
 *
 * A caller without the right to read scheduled jobs sees a neutral line for each (time and kind only). A blinded caller
 * sees the job of a randomized action without its arm, its block and its texts (contract C10, C19).
 *
 * A request narrowed to one action (`action_id`) reads only the jobs of that action, in each of the four queries before
 * its `LIMIT`, so a page and its cursor follow the filtered stream ({@see TimelineSql::action()}).
 */
final class JobTimelineSource
{
    public const NEUTRAL_TITLE = 'A scheduled job you cannot read';

    /**
     * What the journal of a job starts with when the job is cancelled or marked deleted, as `LIKE` patterns. A line of the
     * journal is a JSON object whose first key is the sentence (`TransactionService`), so a pattern that opens with it
     * cannot match a sentence that merely appears in the data of a job. `ScheduledJobStatusService` logs "Job cancelled by
     * user" and "Job marked as deleted", `ActionCleanupService` logs "Scheduled job marked as deleted (<reason>)". A test
     * ends a job through each of these paths, so a changed sentence is caught.
     */
    private const CANCEL_MARKERS = [
        '{"verbal_log":"Job cancelled by user"%',
        '{"verbal_log":"Job marked as deleted"%',
        '{"verbal_log":"Scheduled job marked as deleted (%',
    ];

    /** What the journal of a job starts with when `ActionQueuedJobService` applies the texts of a newer version to it. */
    private const CONVERT_MARKER = '{"verbal_log":"Texts applied from %';

    /** The line `ActionQueuedJobService` writes: "Texts applied from <new ref> to a job planned from <old ref>". */
    private const CONVERT_PATTERN = '/Texts applied from (\S+?) to a job planned from ([^\s",}]+)/';

    /** The kind a job that ended in this status becomes. */
    private const OUTCOME_KIND_OF_STATUS = [
        LookupService::SCHEDULED_JOBS_STATUS_DONE => TimelineKind::JobSent,
        LookupService::SCHEDULED_JOBS_STATUS_FAILED => TimelineKind::JobFailed,
        LookupService::SCHEDULED_JOBS_STATUS_DELIVERY_UNKNOWN => TimelineKind::JobFailed,
        LookupService::SCHEDULED_JOBS_STATUS_SKIPPED => TimelineKind::JobSkipped,
        LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_NOTIFICATIONS => TimelineKind::JobSkipped,
        LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_EMAILS => TimelineKind::JobSkipped,
    ];

    private const COLUMNS = 'j.id, j.date_create, j.date_to_be_executed, j.date_executed, j.description, j.action_ref, j.record_ref,'
        . ' j.position, j.arm, j.reason, j.attempt, j.redacted_at, j.id_users, j.id_actions, j.id_action_trigger_logs,'
        . ' jt.lookup_code AS job_type, js.lookup_code AS job_status, a.name AS action_name,'
        . ' rem.id_parent_scheduled_jobs AS parent_job_id';

    private const JOINS = ' JOIN lookups jt ON jt.id = j.id_job_types JOIN lookups js ON js.id = j.id_job_status'
        . ' LEFT JOIN actions a ON a.id = j.id_actions LEFT JOIN scheduled_job_reminders rem ON rem.id_scheduled_jobs = j.id'
        . ' LEFT JOIN users ru ON ru.id = j.id_users';

    /** The jobs of the participant: sent to them, or about them. */
    private const OF_USER = '(j.id_users = :user OR j.id_subject_users = :user)';

    private const TYPE_WORD = [
        LookupService::JOB_TYPES_EMAIL => 'email',
        LookupService::JOB_TYPES_NOTIFICATION => 'notification',
        LookupService::JOB_TYPES_TASK => 'task',
        LookupService::JOB_TYPES_ACTION_PLAN => 'planning step',
    ];

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<TimelineEvent> up to `limit + 1` events per stream, newest first within a stream, inside the window
     */
    public function collect(int $userId, TimelineWindow $window, TimelineViewer $viewer): array
    {
        $events = [];
        if ($window->wants(TimelineKind::JobPlanned)) {
            array_push($events, ...$this->events($this->plannedRows($userId, $window), TimelineKind::JobPlanned, $viewer));
        }

        $statuses = [];
        foreach (self::OUTCOME_KIND_OF_STATUS as $status => $kind) {
            if ($window->wants($kind)) {
                $statuses[] = $status;
            }
        }
        if ($statuses !== []) {
            array_push($events, ...$this->events($this->outcomeRows($userId, $window, $statuses), null, $viewer));
        }

        if ($window->wants(TimelineKind::JobCancelled)) {
            array_push($events, ...$this->events($this->cancelledRows($userId, $window), TimelineKind::JobCancelled, $viewer));
        }
        if ($window->wants(TimelineKind::JobConverted)) {
            array_push($events, ...$this->events($this->convertedRows($userId, $window), TimelineKind::JobConverted, $viewer));
        }
        if ($window->wants(TimelineKind::JobOpened)) {
            array_push($events, ...$this->events($this->openedRows($userId, $window), TimelineKind::JobOpened, $viewer));
        }

        return $events;
    }

    /** @return list<array<string, mixed>> */
    private function openedRows(int $userId, TimelineWindow $window): array
    {
        $parameters = [
            'user' => $userId,
            'channel' => ScheduledJobRecipient::CHANNEL_NOTIFICATION,
        ];
        $sql = sprintf(
            'SELECT %s, %s AS recipient_label, r.opened_at AS event_at FROM scheduled_jobs j%s'
            . ' JOIN scheduled_job_recipients r ON r.id_scheduled_jobs = j.id AND r.id_users = :user AND r.channel = :channel'
            . ' WHERE %s AND r.opened_at IS NOT NULL%s%s ORDER BY r.opened_at DESC, j.id DESC LIMIT %d',
            self::COLUMNS,
            UserLabel::sql('ru'),
            self::JOINS,
            self::OF_USER,
            TimelineSql::action('j.id_actions', $window, 'jop', $parameters),
            TimelineSql::window('r.opened_at', 'j.id', TimelinePosition::RANK_JOB_OPENED, $window, 'jop', $parameters),
            $window->limit + 1,
        );

        return $this->fetch($sql, $parameters, []);
    }

    /** @return list<array<string, mixed>> */
    private function plannedRows(int $userId, TimelineWindow $window): array
    {
        $parameters = ['user' => $userId, 'plan_type' => LookupService::JOB_TYPES_ACTION_PLAN];
        $sql = sprintf(
            'SELECT %s, %s AS recipient_label, j.date_create AS event_at FROM scheduled_jobs j%s'
            . ' WHERE %s AND jt.lookup_code <> :plan_type%s%s ORDER BY j.date_create DESC, j.id DESC LIMIT %d',
            self::COLUMNS,
            UserLabel::sql('ru'),
            self::JOINS,
            self::OF_USER,
            TimelineSql::action('j.id_actions', $window, 'jpl', $parameters),
            TimelineSql::window('j.date_create', 'j.id', TimelinePosition::RANK_JOB_PLANNED, $window, 'jpl', $parameters),
            $window->limit + 1,
        );

        return $this->fetch($sql, $parameters, []);
    }

    /**
     * @param list<string> $statuses
     *
     * @return list<array<string, mixed>>
     */
    private function outcomeRows(int $userId, TimelineWindow $window, array $statuses): array
    {
        $time = 'COALESCE(j.date_executed, j.date_to_be_executed)';
        $parameters = [
            'user' => $userId,
            'statuses' => $statuses,
            'plan_type' => LookupService::JOB_TYPES_ACTION_PLAN,
            'failed' => LookupService::SCHEDULED_JOBS_STATUS_FAILED,
        ];
        // The planning steps are internal: only one that failed is a line, because it is why nothing was planned.
        $sql = sprintf(
            'SELECT %s, %s AS recipient_label, %s AS event_at FROM scheduled_jobs j%s'
            . ' WHERE %s AND js.lookup_code IN (:statuses) AND (jt.lookup_code <> :plan_type OR js.lookup_code = :failed)%s%s'
            . ' ORDER BY event_at DESC, j.id DESC LIMIT %d',
            self::COLUMNS,
            UserLabel::sql('ru'),
            $time,
            self::JOINS,
            self::OF_USER,
            TimelineSql::action('j.id_actions', $window, 'jou', $parameters),
            TimelineSql::window($time, 'j.id', TimelinePosition::RANK_JOB_OUTCOME, $window, 'jou', $parameters),
            $window->limit + 1,
        );

        return $this->fetch($sql, $parameters, ['statuses' => ArrayParameterType::STRING]);
    }

    /** @return list<array<string, mixed>> */
    private function cancelledRows(int $userId, TimelineWindow $window): array
    {
        $time = 'COALESCE(tx.transaction_time, j.redacted_at)';
        $parameters = [
            'user' => $userId,
            'statuses' => [LookupService::SCHEDULED_JOBS_STATUS_CANCELLED, LookupService::SCHEDULED_JOBS_STATUS_DELETED],
            'plan_type' => LookupService::JOB_TYPES_ACTION_PLAN,
            'cancel_a' => self::CANCEL_MARKERS[0],
            'cancel_b' => self::CANCEL_MARKERS[1],
            'cancel_c' => self::CANCEL_MARKERS[2],
        ];
        // The last line of the journal of the job that says it was cancelled gives the time and the person; a job an
        // erasure cancelled has none, and its redaction time is the time of the erasure.
        $sql = sprintf(
            'SELECT %s, %s AS recipient_label, %s AS event_at, tx.id_users AS tx_user_id, %s AS tx_user_label FROM scheduled_jobs j%s'
            . " LEFT JOIN transactions tx ON tx.id = (SELECT MAX(t.id) FROM transactions t WHERE t.table_name = 'scheduled_jobs' AND t.id_table_name = j.id"
            . ' AND (t.transaction_log LIKE :cancel_a OR t.transaction_log LIKE :cancel_b OR t.transaction_log LIKE :cancel_c))'
            . ' LEFT JOIN users tu ON tu.id = tx.id_users'
            . ' WHERE %s AND js.lookup_code IN (:statuses) AND jt.lookup_code <> :plan_type AND %s IS NOT NULL%s%s'
            . ' ORDER BY event_at DESC, j.id DESC LIMIT %d',
            self::COLUMNS,
            UserLabel::sql('ru'),
            $time,
            UserLabel::sql('tu'),
            self::JOINS,
            self::OF_USER,
            $time,
            TimelineSql::action('j.id_actions', $window, 'jca', $parameters),
            TimelineSql::window($time, 'j.id', TimelinePosition::RANK_JOB_OUTCOME, $window, 'jca', $parameters),
            $window->limit + 1,
        );

        return $this->fetch($sql, $parameters, ['statuses' => ArrayParameterType::STRING]);
    }

    /** @return list<array<string, mixed>> */
    private function convertedRows(int $userId, TimelineWindow $window): array
    {
        $parameters = ['user' => $userId, 'plan_type' => LookupService::JOB_TYPES_ACTION_PLAN, 'convert' => self::CONVERT_MARKER];
        // Starts from the jobs of the participant (few, by index) and finds their journal by table and row.
        $sql = sprintf(
            'SELECT %s, %s AS recipient_label, tx.transaction_time AS event_at, tx.id AS tx_id, tx.id_users AS tx_user_id, %s AS tx_user_label,'
            . ' tx.transaction_log AS tx_log FROM scheduled_jobs j'
            . " STRAIGHT_JOIN transactions tx ON tx.table_name = 'scheduled_jobs' AND tx.id_table_name = j.id%s"
            . ' LEFT JOIN users tu ON tu.id = tx.id_users'
            . ' WHERE %s AND tx.transaction_log LIKE :convert AND jt.lookup_code <> :plan_type%s%s'
            . ' ORDER BY tx.transaction_time DESC, tx.id DESC LIMIT %d',
            self::COLUMNS,
            UserLabel::sql('ru'),
            UserLabel::sql('tu'),
            self::JOINS,
            self::OF_USER,
            TimelineSql::action('j.id_actions', $window, 'jco', $parameters),
            TimelineSql::window('tx.transaction_time', 'tx.id', TimelinePosition::RANK_JOB_CONVERTED, $window, 'jco', $parameters),
            $window->limit + 1,
        );

        return $this->fetch($sql, $parameters, []);
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, ArrayParameterType> $types
     *
     * @return list<array<string, mixed>>
     */
    private function fetch(string $sql, array $parameters, array $types): array
    {
        return array_map(
            TimelineSql::keyed(...),
            $this->connection->fetchAllAssociative($sql, $parameters, $types),
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param TimelineKind|null $kind the kind every row becomes; null: the kind of each row's status
     *
     * @return list<TimelineEvent>
     */
    private function events(array $rows, ?TimelineKind $kind, TimelineViewer $viewer): array
    {
        $events = [];
        foreach ($rows as $row) {
            $rowKind = $kind ?? self::OUTCOME_KIND_OF_STATUS[TimelineSql::text($row['job_status']) ?? ''] ?? null;
            $event = $rowKind === null ? null : $this->event($row, $rowKind, $viewer);
            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /** @param array<string, mixed> $row */
    private function event(array $row, TimelineKind $kind, TimelineViewer $viewer): ?TimelineEvent
    {
        $seconds = TimelineSql::seconds($row['event_at']);
        if ($seconds === null) {
            return null;
        }

        $jobId = TimelineSql::int($row['id']);
        $rank = match ($kind) {
            TimelineKind::JobPlanned => TimelinePosition::RANK_JOB_PLANNED,
            TimelineKind::JobConverted => TimelinePosition::RANK_JOB_CONVERTED,
            TimelineKind::JobOpened => TimelinePosition::RANK_JOB_OPENED,
            default => TimelinePosition::RANK_JOB_OUTCOME,
        };
        $transactionId = TimelineSql::intOrNull($row['tx_id'] ?? null);
        $position = new TimelinePosition($seconds, $rank, $kind === TimelineKind::JobConverted ? ($transactionId ?? $jobId) : $jobId);
        $id = $kind === TimelineKind::JobConverted
            ? sprintf('job:%d:converted:%d', $jobId, $transactionId ?? 0)
            : sprintf('job:%d:%s', $jobId, substr($kind->value, strlen('job_')));
        $parentJobId = TimelineSql::intOrNull($row['parent_job_id']);
        $meta = [
            'job_id' => $jobId,
            'record_ref' => TimelineSql::text($row['record_ref']),
            'parent_job_id' => $parentJobId,
            'trigger_log_id' => TimelineSql::intOrNull($row['id_action_trigger_logs']),
        ];

        if (!$viewer->mayReadJobs) {
            return new TimelineEvent($position, $id, $kind, ['user_id' => null, 'label' => null, 'kind' => $this->actorKindOf($kind)], [], self::NEUTRAL_TITLE, null, false, [], $meta);
        }

        $status = TimelineSql::text($row['job_status']) ?? '';
        $type = TimelineSql::text($row['job_type']) ?? '';
        $blinded = $viewer->blinded && is_array(TimelineSql::json($row['arm']));
        $reminder = $parentJobId !== null;
        $description = $blinded ? ActionBlinding::HIDDEN_TEXT : TimelineSql::text($row['description']);
        $redacted = TimelineSql::text($row['redacted_at']) !== null;

        $refs = ['job_id' => $jobId];
        foreach (['action_id' => 'id_actions', 'trigger_log_id' => 'id_action_trigger_logs'] as $key => $column) {
            $value = TimelineSql::intOrNull($row[$column]);
            if ($value !== null) {
                $refs[$key] = $value;
            }
        }
        foreach (['action_ref' => 'action_ref', 'record_ref' => 'record_ref'] as $key => $column) {
            $value = TimelineSql::text($row[$column]);
            if ($value !== null) {
                $refs[$key] = $value;
            }
        }

        $recipientId = TimelineSql::intOrNull($row['id_users']);
        $reason = TimelineSql::text($row['reason']);
        $detail = [
            'job' => [
                'id' => $jobId,
                'type' => $type,
                'status' => $status,
                'attempt' => TimelineSql::int($row['attempt'], 1),
                'reminder' => $reminder,
                'redacted' => $redacted,
                'planned_at' => TimelineSql::iso($row['date_create']),
                'due_at' => TimelineSql::iso($row['date_to_be_executed']),
                'executed_at' => TimelineSql::iso($row['date_executed']),
                'reason' => $reason,
            ],
            'description' => $description,
            'action' => TimelineSql::intOrNull($row['id_actions']) === null ? null : [
                'id' => TimelineSql::int($row['id_actions']),
                'name' => TimelineSql::text($row['action_name']),
                'ref' => TimelineSql::text($row['action_ref']),
            ],
            'recipient' => $recipientId === null ? null : ['user_id' => $recipientId, 'label' => TimelineSql::text($row['recipient_label'])],
            'position' => $this->position(TimelineSql::json($row['position']), $blinded),
            'arm' => $blinded ? null : $this->arm(TimelineSql::json($row['arm'])),
            'arm_hidden' => $blinded,
        ];

        if ($kind === TimelineKind::JobConverted) {
            [$source, $plannedFrom] = $this->convertedRefs(TimelineSql::text($row['tx_log'] ?? null));
            $detail['texts'] = $blinded ? null : ['applied_from' => $source, 'job_planned_from' => $plannedFrom];
        }

        return new TimelineEvent(
            $position,
            $id,
            $kind,
            $this->actor($row, $kind),
            $refs,
            $this->title($kind, $type, $status, $reminder, $blinded ? null : $description, $this->skipReason($status, $reason)),
            $detail,
            true,
            [],
            $meta,
        );
    }

    /**
     * Who did it: the platform planned the job, the job ended itself, a person (or an erasure) cancelled it or brought its
     * texts to a newer version.
     *
     * @param array<string, mixed> $row
     *
     * @return array{user_id: int|null, label: string|null, kind: string}
     */
    private function actor(array $row, TimelineKind $kind): array
    {
        return match ($kind) {
            TimelineKind::JobPlanned => TimelineActor::system(),
            TimelineKind::JobOpened => TimelineActor::personOrSystem(
                TimelineSql::intOrNull($row['id_users'] ?? null),
                TimelineSql::text($row['recipient_label'] ?? null),
            ),
            TimelineKind::JobCancelled, TimelineKind::JobConverted => TimelineActor::personOrSystem(
                TimelineSql::intOrNull($row['tx_user_id'] ?? null),
                TimelineSql::text($row['tx_user_label'] ?? null),
            ),
            default => TimelineActor::job(),
        };
    }

    private function actorKindOf(TimelineKind $kind): string
    {
        return match ($kind) {
            TimelineKind::JobPlanned => 'system',
            TimelineKind::JobOpened, TimelineKind::JobCancelled, TimelineKind::JobConverted => 'user',
            default => 'job',
        };
    }

    private function title(TimelineKind $kind, string $type, string $status, bool $reminder, ?string $description, ?string $skipReason): string
    {
        $word = self::TYPE_WORD[$type] ?? str_replace('_', ' ', $type);
        $noun = $reminder ? $word . ' reminder' : $word;
        $what = $description === null || $description === ''
            ? 'the ' . $noun
            : sprintf('the %s "%s"', $noun, $this->clip($description));
        $sends = in_array($type, [LookupService::JOB_TYPES_EMAIL, LookupService::JOB_TYPES_NOTIFICATION], true);

        return match ($kind) {
            TimelineKind::JobPlanned => 'Planned ' . $what,
            TimelineKind::JobSent => ($sends ? 'Sent ' : 'Ran ') . $what,
            TimelineKind::JobFailed => $status === LookupService::SCHEDULED_JOBS_STATUS_DELIVERY_UNKNOWN
                ? 'Could not confirm the delivery of ' . $what
                : ($sends ? 'Could not send ' : 'Failed to run ') . $what,
            TimelineKind::JobSkipped => 'Skipped ' . $what . ($skipReason === null ? '' : ' (' . $skipReason . ')'),
            TimelineKind::JobCancelled => ($status === LookupService::SCHEDULED_JOBS_STATUS_DELETED ? 'Removed ' : 'Cancelled ') . $what,
            TimelineKind::JobOpened => 'Opened ' . $what,
            default => 'Brought the texts of ' . $what . ' to a newer version of the action',
        };
    }

    private function skipReason(string $status, ?string $reason): ?string
    {
        return match ($status) {
            LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_EMAILS => 'the recipient turned off e-mails',
            LookupService::SCHEDULED_JOBS_STATUS_SKIPPED_USER_DISABLED_NOTIFICATIONS => 'the recipient turned off notifications',
            default => $reason === null ? null : str_replace('_', ' ', $reason),
        };
    }

    /**
     * Where in the action the job comes from, without the block a blinded caller may not see.
     *
     * @param array<array-key, mixed>|null $position
     *
     * @return array<string, mixed>|null
     */
    private function position(?array $position, bool $blinded): ?array
    {
        if ($position === null) {
            return null;
        }

        $keyed = TimelineSql::keyed($position);
        if ($blinded) {
            $keyed['block'] = null;
            $keyed['block_key'] = null;
        }

        return $keyed;
    }

    /**
     * @param array<array-key, mixed>|null $arm
     *
     * @return list<string>|null
     */
    private function arm(?array $arm): ?array
    {
        return $arm === null ? null : array_values(array_filter($arm, is_string(...)));
    }

    /**
     * The versions an applied-texts line names: the version the texts were taken from, and the version the job was planned
     * from.
     *
     * @return array{0: string|null, 1: string|null} `[applied from, job planned from]`
     */
    private function convertedRefs(?string $log): array
    {
        if ($log === null || preg_match(self::CONVERT_PATTERN, $log, $match) !== 1) {
            return [null, null];
        }

        return [$match[1], $match[2]];
    }

    private function clip(string $text): string
    {
        return mb_strlen($text) > 100 ? mb_substr($text, 0, 99) . '…' : $text;
    }
}

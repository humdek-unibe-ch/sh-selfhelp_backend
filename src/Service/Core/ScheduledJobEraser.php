<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The deliberate erasure of scheduled jobs, and the redaction of the jobs and trigger logs that are about erased
 * data (contracts C2, C4, C20; findings F284, F353, F357).
 *
 * A job is execution history: what was sent, to whom, when, and how it ended. The foreign keys from a job to the
 * thing it was made for (`id_actions`, `id_data_tables`, `id_data_rows`) and to its job type and status are
 * therefore RESTRICT: removing an action, a record, a table or a lookup entry never erases the history of its jobs
 * as a side effect.
 *
 * Two operations remove personal data, and neither removes the fact that a job existed:
 *
 * - **Redaction** ({@see self::redactAboutPerson()}, {@see self::redactForRecordsOfTable()}): the user's data was
 *   erased, or a table's content was. A job about it that belongs to somebody else, or to nobody (an external
 *   mailbox: `id_users` is NULL), keeps its row (recipient, type, status, dates, `action_ref`, position, arm) but loses
 *   its rendered texts and values, its attachments list, its description, `record_ref` and `id_data_rows`, and gets
 *   `redacted_at`; its reminders likewise. A job still queued is cancelled (marked deleted) with the reason
 *   `subject_erased` or `table_erased`. The trigger logs that name a record of an erased table lose the record
 *   reference and the values their conditions were judged on.
 * - **Erasure** ({@see self::eraseForDataTable()}, {@see self::eraseForLookupsOfPlugin()}): a plugin purge removes the
 *   jobs of what it removes. A job the erased user OWNS goes with the user (`id_users` stays CASCADE).
 *
 * Whoever calls these does so inside its own transaction, before the rows they point at go.
 */
final class ScheduledJobEraser
{
    /** The participant the job is about was erased (C20). */
    public const REASON_SUBJECT_ERASED = 'subject_erased';

    /** The content of the table the job's record belonged to was erased (C4). */
    public const REASON_TABLE_ERASED = 'table_erased';

    /** How many ids go into one `IN (...)` list. */
    private const CHUNK = 500;

    public function __construct(
        private readonly Connection $connection,
        private readonly AttentionService $attention,
    ) {
    }

    /**
     * Redact the jobs about a person that belong to somebody else or to nobody: those whose subject is the person,
     * and those made for one of the person's records (`id_data_rows`, or the record named in `record_ref`). The jobs the
     * person owns are deleted with the person and are not touched here. Call it before the person's records go.
     *
     * @return array{redacted: int, cancelled: int} jobs redacted (reminders included), of which queued ones cancelled
     */
    public function redactAboutPerson(int $userId, \DateTimeImmutable $now): array
    {
        return $this->redact(
            '(j.id_users IS NULL OR j.id_users <> :user) AND ('
            . 'j.id_subject_users = :user'
            . ' OR j.id_data_rows IN (SELECT r.id FROM data_rows r WHERE r.id_users = :user)'
            . ' OR (j.record_ref LIKE \'record:%\' AND ' . self::recordIdOf('j.record_ref')
            . ' IN (SELECT r2.id FROM data_rows r2 WHERE r2.id_users = :user)))',
            ['user' => $userId],
            self::REASON_SUBJECT_ERASED,
            $now,
        );
    }

    /**
     * Redact every job made for a record of a table, whoever its recipient is (C4). The jobs of the table's actions
     * that point at no record stay: they are not made for a record. Call it before the table's records are erased.
     *
     * @return array{redacted: int, cancelled: int} jobs redacted (reminders included), of which queued ones cancelled
     */
    public function redactForRecordsOfTable(int $tableId, \DateTimeImmutable $now): array
    {
        return $this->redact(
            'j.id_data_rows IN (SELECT r.id FROM data_rows r WHERE r.id_data_tables = :tbl)'
            . ' OR (j.record_ref LIKE \'record:%\' AND ' . self::recordIdOf('j.record_ref')
            . ' IN (SELECT r2.id FROM data_rows r2 WHERE r2.id_data_tables = :tbl))',
            ['tbl' => $tableId],
            self::REASON_TABLE_ERASED,
            $now,
        );
    }

    /**
     * Take the record reference and the values their conditions were judged on out of the trigger logs that name a
     * record of the table (C4). What stays: that the trigger happened, when, whether it planned, and why not, and the
     * structure of the blocks.
     *
     * @return int trigger logs changed
     */
    public function redactTriggerLogsOfTable(int $tableId): int
    {
        $logIds = $this->connection->fetchFirstColumn(
            'SELECT l.id FROM action_trigger_logs l
              WHERE l.record_ref LIKE \'record:%\'
                AND ' . self::recordIdOf('l.record_ref') . ' IN (SELECT r.id FROM data_rows r WHERE r.id_data_tables = :tbl)',
            ['tbl' => $tableId],
        );

        $changed = 0;
        foreach (array_chunk(array_map(self::asInt(...), $logIds), 200) as $chunk) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, outcome FROM action_trigger_logs WHERE id IN (:ids)',
                ['ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            );
            foreach ($rows as $row) {
                $outcome = is_string($row['outcome']) ? json_decode($row['outcome'], true) : null;
                $stripped = is_array($outcome) ? self::withoutConditionInputs($outcome) : [];
                $changed += (int) $this->connection->executeStatement(
                    'UPDATE action_trigger_logs SET record_ref = NULL, outcome = :outcome WHERE id = :id',
                    ['outcome' => json_encode($stripped, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'id' => $row['id']],
                );
            }
        }

        return $changed;
    }

    /**
     * Every job made for a data table: for the table itself, for one of its records, or for one of its actions.
     * Call it before a plugin purge deletes the table (and so its records and actions).
     *
     * @return int jobs removed
     */
    public function eraseForDataTable(int $tableId): int
    {
        return $this->delete(
            'id_data_tables = :tbl_job'
            . ' OR id_data_rows IN (SELECT id FROM data_rows WHERE id_data_tables = :tbl_row)'
            . ' OR id_actions IN (SELECT id FROM actions WHERE id_data_tables = :tbl_action)',
            ['tbl_job' => $tableId, 'tbl_row' => $tableId, 'tbl_action' => $tableId],
        );
    }

    /**
     * Every job that runs on a lookup entry of the plugin (its job types, its job statuses) or was made by an action
     * that fires on one of its trigger types. Call it before the plugin's lookup entries are deleted by a purge.
     *
     * @return int jobs removed
     */
    public function eraseForLookupsOfPlugin(int $pluginRowId): int
    {
        return $this->delete(
            'id_job_types IN (SELECT id FROM lookups WHERE id_plugins = :plugin_type)'
            . ' OR id_job_status IN (SELECT id FROM lookups WHERE id_plugins = :plugin_status)'
            . ' OR id_actions IN (SELECT id FROM actions WHERE id_action_trigger_types IN (SELECT id FROM lookups WHERE id_plugins = :plugin_trigger))',
            ['plugin_type' => $pluginRowId, 'plugin_status' => $pluginRowId, 'plugin_trigger' => $pluginRowId],
        );
    }

    /**
     * The same conditions without the values: the root, each block, each job and each reminder keep their structure
     * and their reason and lose `inputs`.
     *
     * @param array<mixed> $outcome the stored outcome of a trigger log
     * @return array<mixed>
     */
    public static function withoutConditionInputs(array $outcome): array
    {
        unset($outcome['inputs']);
        if (!is_array($outcome['blocks'] ?? null)) {
            return $outcome;
        }

        $blocks = [];
        foreach ($outcome['blocks'] as $block) {
            if (!is_array($block)) {
                $blocks[] = $block;
                continue;
            }
            unset($block['inputs']);
            if (is_array($block['jobs'] ?? null)) {
                $jobs = [];
                foreach ($block['jobs'] as $job) {
                    if (!is_array($job)) {
                        $jobs[] = $job;
                        continue;
                    }
                    unset($job['inputs']);
                    if (is_array($job['reminders'] ?? null)) {
                        $reminders = [];
                        foreach ($job['reminders'] as $reminder) {
                            if (is_array($reminder)) {
                                unset($reminder['inputs']);
                            }
                            $reminders[] = $reminder;
                        }
                        $job['reminders'] = $reminders;
                    }
                    $jobs[] = $job;
                }
                $block['jobs'] = $jobs;
            }
            $blocks[] = $block;
        }
        $outcome['blocks'] = $blocks;

        return $outcome;
    }

    /**
     * Redact the jobs a condition picks, their reminders too, and cancel the queued ones.
     *
     * @param array<string, mixed> $params
     * @return array{redacted: int, cancelled: int}
     */
    private function redact(string $where, array $params, string $reason, \DateTimeImmutable $now): array
    {
        $ids = array_map(self::asInt(...), $this->connection->fetchFirstColumn(
            'SELECT j.id FROM scheduled_jobs j WHERE j.redacted_at IS NULL AND (' . $where . ')',
            $params,
        ));
        if ($ids === []) {
            return ['redacted' => 0, 'cancelled' => 0];
        }

        // The reminders of a redacted job are jobs of their own; they say the same things.
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ($this->connection->fetchFirstColumn(
                'SELECT r.id_scheduled_jobs FROM scheduled_job_reminders r JOIN scheduled_jobs j ON j.id = r.id_scheduled_jobs
                  WHERE j.redacted_at IS NULL AND r.id_parent_scheduled_jobs IN (:ids)',
                ['ids' => $chunk],
                ['ids' => ArrayParameterType::INTEGER],
            ) as $reminderId) {
                $ids[] = self::asInt($reminderId);
            }
        }
        $ids = array_values(array_unique($ids));

        $queued = $this->statusId(LookupService::SCHEDULED_JOBS_STATUS_QUEUED);
        $deleted = $this->statusId(LookupService::SCHEDULED_JOBS_STATUS_DELETED);

        $cancelled = 0;
        $redacted = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $types = ['ids' => ArrayParameterType::INTEGER];

            $toCancel = array_map(self::asInt(...), $this->connection->fetchFirstColumn(
                'SELECT id FROM scheduled_jobs WHERE id IN (:ids) AND id_job_status = :queued',
                ['ids' => $chunk, 'queued' => $queued],
                $types,
            ));
            if ($toCancel !== []) {
                $cancelled += (int) $this->connection->executeStatement(
                    'UPDATE scheduled_jobs SET id_job_status = :deleted, reason = :reason WHERE id IN (:ids)',
                    ['deleted' => $deleted, 'reason' => $reason, 'ids' => $toCancel],
                    $types,
                );
                foreach ($toCancel as $jobId) {
                    // The cause of a cancelled job's attention item is gone with the job.
                    $this->attention->closeForJob($jobId);
                }
            }

            // The audit rows of these jobs keep their facts but lose the snapshot of the content (user, 2026-11-29).
            $this->scrubTransactionsOf($chunk);

            // The schedule metadata (dates, time zone, rule) is not content: it stays beside the dates.
            $redacted += (int) $this->connection->executeStatement(
                'UPDATE scheduled_jobs
                    SET config = CASE WHEN JSON_EXTRACT(config, \'$.schedule\') IS NULL
                                      THEN JSON_OBJECT(\'redacted\', TRUE)
                                      ELSE JSON_OBJECT(\'redacted\', TRUE, \'schedule\', JSON_EXTRACT(config, \'$.schedule\')) END,
                        description = NULL,
                        record_ref = NULL,
                        id_data_rows = NULL,
                        id_subject_users = NULL,
                        redacted_at = :now
                  WHERE id IN (:ids) AND redacted_at IS NULL',
                ['now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'ids' => $chunk],
                $types,
            );
        }

        return ['redacted' => $redacted, 'cancelled' => $cancelled];
    }

    /**
     * The `transactions` rows of redacted jobs: type, time, actor and verbal log stay; the job snapshot in
     * `table_row_entry` loses what the job itself loses (config texts and values, description, record reference, record,
     * subject) and says it was redacted; the job's description is cut out of the verbal log, where "Job scheduled: …"
     * quotes it. User decision 2026-11-29 ("Scrub the snapshot"), contracts C4 and C20.
     *
     * @param list<int> $jobIds
     */
    private function scrubTransactionsOf(array $jobIds): void
    {
        $descriptions = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, description FROM scheduled_jobs WHERE id IN (:ids)',
            ['ids' => $jobIds],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $job) {
            $description = $job['description'] ?? null;
            if (is_string($description) && $description !== '') {
                $descriptions[self::asInt($job['id'])] = $description;
            }
        }

        foreach ($this->connection->fetchAllAssociative(
            'SELECT id, id_table_name, transaction_log FROM transactions
              WHERE table_name = :table AND id_table_name IN (:ids) AND transaction_log IS NOT NULL',
            ['table' => 'scheduled_jobs', 'ids' => $jobIds],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $log = json_decode(is_string($row['transaction_log']) ? $row['transaction_log'] : '', true);
            if (!is_array($log)) {
                continue;
            }
            $changed = false;
            if (is_array($log['table_row_entry'] ?? null)) {
                $entry = $log['table_row_entry'];
                foreach (['config', 'description', 'recordRef', 'dataRow', 'subjectUser', 'reminderMetadata'] as $key) {
                    if (array_key_exists($key, $entry)) {
                        $entry[$key] = null;
                    }
                }
                $entry['redacted'] = true;
                $log['table_row_entry'] = $entry;
                $changed = true;
            }
            $description = $descriptions[self::asInt($row['id_table_name'])] ?? null;
            if ($description !== null && is_string($log['verbal_log'] ?? null) && str_contains($log['verbal_log'], $description)) {
                $log['verbal_log'] = str_replace($description, '[content removed]', $log['verbal_log']);
                $changed = true;
            }
            $encoded = $changed ? json_encode($log) : false;
            if ($encoded !== false) {
                $this->connection->executeStatement(
                    'UPDATE transactions SET transaction_log = :log WHERE id = :id',
                    ['log' => $encoded, 'id' => self::asInt($row['id'])],
                );
            }
        }
    }

    /** The SQL that reads the record id out of a `record:<id>@v<n>` reference column. */
    private static function recordIdOf(string $column): string
    {
        return 'CAST(SUBSTRING_INDEX(SUBSTRING(' . $column . ', 8), \'@\', 1) AS UNSIGNED)';
    }

    private function statusId(string $code): int
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM lookups WHERE type_code = :type AND lookup_code = :code',
            ['type' => LookupService::SCHEDULED_JOBS_STATUS, 'code' => $code],
        );
        if (!is_numeric($id)) {
            throw new \RuntimeException('Missing scheduled job status lookup: ' . $code);
        }

        return (int) $id;
    }

    private static function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function delete(string $where, array $params): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM scheduled_jobs WHERE ' . $where, $params);
    }
}

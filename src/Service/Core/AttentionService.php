<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use App\Entity\AttentionItem;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;

/**
 * Writes the "needs attention" list (contract C13): what a person must look at because a job could not be planned or
 * delivered, or a condition raised an error, or a paused action has overdue jobs, or a record date is missing.
 *
 * One open item per cause. A cause that is a job (`delivery_failed`, `delivery_unknown`, `condition_error`) is named
 * by the job, so two unknown deliveries of one participant are two items and are resolved one by one; any other cause
 * is named by its kind, subject and action. A repeated observation of the same cause updates the open item instead of
 * adding another; the unique `open_key` of the table makes the database refuse a second one even under two writers.
 * An item closes by itself when its cause is gone, or by hand with a note.
 *
 * It writes through the database connection, not the entity manager: it is called from failure paths, where the
 * manager may be closed after a failed flush, and from inside the transactions it describes. The `detail` holds
 * codes, ids and counts, never a recipient address or a rendered text.
 */
final class AttentionService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ChangeNoticeService $notices,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Open the one item of a cause, or refresh it when it is already open.
     *
     * @param array{action_id?: int|null, action_ref?: string|null, record_ref?: string|null, user_id?: int|null, job_id?: int|null} $cause
     * @param array<string, mixed> $detail codes, ids and counts
     */
    public function open(string $kind, array $cause, array $detail = []): void
    {
        $key = $this->openKey($kind, $cause);
        $json = json_encode($detail, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $existing = $this->connection->fetchOne('SELECT id FROM attention_items WHERE open_key = :key', ['key' => $key]);
        if ($existing === false) {
            try {
                $this->connection->insert('attention_items', [
                    'kind' => $kind,
                    'action_ref' => $cause['action_ref'] ?? null,
                    'id_actions' => $cause['action_id'] ?? null,
                    'record_ref' => $cause['record_ref'] ?? null,
                    'id_users' => $cause['user_id'] ?? null,
                    'id_scheduled_jobs' => $cause['job_id'] ?? null,
                    'detail' => $json,
                    'created_at' => $this->now(),
                    'open_key' => $key,
                ]);
                $this->notify($cause['action_id'] ?? null);

                return;
            } catch (UniqueConstraintViolationException) {
                // Another writer opened the same cause between the check and the insert: refresh theirs.
            }
        }

        $this->connection->executeStatement(
            'UPDATE attention_items SET detail = :detail, action_ref = :actionRef, record_ref = :recordRef WHERE open_key = :key',
            [
                'detail' => $json,
                'actionRef' => $cause['action_ref'] ?? null,
                'recordRef' => $cause['record_ref'] ?? null,
                'key' => $key,
            ],
        );
        $this->notify($cause['action_id'] ?? null);
    }

    /**
     * Close the item of a cause that is gone (resolution `auto`). Nothing happens when none is open.
     *
     * @param array{action_id?: int|null, action_ref?: string|null, record_ref?: string|null, user_id?: int|null, job_id?: int|null} $cause
     */
    public function closeCause(string $kind, array $cause): bool
    {
        $affected = $this->connection->executeStatement(
            'UPDATE attention_items SET resolved_at = :now, resolution = :resolution, open_key = NULL WHERE open_key = :key',
            ['now' => $this->now(), 'resolution' => AttentionItem::RESOLUTION_AUTO, 'key' => $this->openKey($kind, $cause)],
        );
        if ($affected > 0) {
            $this->notify($cause['action_id'] ?? null);
        }

        return $affected > 0;
    }

    /**
     * Close every open item of a kind for one action (a resumed action has no overdue jobs: its `paused_overdue` items go).
     */
    public function closeKindOfAction(string $kind, int $actionId): int
    {
        $affected = $this->connection->executeStatement(
            'UPDATE attention_items SET resolved_at = :now, resolution = :resolution, open_key = NULL
              WHERE kind = :kind AND id_actions = :actionId AND resolved_at IS NULL',
            ['now' => $this->now(), 'resolution' => AttentionItem::RESOLUTION_AUTO, 'kind' => $kind, 'actionId' => $actionId],
        );
        if ($affected > 0) {
            $this->notify($actionId);
        }

        return (int) $affected;
    }

    /**
     * Close every open item that names the job (its cause is gone: the job was cancelled, marked deleted, resent or
     * resolved).
     *
     * @param list<string>|null $kinds only these kinds; null: every kind
     */
    public function closeForJob(int $jobId, ?array $kinds = null, string $resolution = AttentionItem::RESOLUTION_AUTO, ?int $byUserId = null, ?string $note = null): int
    {
        $sql = 'UPDATE attention_items SET resolved_at = :now, resolution = :resolution, open_key = NULL,
                       id_resolved_by_users = :by, note = :note
                 WHERE id_scheduled_jobs = :job AND resolved_at IS NULL';
        $params = ['now' => $this->now(), 'resolution' => $resolution, 'by' => $byUserId, 'note' => $note, 'job' => $jobId];
        $types = [];
        if ($kinds !== null) {
            if ($kinds === []) {
                return 0;
            }
            $sql .= ' AND kind IN (:kinds)';
            $params['kinds'] = $kinds;
            $types['kinds'] = ArrayParameterType::STRING;
        }
        $actionId = $this->connection->fetchOne('SELECT id_actions FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]);
        $affected = $this->connection->executeStatement($sql, $params, $types);
        if ($affected > 0) {
            $this->notify(is_numeric($actionId) ? (int) $actionId : null);
        }

        return (int) $affected;
    }

    /**
     * Close one item by hand (resolution `handled`) with the note of the person who dealt with it.
     *
     * @return bool false when the item does not exist or is already closed
     */
    public function resolve(int $itemId, ?int $byUserId, string $note): bool
    {
        $actionId = $this->connection->fetchOne('SELECT id_actions FROM attention_items WHERE id = :id', ['id' => $itemId]);
        $affected = $this->connection->executeStatement(
            'UPDATE attention_items SET resolved_at = :now, resolution = :resolution, open_key = NULL,
                    id_resolved_by_users = :by, note = :note
              WHERE id = :id AND resolved_at IS NULL',
            ['now' => $this->now(), 'resolution' => AttentionItem::RESOLUTION_HANDLED, 'by' => $byUserId, 'note' => $note, 'id' => $itemId],
        );
        if ($affected > 0) {
            $this->notify(is_numeric($actionId) ? (int) $actionId : null);
        }

        return $affected > 0;
    }

    /**
     * The text that names a cause, unique among open items.
     *
     * @param array{action_id?: int|null, job_id?: int|null, user_id?: int|null} $cause
     */
    public function openKey(string $kind, array $cause): string
    {
        $isJobCause = in_array($kind, [
            AttentionItem::KIND_DELIVERY_FAILED,
            AttentionItem::KIND_DELIVERY_UNKNOWN,
            AttentionItem::KIND_CONDITION_ERROR,
        ], true);
        if ($isJobCause && ($cause['job_id'] ?? null) !== null) {
            return $kind . ':job:' . $cause['job_id'];
        }

        return $kind . ':user:' . ($cause['user_id'] ?? 0) . ':action:' . ($cause['action_id'] ?? 0)
            . (isset($cause['job_id']) ? ':job:' . $cause['job_id'] : '');
    }

    private function now(): string
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Tell the people who edit the action that the list changed (rule 3; names only). */
    private function notify(?int $actionId): void
    {
        $this->notices->attentionChanged($actionId);
    }
}

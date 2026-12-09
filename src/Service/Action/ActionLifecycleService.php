<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Entity\Action;
use App\Entity\AttentionItem;
use App\Exception\ServiceException;
use App\Service\Core\AttentionService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobStatusService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserClock;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pause and resume of an action (contract C5, C13).
 *
 * A paused action plans nothing (its trigger log says `paused`) and the runner does not claim its queued jobs, so they
 * wait. Pausing and resuming each write a version of the action (the part `paused`), so the history says who held it
 * and when. Resuming an action whose queued jobs became due meanwhile asks what to do with them: `send` leaves them
 * queued (the next tick runs them), `skip` ends them as `skipped` with the reason `paused_skipped`. While an action is
 * paused with overdue jobs a "needs attention" item `paused_overdue` is open; it closes when the action is resumed.
 */
final class ActionLifecycleService
{
    public const OVERDUE_SEND = 'send';
    public const OVERDUE_SKIP = 'skip';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionRecorder $recorder,
        private readonly ActionRevisionAdapter $adapter,
        private readonly ScheduledJobStatusService $jobs,
        private readonly AttentionService $attention,
        private readonly TransactionService $transactions,
        private readonly UserClock $clock,
    ) {
    }

    /** Pause the action. An action that is paused already stays as it is. */
    public function pause(Action $action): void
    {
        if ($action->isPaused()) {
            return;
        }
        $this->change($action, $this->clock->realNow(), 'Action paused', 'Paused', null);
    }

    /**
     * Resume the action.
     *
     * @param string|null $overdue what to do with the queued jobs that became due while it was paused: `send` or `skip`;
     *        required when there are any
     * @throws ServiceException 409 `overdue_decision_required` with `overdue_count` when jobs are overdue and nothing was chosen
     */
    public function resume(Action $action, ?string $overdue): void
    {
        if (!$action->isPaused()) {
            return;
        }
        $actionId = (int) $action->getId();
        $overdueIds = $this->overdueJobIds($actionId);
        if ($overdueIds !== [] && $overdue !== self::OVERDUE_SEND && $overdue !== self::OVERDUE_SKIP) {
            throw new ServiceException('overdue_decision_required', Response::HTTP_CONFLICT, ['overdue_count' => count($overdueIds)]);
        }

        $this->change($action, null, 'Action resumed', 'Resumed', function () use ($overdueIds, $overdue): void {
            if ($overdue !== self::OVERDUE_SKIP) {
                return;
            }
            foreach ($overdueIds as $jobId) {
                $this->jobs->skipQueuedJob($jobId, 'paused_skipped', LookupService::TRANSACTION_BY_BY_USER);
            }
        });
        $this->attention->closeKindOfAction(AttentionItem::KIND_PAUSED_OVERDUE, $actionId);
    }

    /**
     * The queued jobs of the action whose time has passed.
     *
     * @return list<int>
     */
    public function overdueJobIds(int $actionId): array
    {
        $ids = $this->connection()->fetchFirstColumn(
            'SELECT j.id FROM scheduled_jobs j JOIN lookups s ON s.id = j.id_job_status
              WHERE j.id_actions = :action AND s.lookup_code = :queued AND j.date_to_be_executed <= :now
              ORDER BY j.id',
            [
                'action' => $actionId,
                'queued' => LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
                'now' => $this->clock->realNow()->format('Y-m-d H:i:s'),
            ],
        );

        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids);
    }

    /**
     * The "needs attention" items of paused actions (C13): one open item for every paused action that has overdue jobs,
     * and none for an action that has none or is not paused. Called at each scheduler tick.
     */
    public function syncPausedOverdue(): void
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT a.id AS action_id, COUNT(j.id) AS overdue
               FROM actions a
               JOIN scheduled_jobs j ON j.id_actions = a.id
               JOIN lookups s ON s.id = j.id_job_status
              WHERE a.paused_at IS NOT NULL AND a.deleted_at IS NULL
                AND s.lookup_code = :queued AND j.date_to_be_executed <= :now
              GROUP BY a.id',
            [
                'queued' => LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
                'now' => $this->clock->realNow()->format('Y-m-d H:i:s'),
            ],
        );

        $overdueActions = [];
        foreach ($rows as $row) {
            $actionId = is_numeric($row['action_id']) ? (int) $row['action_id'] : 0;
            if ($actionId <= 0) {
                continue;
            }
            $overdueActions[] = $actionId;
            $this->attention->open(AttentionItem::KIND_PAUSED_OVERDUE, ['action_id' => $actionId], ['overdue_count' => is_numeric($row['overdue']) ? (int) $row['overdue'] : 0]);
        }

        $sql = 'SELECT DISTINCT id_actions FROM attention_items WHERE kind = :kind AND resolved_at IS NULL AND id_actions IS NOT NULL';
        $params = ['kind' => AttentionItem::KIND_PAUSED_OVERDUE];
        $types = [];
        if ($overdueActions !== []) {
            $sql .= ' AND id_actions NOT IN (:overdue)';
            $params['overdue'] = $overdueActions;
            $types['overdue'] = ArrayParameterType::INTEGER;
        }
        foreach ($this->connection()->fetchFirstColumn($sql, $params, $types) as $actionId) {
            if (is_numeric($actionId)) {
                $this->attention->closeKindOfAction(AttentionItem::KIND_PAUSED_OVERDUE, (int) $actionId);
            }
        }
    }

    /**
     * Set or clear the pause in one transaction with its version and audit row.
     *
     * @param callable(): void|null $inside work that belongs to the same transaction
     */
    private function change(Action $action, ?\DateTimeImmutable $pausedAt, string $audit, string $label, ?callable $inside): void
    {
        $actionId = (int) $action->getId();
        $scope = null;
        $this->entityManager->beginTransaction();
        try {
            $scope = $this->recorder->begin($this->adapter, $actionId);
            $action->setPausedAt($pausedAt);
            $this->entityManager->flush();
            if ($inside !== null) {
                $inside();
            }
            $transaction = $this->transactions->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'actions',
                $actionId,
                false,
                $audit . ': ' . $action->getName(),
            );
            $this->recorder->finish($scope, new RevisionWrite(transactionId: $transaction->getId(), label: $label, force: true));
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            $this->entityManager->rollback();
            throw $e;
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

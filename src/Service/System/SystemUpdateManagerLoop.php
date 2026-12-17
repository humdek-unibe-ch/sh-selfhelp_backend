<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Service\System;

use App\Entity\System\SystemUpdateOperation;
use App\Exception\ServiceException;
use App\Repository\System\SystemUpdateOperationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The TPF Workbench Manager side of a system update: the status of the latest operation of THIS instance, the
 * manager loop facts, the claim of a pending operation and the status the manager writes back. Every method
 * resolves the instance through {@see SystemInstanceService}. Split from SystemUpdateService (task
 * 2026-12-08-architecture-cleanup part 10).
 */
class SystemUpdateManagerLoop
{
    /**
     * Cache key holding the ISO-8601 timestamp of the manager's last
     * authenticated call to the manager-loop endpoints (claim / status
     * write-back). Lets the health UI distinguish "manager polls this
     * instance" from "requests fall into a black hole".
     */
    private const MANAGER_LAST_SEEN_CACHE_KEY = 'tpfwb_manager_last_seen_at';

    /**
     * An operation still in `requested` after this many seconds means no
     * manager has picked it up (the manager poller claims within ~15s).
     */
    private const REQUESTED_STALE_AFTER_SECONDS = 120;

    public function __construct(
        private readonly SystemInstanceService $instance,
        private readonly SystemUpdateOperationRepository $operations,
        private readonly SystemUpdatePreflight $preflight,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly CacheItemPoolInterface $cache,
        private readonly ClockInterface $clock,
        private readonly string $managerToken = '',
        private readonly ?\DateTimeImmutable $now = null,
    ) {
    }

    /**
     * Status of the latest update operation for THIS instance. When no operation
     * has ever existed, returns the synthetic {@see SystemUpdateService::STATUS_IDLE} state (progress
     * 0, current version) so the polling UI has a stable shape WITHOUT pretending
     * a phantom update "succeeded".
     *
     * @return array<string,mixed>
     */
    public function getStatus(): array
    {
        $instanceId = $this->instance->getInstanceId();
        $operation = $this->operations->findLatestForInstance($instanceId);

        if ($operation === null) {
            $now = $this->utcNow()->format(\DateTimeInterface::ATOM);

            return [
                'instance_id' => $instanceId,
                'operation_id' => '',
                'status' => SystemUpdateService::STATUS_IDLE,
                'target_version' => $this->instance->getCmsVersion(),
                'kind' => SystemUpdateOperation::KIND_CORE,
                'target_frontend_version' => null,
                'target_mobile_preview_version' => null,
                'progress_percent' => 0,
                'steps' => [],
                'requested_at' => $now,
                'updated_at' => $now,
                'message' => sprintf('No update has been requested for this instance; it is running version %s.', $this->instance->getCmsVersion()),
                'manager' => $this->managerStatus(null),
            ];
        }

        return [
            'instance_id' => $operation->getInstanceId(),
            'operation_id' => $operation->getOperationId(),
            'status' => $operation->getStatus(),
            'target_version' => $operation->getTargetVersion(),
            'kind' => $operation->getKind(),
            'target_frontend_version' => $operation->getTargetFrontendVersion(),
            'target_mobile_preview_version' => $operation->getTargetMobilePreviewVersion(),
            'progress_percent' => $operation->getProgressPercent(),
            'steps' => $operation->getStepsJson() ?? [],
            'requested_at' => $operation->getRequestedAt()->format(\DateTimeInterface::ATOM),
            'updated_at' => $operation->getUpdatedAt()->format(\DateTimeInterface::ATOM),
            'message' => $operation->getMessage(),
            'manager' => $this->managerStatus($operation),
        ];
    }

    /**
     * Record that an authenticated manager touched the manager-loop endpoints
     * just now. Called from the manager-facing service methods only (the
     * controller verifies the bearer token before they run).
     */
    private function recordManagerSeen(): void
    {
        try {
            $item = $this->cache->getItem(self::MANAGER_LAST_SEEN_CACHE_KEY);
            $item->set($this->utcNow()->format(\DateTimeInterface::ATOM));
            $this->cache->save($item);
        } catch (\Throwable) {
            // A cache hiccup must never fail the manager loop itself.
        }
    }

    /**
     * Manager-loop visibility facts for the health/status surfaces:
     * whether a manager token is configured at all, and when an authenticated
     * manager last polled this instance.
     *
     * @return array{configured: bool, last_seen_at: string|null}
     */
    public function getManagerLoopInfo(): array
    {
        $lastSeen = null;
        try {
            $stored = $this->cache->getItem(self::MANAGER_LAST_SEEN_CACHE_KEY)->get();
            if (is_string($stored) && $stored !== '') {
                $lastSeen = $stored;
            }
        } catch (\Throwable) {
            // Report "never seen" on cache failure rather than erroring.
        }

        return [
            'configured' => $this->managerToken !== '',
            'last_seen_at' => $lastSeen,
        ];
    }

    /**
     * Manager block for {@see getStatus()}: loop facts plus whether the
     * current operation sits unclaimed in `requested` for too long — the
     * "I requested an update and nothing happens" signal.
     *
     * @return array{configured: bool, last_seen_at: string|null, requested_stale: bool}
     */
    private function managerStatus(?SystemUpdateOperation $operation): array
    {
        $info = $this->getManagerLoopInfo();

        $stale = false;
        if ($operation !== null && $operation->getStatus() === SystemUpdateOperation::STATUS_REQUESTED) {
            $age = $this->utcNow()->getTimestamp() - $operation->getRequestedAt()->getTimestamp();
            $stale = $age > self::REQUESTED_STALE_AFTER_SECONDS;
        }

        return [
            'configured' => $info['configured'],
            'last_seen_at' => $info['last_seen_at'],
            'requested_stale' => $stale,
        ];
    }

    private function utcNow(): \DateTimeImmutable
    {
        return $this->now ?? \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * Claim the next pending operation for THIS instance on behalf of the
     * TPF Workbench Manager. Returns null when nothing is claimable. Instance-scoped:
     * the manager can only ever see this instance's operations.
     *
     * @return array<string,mixed>|null
     */
    public function claimPendingOperation(): ?array
    {
        $this->recordManagerSeen();

        $instanceId = $this->instance->getInstanceId();
        $operation = $this->operations->findLatestClaimableForInstance($instanceId);
        if ($operation === null) {
            return null;
        }

        // A lightweight swap (frontend or mobile-preview) is stateless: it never
        // carries destructive migrations, so skip the (core-only) registry
        // recomputation entirely. For a core update, recompute whether the target
        // carries destructive migrations so the manager-side approval guard has
        // accurate input (defense-in-depth on top of the check already enforced
        // at request time).
        $destructive = false;
        if (!$operation->isLightweightUpdate()) {
            $database = $this->preflight->getPreflight($operation->getTargetVersion())['database'] ?? null;
            $destructive = is_array($database) && ($database['destructive'] ?? false) === true;
        }

        return [
            'operation_id' => $operation->getOperationId(),
            'instance_id' => $operation->getInstanceId(),
            'target_version' => $operation->getTargetVersion(),
            'preflight_id' => $operation->getPreflightId() ?? '',
            // The operation id doubles as the approval token: only the trusted
            // manager (authenticated by the per-instance manager token) can
            // claim it, and the backend only emits operations it already
            // approved at request time.
            'approval_token' => $operation->getOperationId(),
            'approved_by_user_id' => $operation->getRequestedBy()?->getId() ?? 0,
            'accepted_migration_risk' => $operation->isAcceptedMigrationRisk(),
            'destructive_migration' => $destructive,
            // Tell the manager which update path to take. A core operation omits
            // the frontend/preview target (the manager resolves the compatible
            // one); the lightweight kinds carry their explicit target version.
            'kind' => $operation->getKind(),
            'target_frontend_version' => $operation->getTargetFrontendVersion(),
            'target_mobile_preview_version' => $operation->getTargetMobilePreviewVersion(),
        ];
    }

    /**
     * Persist a manager-written status update for an operation owned by THIS
     * instance. Cross-instance and unknown operations are rejected with 404 so
     * one instance can never read or affect another's operations. Only
     * manager-writable lifecycle statuses are accepted.
     *
     * @param array<int,array<string,mixed>>|null $steps
     * @return array<string,mixed>
     */
    public function recordManagerStatus(
        string $operationId,
        string $status,
        int $progressPercent,
        ?array $steps = null,
        ?string $message = null,
    ): array {
        $this->recordManagerSeen();

        if (!SystemUpdateOperation::isManagerWritableStatus($status)) {
            throw ServiceException::withText(
                'invalid_operation_status',
                sprintf('Status "%s" is not a valid manager-writable operation status.', $status),
                Response::HTTP_BAD_REQUEST
            );
        }

        $instanceId = $this->instance->getInstanceId();
        $operation = $this->operations->findByOperationId($operationId);
        if ($operation === null || $operation->getInstanceId() !== $instanceId) {
            $this->logger->warning('Rejected manager status write-back for unknown/cross-instance operation.', [
                'operation_id' => $operationId,
                'trusted_instance_id' => $instanceId,
            ]);
            throw ServiceException::withText('update_operation_not_found_instance', 'Update operation not found for this instance.', Response::HTTP_NOT_FOUND);
        }

        if (SystemUpdateOperation::isTerminalStatus($operation->getStatus())) {
            throw ServiceException::withText(
                'update_operation_finished',
                'Update operation is already in a terminal state and cannot be updated further.',
                Response::HTTP_CONFLICT
            );
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $operation->setStatus($status, $now)->setProgressPercent($progressPercent, $now);
        if ($steps !== null) {
            $operation->setStepsJson($steps, $now);
        }
        if ($message !== null) {
            $operation->setMessage($message, $now);
        }
        $this->entityManager->flush();

        $this->logger->info('Manager wrote update operation status.', [
            'instance_id' => $operation->getInstanceId(),
            'operation_id' => $operation->getOperationId(),
            'status' => $operation->getStatus(),
            'progress_percent' => $operation->getProgressPercent(),
        ]);

        return [
            'operation_id' => $operation->getOperationId(),
            'instance_id' => $operation->getInstanceId(),
            'status' => $operation->getStatus(),
            'progress_percent' => $operation->getProgressPercent(),
            'updated_at' => $operation->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}

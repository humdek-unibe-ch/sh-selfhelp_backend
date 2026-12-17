<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Service\System;

use App\Entity\System\SystemUpdateOperation;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Instance-scoped system update orchestration as seen from the CMS.
 *
 * The CMS NEVER controls Docker. Its role is to:
 *   1. compute a compatibility preflight (registry metadata + installed plugins
 *      + current version) — resource/Docker checks are explicitly delegated to
 *      the TPF Workbench Manager;
 *   2. record an instance-scoped update REQUEST (the manager performs it);
 *   3. expose the status the manager writes back.
 *
 * Every method resolves the instance through {@see SystemInstanceService}; no
 * method accepts an instance id from the caller. {@see denyCrossInstance()}
 * turns any client-supplied instance id into a logged 403.
 *
 * The preflight checks live in {@see SystemUpdatePreflight} and the manager side (status, claim, write-back)
 * in {@see SystemUpdateManagerLoop}; this class keeps the requests and the release lists
 * (task 2026-12-08-architecture-cleanup part 10).
 */
class SystemUpdateService
{
    public const CHECK_RESOURCE = 'resource_checks';
    public const CHECK_REGISTRY_UNREACHABLE = 'registry_unreachable';
    public const CHECK_UPGRADE_PATH = 'upgrade_path';
    public const CHECK_DOWNGRADE = 'downgrade';
    public const CHECK_DESTRUCTIVE_MIGRATION = 'destructive_migration';
    public const CHECK_PLUGIN_COMPATIBILITY = 'plugin_compatibility';
    /**
     * A FRONTEND-only update target that the registry-known frontend ⇄ core
     * compatibility rule rejects (the running core forbids this frontend, or this
     * frontend requires a different core). Carries the standardized
     * {@see CompatibilityError} shape. Mirrors the TPF Workbench Manager's resolver
     * verdict so the CMS preflight is consistent with what the manager enforces.
     */
    public const CHECK_FRONTEND_COMPATIBILITY = 'frontend_compatibility';
    /**
     * A MOBILE-PREVIEW update target that the registry-known preview ⇄ core
     * compatibility rule rejects (the target preview requires a different core).
     * Carries the standardized {@see CompatibilityError} shape. Mirrors the
     * TPF Workbench Manager's resolver verdict so the CMS preflight is consistent with
     * what the manager enforces.
     */
    public const CHECK_MOBILE_PREVIEW_COMPATIBILITY = 'mobile_preview_compatibility';
    public const CHECK_VERSION_INVALID = 'version_invalid';

    public const STATUS_OK = 'ok';
    public const STATUS_WARNING = 'warning';
    public const STATUS_BLOCKED = 'blocked';

    /**
     * Synthetic status returned by {@see getStatus()} when this instance has
     * NEVER had an update operation. It is deliberately NOT a lifecycle status
     * the manager can write (see {@see SystemUpdateOperation::isManagerWritableStatus()}):
     * it means "no update has ever been requested — the instance is simply
     * running its installed version", which is honest where the old code faked a
     * "succeeded / 100%" terminal status for an update that never happened.
     */
    public const STATUS_IDLE = 'idle';

    public function __construct(
        private readonly SystemInstanceService $instance,
        private readonly SystemRegistryReader $registry,
        private readonly SystemUpdatePreflight $preflight,
        private readonly SystemUpdateManagerLoop $managerLoop,
        private readonly UserContextService $userContext,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Reject + log a cross-instance attempt. The backend must never trust a
     * client-supplied instance id; any non-null value is a violation. A null
     * value is in-scope (the server derives the instance), so this is safe to
     * call unconditionally.
     */
    public function denyCrossInstance(mixed $clientInstanceValue): void
    {
        if (!$this->instance->isUntrustedInstanceValue($clientInstanceValue)) {
            return;
        }

        $this->logger->warning('Denied cross-instance system update attempt.', [
            'trusted_instance_id' => $this->instance->getInstanceId(),
            'client_supplied_instance_id' => is_scalar($clientInstanceValue) ? (string) $clientInstanceValue : gettype($clientInstanceValue),
            'actual_user_id' => $this->userContext->getActualUserId(),
        ]);

        throw ServiceException::withText(
            'cross_instance_update',
            'Cross-instance update requests are not permitted. Update management is scoped to the current instance.',
            Response::HTTP_FORBIDDEN
        );
    }

    /**
     * Core versions published in the official registry, for the admin "Request
     * an update" version picker. Fail-soft: when the registry is unreachable
     * the result reports `available: false` with an empty list (the UI falls
     * back to manual version entry) — the instance never blocks on the
     * registry.
     *
     * @return array{available: bool, current_version: string, releases: list<array{version: string, channel: string, blocked: bool}>}
     */
    public function getAvailableReleases(): array
    {
        $releases = $this->registry->listCoreReleases();

        return [
            'available' => $releases !== null,
            'current_version' => $this->instance->getCmsVersion(),
            'releases' => $releases ?? [],
        ];
    }

    /**
     * Frontend versions published in the official registry, for the admin
     * "Update frontend" version picker. The frontend ships independently of the
     * core, so this is a separate list from {@see getAvailableReleases()} and
     * reports the current FRONTEND version. Fail-soft like the core list: an
     * unreachable registry reports `available: false` with an empty list.
     *
     * @return array{available: bool, current_version: string, releases: list<array{version: string, channel: string, blocked: bool}>}
     */
    public function getAvailableFrontendReleases(): array
    {
        $releases = $this->registry->listFrontendReleases();

        return [
            'available' => $releases !== null,
            'current_version' => $this->instance->getFrontendVersion(),
            'releases' => $releases ?? [],
        ];
    }

    /**
     * Mobile-preview image versions published in the official registry, for the
     * admin "Update mobile preview" version picker. The optional
     * `tpfwb-mobile-preview` web image ships independently of the core, so
     * this is a separate list from {@see getAvailableReleases()} and reports the
     * current PREVIEW version (or `unknown` when the manager has not stamped one,
     * which the UI presents as "install/enable"). Fail-soft like the core list.
     *
     * @return array{available: bool, current_version: string, releases: list<array{version: string, channel: string, blocked: bool}>}
     */
    public function getAvailableMobilePreviewReleases(): array
    {
        $releases = $this->registry->listMobilePreviewReleases();

        return [
            'available' => $releases !== null,
            'current_version' => $this->instance->getMobilePreviewVersion(),
            'releases' => $releases ?? [],
        ];
    }

    /**
     * Compute the compatibility preflight for a FRONTEND-only update to
     * $targetVersion. The frontend is stateless, so — unlike the core preflight —
     * there are no destructive-migration, backup-required, or plugin-compatibility
     * checks: the manager swaps only the frontend container and rolls it back on
     * failure.
     *
     * Frontend ⇄ core compatibility IS checked here, against the SAME signed
     * registry metadata the TPF Workbench Manager resolves, so the CMS verdict is
     * consistent with what the manager enforces at execution (no more "preflight
     * OK" for a frontend the running core forbids). The rule is bidirectional:
     *   - the running core's `requiredFrontendRange` must admit the target frontend;
     *   - the target frontend's `requiredCoreRange` must admit the running core.
     * When a release document is unavailable (registry offline, version not yet
     * published, or signature failure) the corresponding direction degrades to a
     * warning, never a silent pass: the manager re-resolves the signed release —
     * and enforces the running core's range from the instance lock even when the
     * core release has left the registry — as the FINAL authority.
     *
     * @return array<string,mixed>
     */
    public function getFrontendPreflight(string $targetVersion): array
    {
        return $this->preflight->getFrontendPreflight($targetVersion);
    }

    /**
     * Compute the compatibility preflight for a MOBILE-PREVIEW update to
     * $targetVersion. Mirrors {@see getFrontendPreflight()}: the optional
     * `tpfwb-mobile-preview` web image is stateless, so there are no
     * destructive-migration, backup-required, or plugin-compatibility (core-axis)
     * checks — the manager swaps only the preview container, re-runs the
     * per-plugin RN/Expo twin-axis gate, and rolls it back on failure.
     *
     * Preview ⇄ core compatibility IS checked here, against the SAME signed
     * registry metadata the TPF Workbench Manager resolves, so the CMS verdict is
     * consistent (no "preflight OK" for a preview the running core cannot back).
     * Only ONE direction exists (the core declares no required-preview range, the
     * preview being optional/auxiliary): the target preview's
     * `backendCompatibility.requiredCoreRange` must admit the running core. When
     * the release document is unavailable that check degrades to a warning, never
     * a silent pass — the manager re-resolves the signed release as the FINAL
     * authority.
     *
     * The current preview version may be `unknown` (the manager has not stamped
     * one) — requesting an update then doubles as the enable/bootstrap path. A
     * non-version current is never treated as a downgrade.
     *
     * @return array<string,mixed>
     */
    public function getMobilePreviewPreflight(string $targetVersion): array
    {
        return $this->preflight->getMobilePreviewPreflight($targetVersion);
    }

    /**
     * Compute the compatibility preflight for an update to $targetVersion.
     *
     * @return array<string,mixed>
     */
    public function getPreflight(string $targetVersion): array
    {
        return $this->preflight->getPreflight($targetVersion);
    }

    /**
     * Persist an instance-scoped update request. The instance is server-derived;
     * the preflight is recomputed here so a blocked update cannot be requested by
     * crafting a stale/forged preflight client-side.
     *
     * @param array<array-key,mixed> $data validated request body
     * @return array{operation_id:string, instance_id:string, status:string}
     */
    public function requestUpdate(array $data): array
    {
        $targetVersion = is_scalar($data['target_version'] ?? null) ? (string) $data['target_version'] : '';
        $preflightId = is_scalar($data['preflight_id'] ?? null) ? (string) $data['preflight_id'] : null;
        $acceptedRisk = (bool) ($data['accepted_migration_risk'] ?? false);

        $preflight = $this->getPreflight($targetVersion);
        if ($preflight['status'] === self::STATUS_BLOCKED) {
            throw ServiceException::withText(
                'update_blocked',
                'Update is blocked by preflight checks: ' . $this->firstErrorMessage($preflight),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $database = $preflight['database'];
        $destructive = is_array($database) && ($database['destructive'] ?? false) === true;
        if ($destructive && !$acceptedRisk) {
            throw ServiceException::withText(
                'migration_risk_not_accepted',
                'This update includes destructive database migrations; you must accept the migration risk to proceed.',
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $operation = new SystemUpdateOperation(
            $this->instance->getInstanceId(),
            $this->makeOperationId(),
            $targetVersion,
            SystemUpdateOperation::KIND_CORE,
            $now,
        );
        // Attach a managed reference (the security-context User may belong to a
        // different unit of work, which would make flush() treat it as new).
        $requesterId = $this->userContext->getCurrentUser()?->getId();
        $requestedBy = $requesterId !== null
            ? $this->entityManager->getReference(User::class, $requesterId)
            : null;
        $operation
            ->setPreflightId($preflightId)
            ->setAcceptedMigrationRisk($acceptedRisk)
            ->setRequestedBy($requestedBy)
            ->setStatus(SystemUpdateOperation::STATUS_REQUESTED, $now)
            ->setProgressPercent(0, $now)
            ->setStepsJson([
                ['name' => 'requested', 'status' => 'succeeded', 'detail' => 'Update requested from the CMS; awaiting the TPF Workbench Manager.'],
            ], $now);

        $this->entityManager->persist($operation);
        $this->entityManager->flush();

        $this->logger->info('System update requested (instance-scoped).', [
            'instance_id' => $operation->getInstanceId(),
            'operation_id' => $operation->getOperationId(),
            'target_version' => $targetVersion,
            'accepted_migration_risk' => $acceptedRisk,
            'actual_user_id' => $this->userContext->getActualUserId(),
        ]);

        return [
            'operation_id' => $operation->getOperationId(),
            'instance_id' => $operation->getInstanceId(),
            'status' => $operation->getStatus(),
        ];
    }

    /**
     * Persist an instance-scoped FRONTEND-only update request. Mirrors
     * {@see requestUpdate()} but for the stateless frontend swap: the preflight
     * is recomputed server-side (a blocked frontend cannot be requested), and the
     * operation is stored with `kind = frontend` and the target frontend version.
     * `target_version` is set to the frontend version too so the manager's
     * approval verification (keyed on the operation's target version) stays
     * consistent with the core flow.
     *
     * @param array<array-key,mixed> $data validated request body
     * @return array{operation_id:string, instance_id:string, status:string, kind:string, target_frontend_version:string}
     */
    public function requestFrontendUpdate(array $data): array
    {
        $targetVersion = is_scalar($data['target_version'] ?? null) ? (string) $data['target_version'] : '';
        $preflightId = is_scalar($data['preflight_id'] ?? null) ? (string) $data['preflight_id'] : null;

        $preflight = $this->getFrontendPreflight($targetVersion);
        if ($preflight['status'] === self::STATUS_BLOCKED) {
            throw ServiceException::withText(
                'update_blocked',
                'Frontend update is blocked by preflight checks: ' . $this->firstErrorMessage($preflight),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $operation = new SystemUpdateOperation(
            $this->instance->getInstanceId(),
            $this->makeOperationId(),
            $targetVersion,
            SystemUpdateOperation::KIND_FRONTEND,
            $now,
        );
        $requesterId = $this->userContext->getCurrentUser()?->getId();
        $requestedBy = $requesterId !== null
            ? $this->entityManager->getReference(User::class, $requesterId)
            : null;
        $operation
            ->setTargetFrontendVersion($targetVersion)
            ->setPreflightId($preflightId)
            // Frontend swaps carry no destructive migrations, so risk is never accepted.
            ->setAcceptedMigrationRisk(false)
            ->setRequestedBy($requestedBy)
            ->setStatus(SystemUpdateOperation::STATUS_REQUESTED, $now)
            ->setProgressPercent(0, $now)
            ->setStepsJson([
                ['name' => 'requested', 'status' => 'succeeded', 'detail' => 'Frontend update requested from the CMS; awaiting the TPF Workbench Manager.'],
            ], $now);

        $this->entityManager->persist($operation);
        $this->entityManager->flush();

        $this->logger->info('System frontend update requested (instance-scoped).', [
            'instance_id' => $operation->getInstanceId(),
            'operation_id' => $operation->getOperationId(),
            'target_frontend_version' => $targetVersion,
            'actual_user_id' => $this->userContext->getActualUserId(),
        ]);

        return [
            'operation_id' => $operation->getOperationId(),
            'instance_id' => $operation->getInstanceId(),
            'status' => $operation->getStatus(),
            'kind' => $operation->getKind(),
            'target_frontend_version' => $targetVersion,
        ];
    }

    /**
     * Persist an instance-scoped MOBILE-PREVIEW update request. Mirrors
     * {@see requestFrontendUpdate()} for the stateless preview swap: the
     * preflight is recomputed server-side (a blocked preview cannot be
     * requested), and the operation is stored with `kind = mobile-preview` and
     * the target preview version. `target_version` is set to the preview version
     * too so the manager's approval verification (keyed on the operation's target
     * version) stays consistent with the core flow.
     *
     * Requesting a preview onto an instance that has none yet (current version
     * `unknown`) is also the ENABLE/BOOTSTRAP path: the TPF Workbench Manager
     * provisions the `tpfwb-mobile-preview` container from the rewritten
     * compose.
     *
     * @param array<array-key,mixed> $data validated request body
     * @return array{operation_id:string, instance_id:string, status:string, kind:string, target_mobile_preview_version:string}
     */
    public function requestMobilePreviewUpdate(array $data): array
    {
        $targetVersion = is_scalar($data['target_version'] ?? null) ? (string) $data['target_version'] : '';
        $preflightId = is_scalar($data['preflight_id'] ?? null) ? (string) $data['preflight_id'] : null;

        $preflight = $this->getMobilePreviewPreflight($targetVersion);
        if ($preflight['status'] === self::STATUS_BLOCKED) {
            throw ServiceException::withText(
                'update_blocked',
                'Mobile-preview update is blocked by preflight checks: ' . $this->firstErrorMessage($preflight),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $operation = new SystemUpdateOperation(
            $this->instance->getInstanceId(),
            $this->makeOperationId(),
            $targetVersion,
            SystemUpdateOperation::KIND_MOBILE_PREVIEW,
            $now,
        );
        $requesterId = $this->userContext->getCurrentUser()?->getId();
        $requestedBy = $requesterId !== null
            ? $this->entityManager->getReference(User::class, $requesterId)
            : null;
        $operation
            ->setTargetMobilePreviewVersion($targetVersion)
            ->setPreflightId($preflightId)
            // Preview swaps carry no destructive migrations, so risk is never accepted.
            ->setAcceptedMigrationRisk(false)
            ->setRequestedBy($requestedBy)
            ->setStatus(SystemUpdateOperation::STATUS_REQUESTED, $now)
            ->setProgressPercent(0, $now)
            ->setStepsJson([
                ['name' => 'requested', 'status' => 'succeeded', 'detail' => 'Mobile-preview update requested from the CMS; awaiting the TPF Workbench Manager.'],
            ], $now);

        $this->entityManager->persist($operation);
        $this->entityManager->flush();

        $this->logger->info('System mobile-preview update requested (instance-scoped).', [
            'instance_id' => $operation->getInstanceId(),
            'operation_id' => $operation->getOperationId(),
            'target_mobile_preview_version' => $targetVersion,
            'actual_user_id' => $this->userContext->getActualUserId(),
        ]);

        return [
            'operation_id' => $operation->getOperationId(),
            'instance_id' => $operation->getInstanceId(),
            'status' => $operation->getStatus(),
            'kind' => $operation->getKind(),
            'target_mobile_preview_version' => $targetVersion,
        ];
    }

    /**
     * Status of the latest update operation for THIS instance. When no operation
     * has ever existed, returns the synthetic {@see STATUS_IDLE} state (progress
     * 0, current version) so the polling UI has a stable shape WITHOUT pretending
     * a phantom update "succeeded".
     *
     * @return array<string,mixed>
     */
    public function getStatus(): array
    {
        return $this->managerLoop->getStatus();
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
        return $this->managerLoop->getManagerLoopInfo();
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
        return $this->managerLoop->claimPendingOperation();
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
        return $this->managerLoop->recordManagerStatus($operationId, $status, $progressPercent, $steps, $message);
    }

    /**
     * @param array<string,mixed> $preflight
     */
    private function firstErrorMessage(array $preflight): string
    {
        $checks = $preflight['checks'] ?? [];
        if (is_array($checks)) {
            foreach ($checks as $check) {
                if (is_array($check) && ($check['severity'] ?? null) === 'error' && is_string($check['message'] ?? null)) {
                    return $check['message'];
                }
            }
        }

        return 'see preflight checks.';
    }

    private function makeOperationId(): string
    {
        return 'op_' . bin2hex(random_bytes(12));
    }
}

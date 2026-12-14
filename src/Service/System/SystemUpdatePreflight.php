<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Service\System;

use App\Plugin\Registry\Unified\CompatibilityError;
use App\Plugin\Registry\Unified\CoreRelease;
use App\Plugin\Versioning\PluginCompatibility;
use App\Plugin\Versioning\SemverHelper;
use App\Repository\Plugin\PluginRepository;

/**
 * The compatibility preflight of a system update (core, frontend, mobile preview): registry metadata, installed
 * plugins and the running versions. Resource and Docker checks belong to the TPF Workbench Manager. The check codes
 * and statuses are the constants of {@see SystemUpdateService}. Split from SystemUpdateService (task
 * 2026-12-08-architecture-cleanup part 10).
 */
class SystemUpdatePreflight
{
    public function __construct(
        private readonly SystemInstanceService $instance,
        private readonly PluginRepository $pluginRepository,
        private readonly SystemRegistryReader $registry,
    ) {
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
        $currentVersion = $this->instance->getFrontendVersion();
        $coreVersion = $this->instance->getCmsVersion();
        $instanceId = $this->instance->getInstanceId();

        /** @var list<array<string,scalar|null>> $checks */
        $checks = [];
        /** @var list<array{type:string,version?:string,label:string}> $options */
        $options = [];

        // The manager performs Docker/resource checks and re-verifies the signed
        // frontend release + image digest at execution. The frontend ⇄ core
        // compatibility verdict below is computed from the same signed registry
        // metadata the manager resolves, so the CMS and manager agree.
        $checks[] = [
            'code' => SystemUpdateService::CHECK_RESOURCE,
            'severity' => 'info',
            'message' => 'Signature re-verification, image-digest checks and Docker checks are performed by the TPF Workbench Manager at execution time.',
        ];

        if (SemverHelper::parse($targetVersion) === null) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_VERSION_INVALID,
                'severity' => 'error',
                'message' => sprintf('Target frontend version "%s" is not a valid version.', $targetVersion),
            ];
        }

        // The downgrade check is only meaningful when BOTH versions are real,
        // parseable versions. A frontend stamped 'unknown' (a build made before
        // version stamping) must not masquerade as a downgrade and block the
        // update — the manager re-resolves and refuses real downgrades anyway.
        if (
            SemverHelper::parse($currentVersion) !== null
            && SemverHelper::parse($targetVersion) !== null
            && SemverHelper::diffKind($currentVersion, $targetVersion) === 'downgrade'
        ) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_DOWNGRADE,
                'severity' => 'error',
                'message' => sprintf('Frontend downgrades are not supported (current %s, target %s).', $currentVersion, $targetVersion),
            ];
        }

        // Bidirectional frontend ⇄ core compatibility (the fix that keeps the CMS
        // preflight consistent with the TPF Workbench Manager): a frontend the running
        // core forbids — or one that needs a different core — must BLOCK here, not
        // sail through as "OK" only to be rejected by the manager at execution.
        foreach ($this->frontendCompatibilityChecks($coreVersion, $currentVersion, $targetVersion) as $compatCheck) {
            $checks[] = $compatCheck;
        }

        // Advisory: is the requested frontend version published in the registry?
        // A miss is a warning (not a block) — the manager re-resolves the signed
        // release and is the final authority on availability + compatibility.
        $published = $this->registry->listFrontendReleases();
        if ($published === null) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_REGISTRY_UNREACHABLE,
                'severity' => 'warning',
                'message' => 'Registry metadata for the frontend is unavailable; the TPF Workbench Manager will re-validate availability and compatibility before applying.',
            ];
        } elseif (!$this->frontendVersionPublished($published, $targetVersion)) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_REGISTRY_UNREACHABLE,
                'severity' => 'warning',
                'message' => sprintf('Frontend %s is not listed on the registry; the TPF Workbench Manager will re-validate it before applying.', $targetVersion),
            ];
        } else {
            $options[] = [
                'type' => 'frontend',
                'version' => $targetVersion,
                'label' => sprintf('TPF Workbench frontend %s', $targetVersion),
            ];
        }

        return [
            'preflight_id' => $this->makeFrontendPreflightId($instanceId, $currentVersion, $targetVersion),
            'status' => $this->deriveStatus($checks),
            'instance_id' => $instanceId,
            'current_version' => $currentVersion,
            'target_version' => $targetVersion,
            'checks' => $checks,
            'options' => $options,
            // The frontend is stateless: no database migration, no backup needed.
            'database' => [
                'destructive' => false,
                'requires_backup' => false,
                'manual_confirmation_required' => false,
            ],
            // The manager recreates only the frontend container and rolls it back
            // on a failed health check — rollback is always safe (no migrations).
            'rollback' => [
                'automatic_before_migrations' => true,
                'automatic_after_destructive_migrations' => true,
            ],
        ];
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
        $currentVersion = $this->instance->getMobilePreviewVersion();
        $coreVersion = $this->instance->getCmsVersion();
        $instanceId = $this->instance->getInstanceId();

        /** @var list<array<string,scalar|null>> $checks */
        $checks = [];
        /** @var list<array{type:string,version?:string,label:string}> $options */
        $options = [];

        // The manager performs Docker/resource checks, re-verifies the signed
        // preview release + image digest, and re-runs the per-plugin RN/Expo gate
        // at execution. The preview ⇄ core verdict below is computed from the same
        // signed registry metadata the manager resolves, so the two agree.
        $checks[] = [
            'code' => SystemUpdateService::CHECK_RESOURCE,
            'severity' => 'info',
            'message' => 'Signature re-verification, image-digest checks, the per-plugin React Native/Expo gate and Docker checks are performed by the TPF Workbench Manager at execution time.',
        ];

        if (SemverHelper::parse($targetVersion) === null) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_VERSION_INVALID,
                'severity' => 'error',
                'message' => sprintf('Target mobile-preview version "%s" is not a valid version.', $targetVersion),
            ];
        }

        // Downgrade only when BOTH versions are real, parseable versions. A
        // preview stamped 'unknown' (never provisioned) must not masquerade as a
        // downgrade and block the enable/bootstrap.
        if (
            SemverHelper::parse($currentVersion) !== null
            && SemverHelper::parse($targetVersion) !== null
            && SemverHelper::diffKind($currentVersion, $targetVersion) === 'downgrade'
        ) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_DOWNGRADE,
                'severity' => 'error',
                'message' => sprintf('Mobile-preview downgrades are not supported (current %s, target %s).', $currentVersion, $targetVersion),
            ];
        }

        // Preview ⇄ core compatibility (keeps the CMS preflight consistent with
        // the TPF Workbench Manager): a preview that needs a different core must BLOCK
        // here, not sail through as "OK" only to be rejected at execution.
        foreach ($this->mobilePreviewCompatibilityChecks($coreVersion, $currentVersion, $targetVersion) as $compatCheck) {
            $checks[] = $compatCheck;
        }

        // Advisory: is the requested preview version published in the registry? A
        // miss is a warning (not a block) — the manager re-resolves the signed
        // release and is the final authority on availability + compatibility.
        $published = $this->registry->listMobilePreviewReleases();
        if ($published === null) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_REGISTRY_UNREACHABLE,
                'severity' => 'warning',
                'message' => 'Registry metadata for the mobile preview is unavailable; the TPF Workbench Manager will re-validate availability and compatibility before applying.',
            ];
        } elseif (!$this->mobilePreviewVersionPublished($published, $targetVersion)) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_REGISTRY_UNREACHABLE,
                'severity' => 'warning',
                'message' => sprintf('Mobile preview %s is not listed on the registry; the TPF Workbench Manager will re-validate it before applying.', $targetVersion),
            ];
        } else {
            $options[] = [
                'type' => 'mobile-preview',
                'version' => $targetVersion,
                'label' => sprintf('TPF Workbench mobile preview %s', $targetVersion),
            ];
        }

        return [
            'preflight_id' => $this->makeMobilePreviewPreflightId($instanceId, $currentVersion, $targetVersion),
            'status' => $this->deriveStatus($checks),
            'instance_id' => $instanceId,
            'current_version' => $currentVersion,
            'target_version' => $targetVersion,
            'checks' => $checks,
            'options' => $options,
            // The preview is stateless: no database migration, no backup needed.
            'database' => [
                'destructive' => false,
                'requires_backup' => false,
                'manual_confirmation_required' => false,
            ],
            // The manager recreates only the preview container and rolls it back
            // on a failed health check — rollback is always safe (no migrations).
            'rollback' => [
                'automatic_before_migrations' => true,
                'automatic_after_destructive_migrations' => true,
            ],
        ];
    }

    /**
     * Compute the compatibility preflight for an update to $targetVersion.
     *
     * @return array<string,mixed>
     */
    public function getPreflight(string $targetVersion): array
    {
        $currentVersion = $this->instance->getCmsVersion();
        $instanceId = $this->instance->getInstanceId();

        /** @var list<array<string,scalar|null>> $checks */
        $checks = [];
        /** @var list<array{type:string,version?:string,label:string}> $options */
        $options = [];

        // CMS does not run resource/Docker checks — always flag that they are
        // the manager's responsibility so operators are not misled.
        $checks[] = [
            'code' => SystemUpdateService::CHECK_RESOURCE,
            'severity' => 'info',
            'message' => 'Disk, memory, port and Docker checks are performed by the TPF Workbench Manager at execution time.',
        ];

        if (SemverHelper::parse($targetVersion) === null) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_VERSION_INVALID,
                'severity' => 'error',
                'message' => sprintf('Target version "%s" is not a valid version.', $targetVersion),
            ];
        }

        $diff = SemverHelper::diffKind($currentVersion, $targetVersion);
        if ($diff === 'downgrade') {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_DOWNGRADE,
                'severity' => 'error',
                'message' => sprintf('Downgrades are not supported (current %s, target %s).', $currentVersion, $targetVersion),
            ];
        }

        $database = [
            'destructive' => false,
            'requires_backup' => true,
            'manual_confirmation_required' => false,
        ];

        $release = $this->registry->getCoreRelease($targetVersion);
        if ($release === null) {
            $checks[] = [
                'code' => SystemUpdateService::CHECK_REGISTRY_UNREACHABLE,
                'severity' => 'warning',
                'message' => 'Registry metadata for the target version is unavailable; the TPF Workbench Manager will re-validate compatibility and migrations before applying.',
            ];
        } else {
            $database = $this->readDatabaseFacts($release);
            if ($database['destructive']) {
                $checks[] = [
                    'code' => SystemUpdateService::CHECK_DESTRUCTIVE_MIGRATION,
                    'severity' => 'warning',
                    'message' => 'This update includes destructive database migrations. A backup is required and the migration risk must be accepted before requesting it.',
                ];
            }

            $minDirect = $release->minimumDirectUpgradeFrom;
            if ($minDirect !== '' && SemverHelper::compare($currentVersion, $minDirect) < 0) {
                $checks[] = [
                    'code' => SystemUpdateService::CHECK_UPGRADE_PATH,
                    'severity' => 'error',
                    'message' => sprintf('Direct upgrade to %s is not supported from %s; upgrade to at least %s first.', $targetVersion, $currentVersion, $minDirect),
                ];
            }

            $options[] = [
                'type' => 'core',
                'version' => $targetVersion,
                'label' => sprintf('TPF Workbench core %s', $targetVersion),
            ];
        }

        // Per the distribution plan ("Core update preflight must check installed
        // plugins"), an installed plugin that does not declare compatibility with
        // the target core version BLOCKS the update. The reason is the SAME
        // standardized compatibility-error object the plugin install/update flow
        // emits ({@see CompatibilityError}), so the admin/operator sees one shape
        // regardless of which installer raised it. Pinned plugins are respected
        // (audit #52): they are never auto-updated, so a pinned incompatible
        // plugin is a hard block whose reason tells the operator to unpin first.
        foreach ($this->incompatiblePlugins($targetVersion) as $incompatible) {
            $error = CompatibilityError::coreUpdateBlockedByPlugin(
                pluginId: $incompatible['id'],
                currentCoreVersion: $currentVersion,
                coreTargetVersion: $targetVersion,
                requiredCoreRange: $incompatible['range'],
                pinned: $incompatible['pinned'],
            );
            $checks[] = array_merge(
                [
                    'code' => SystemUpdateService::CHECK_PLUGIN_COMPATIBILITY,
                    'severity' => 'error',
                    'pinned' => $incompatible['pinned'],
                ],
                $error->toArray(),
            );
        }

        $status = $this->deriveStatus($checks);

        return [
            'preflight_id' => $this->makePreflightId($instanceId, $currentVersion, $targetVersion),
            'status' => $status,
            'instance_id' => $instanceId,
            'current_version' => $currentVersion,
            'target_version' => $targetVersion,
            'checks' => $checks,
            'options' => $options,
            'database' => $database,
            'rollback' => [
                // MVP policy (see distribution plan "Backup And Rollback"):
                // automatic rollback is ONLY safe before migrations. Once a
                // destructive migration has run, recovery requires restoring the
                // verified backup, so this must never claim automatic rollback.
                'automatic_before_migrations' => true,
                'automatic_after_destructive_migrations' => false,
            ],
        ];
    }

    /**
     * Read the database-migration facts from the SIGNED, signature-verified core
     * release (see {@see SystemRegistryReader::getCoreRelease()}). The release is
     * a typed {@see CoreRelease}, so these facts are taken from the verified
     * document rather than re-parsed from a raw array.
     *
     * @return array{destructive:bool,requires_backup:bool,manual_confirmation_required:bool}
     */
    private function readDatabaseFacts(CoreRelease $release): array
    {
        return [
            'destructive' => $release->destructive,
            'requires_backup' => $release->requiresBackup,
            'manual_confirmation_required' => $release->manualConfirmationRequired,
        ];
    }

    /**
     * @return list<array{id:string,range:string,pinned:bool}> installed plugins incompatible with $targetVersion
     */
    private function incompatiblePlugins(string $targetVersion): array
    {
        $incompatible = [];
        foreach ($this->pluginRepository->findAllOrderedByName() as $plugin) {
            // The CORE-axis compatibility range an installed plugin declares
            // (manifest `compatibility.tpfwb`),
            // resolved through the single backend compatibility helper so the
            // rule matches the version summary, resolver, and validator exactly.
            $range = PluginCompatibility::manifestCoreRange($plugin->getManifestJson());
            if ($range !== null && !PluginCompatibility::coreSatisfied($targetVersion, $range)) {
                $incompatible[] = [
                    'id' => $plugin->getPluginId(),
                    'range' => $range,
                    'pinned' => $plugin->isPinned(),
                ];
            }
        }

        return $incompatible;
    }

    /**
     * @param list<array<string,scalar|null>> $checks
     */
    private function deriveStatus(array $checks): string
    {
        $status = SystemUpdateService::STATUS_OK;
        foreach ($checks as $check) {
            if ($check['severity'] === 'error') {
                return SystemUpdateService::STATUS_BLOCKED;
            }
            if ($check['severity'] === 'warning') {
                $status = SystemUpdateService::STATUS_WARNING;
            }
        }

        return $status;
    }

    private function makePreflightId(string $instanceId, string $current, string $target): string
    {
        return 'pf_' . substr(hash('sha256', $instanceId . '|' . $current . '->' . $target), 0, 16);
    }

    /**
     * Registry-backed frontend ⇄ core compatibility checks for a frontend-only
     * update, mirroring the TPF Workbench Manager's `@tpfwb/manager-resolver` rule against the
     * SAME signed registry metadata so the CMS preflight and the manager agree:
     *
     *   1. the running core's `requiredFrontendRange` MUST admit the target
     *      frontend (the running core forbids an out-of-range frontend);
     *   2. the target frontend's `backendCompatibility.requiredCoreRange` MUST
     *      admit the running core (the new frontend needs a different core).
     *
     * Each violation is a BLOCKING error carrying the standardized
     * {@see CompatibilityError} shape. When a release document is unavailable
     * (offline registry / unpublished version / signature failure) that direction
     * is skipped — the existing registry-unreachable warning plus the manager's
     * execution-time check (which also enforces the core range from the instance
     * lock) remain the final authority, so a missing document never produces a
     * silent false "compatible".
     *
     * @return list<array<string,scalar|null>>
     */
    private function frontendCompatibilityChecks(string $coreVersion, string $currentFrontendVersion, string $targetFrontendVersion): array
    {
        /** @var list<array<string,scalar|null>> $checks */
        $checks = [];

        // A range check against a non-version is meaningless; the invalid-version
        // error already blocks that case.
        if (SemverHelper::parse($targetFrontendVersion) === null) {
            return $checks;
        }

        // Direction 1: does the RUNNING CORE accept this frontend?
        $core = $this->registry->getCoreRelease($coreVersion);
        if ($core !== null && !SemverHelper::satisfies($targetFrontendVersion, $core->requiredFrontendRange)) {
            $checks[] = array_merge(
                ['code' => SystemUpdateService::CHECK_FRONTEND_COMPATIBILITY, 'severity' => 'error'],
                CompatibilityError::frontendUpdateBlockedByCore(
                    currentFrontendVersion: $currentFrontendVersion,
                    targetFrontendVersion: $targetFrontendVersion,
                    coreVersion: $coreVersion,
                    requiredFrontendRange: $core->requiredFrontendRange,
                )->toArray(),
            );
        }

        // Direction 2: does this FRONTEND accept the running core?
        $frontend = $this->registry->getFrontendRelease($targetFrontendVersion);
        if ($frontend !== null && !SemverHelper::satisfies($coreVersion, $frontend->requiredCoreRange)) {
            $checks[] = array_merge(
                ['code' => SystemUpdateService::CHECK_FRONTEND_COMPATIBILITY, 'severity' => 'error'],
                CompatibilityError::frontendUpdateRequiresCore(
                    currentFrontendVersion: $currentFrontendVersion,
                    targetFrontendVersion: $targetFrontendVersion,
                    coreVersion: $coreVersion,
                    requiredCoreRange: $frontend->requiredCoreRange,
                )->toArray(),
            );
        }

        return $checks;
    }

    /** Frontend preflight ids carry a distinct prefix from core ones. */
    private function makeFrontendPreflightId(string $instanceId, string $current, string $target): string
    {
        return 'pff_' . substr(hash('sha256', 'frontend|' . $instanceId . '|' . $current . '->' . $target), 0, 16);
    }

    /**
     * Whether $version appears in the registry's published frontend list.
     *
     * @param list<array{version: string, channel: string, blocked: bool}> $published
     */
    private function frontendVersionPublished(array $published, string $version): bool
    {
        foreach ($published as $release) {
            if ($release['version'] === $version) {
                return true;
            }
        }

        return false;
    }

    /**
     * Registry-backed preview ⇄ core compatibility check for a mobile-preview
     * update, mirroring the TPF Workbench Manager's resolver rule against the SAME
     * signed registry metadata so the CMS preflight and the manager agree. Only
     * ONE direction exists (the core declares no required-preview range, the
     * preview being optional/auxiliary): the target preview's
     * `backendCompatibility.requiredCoreRange` MUST admit the running core.
     *
     * A violation is a BLOCKING error carrying the standardized
     * {@see CompatibilityError} shape. When the release document is unavailable
     * (offline registry / unpublished version / signature failure) the check is
     * skipped — the existing registry-unreachable warning plus the manager's
     * execution-time check remain the final authority, so a missing document
     * never produces a silent false "compatible".
     *
     * @return list<array<string,scalar|null>>
     */
    private function mobilePreviewCompatibilityChecks(string $coreVersion, string $currentMobilePreviewVersion, string $targetMobilePreviewVersion): array
    {
        /** @var list<array<string,scalar|null>> $checks */
        $checks = [];

        // A range check against a non-version is meaningless; the invalid-version
        // error already blocks that case.
        if (SemverHelper::parse($targetMobilePreviewVersion) === null) {
            return $checks;
        }

        // Does this PREVIEW accept the running core?
        $preview = $this->registry->getMobilePreviewRelease($targetMobilePreviewVersion);
        if ($preview !== null && !SemverHelper::satisfies($coreVersion, $preview->requiredCoreRange)) {
            $checks[] = array_merge(
                ['code' => SystemUpdateService::CHECK_MOBILE_PREVIEW_COMPATIBILITY, 'severity' => 'error'],
                CompatibilityError::mobilePreviewUpdateRequiresCore(
                    currentMobilePreviewVersion: $currentMobilePreviewVersion,
                    targetMobilePreviewVersion: $targetMobilePreviewVersion,
                    coreVersion: $coreVersion,
                    requiredCoreRange: $preview->requiredCoreRange,
                )->toArray(),
            );
        }

        return $checks;
    }

    /** Mobile-preview preflight ids carry a distinct prefix from core/frontend ones. */
    private function makeMobilePreviewPreflightId(string $instanceId, string $current, string $target): string
    {
        return 'pfm_' . substr(hash('sha256', 'mobile-preview|' . $instanceId . '|' . $current . '->' . $target), 0, 16);
    }

    /**
     * Whether $version appears in the registry's published mobile-preview list.
     *
     * @param list<array{version: string, channel: string, blocked: bool}> $published
     */
    private function mobilePreviewVersionPublished(array $published, string $version): bool
    {
        foreach ($published as $release) {
            if ($release['version'] === $version) {
                return true;
            }
        }

        return false;
    }
}

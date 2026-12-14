<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Registry\Unified;

/**
 * The single, standardized compatibility-error object used by BOTH the core
 * update preflight ({@see \App\Service\System\SystemUpdateService}) and the
 * plugin install/update flow ({@see PluginReleaseResolver}).
 *
 * Mirrors the shared TypeScript contract consumed by the frontend and the
 * Manager so an admin/operator sees the same shape regardless of which
 * installer raised it:
 *
 * ```json
 * {
 *   "component": "plugin",
 *   "component_id": "tpfwb-pl-survey_js",
 *   "current_version": "0.1.0",
 *   "target_version": "0.2.0",
 *   "required_range": ">=0.1.0 <0.2.0",
 *   "blocking": true,
 *   "message": "Plugin tpfwb-pl-survey_js is not compatible with TPF Workbench 0.2.0."
 * }
 * ```
 */
final class CompatibilityError
{
    public const COMPONENT_CORE = 'core';
    public const COMPONENT_PLUGIN = 'plugin';
    public const COMPONENT_FRONTEND = 'frontend';
    public const COMPONENT_MOBILE_PREVIEW = 'mobile-preview';

    public function __construct(
        public readonly string $component,
        public readonly string $componentId,
        public readonly ?string $currentVersion,
        public readonly ?string $targetVersion,
        public readonly string $requiredRange,
        public readonly bool $blocking,
        public readonly string $message,
    ) {
    }

    /**
     * Build the canonical compatibility error for a plugin that cannot run on
     * the requested TPF Workbench core version.
     */
    public static function pluginIncompatibleWithCore(
        string $pluginId,
        ?string $currentVersion,
        ?string $targetVersion,
        string $requiredCoreRange,
        string $coreVersion,
        bool $blocking = true,
    ): self {
        return new self(
            component: self::COMPONENT_PLUGIN,
            componentId: $pluginId,
            currentVersion: $currentVersion,
            targetVersion: $targetVersion,
            requiredRange: $requiredCoreRange,
            blocking: $blocking,
            message: sprintf(
                'Plugin %s is not compatible with TPF Workbench %s (requires core %s).',
                $pluginId,
                $coreVersion,
                $requiredCoreRange,
            ),
        );
    }

    /**
     * Build the canonical compatibility error when no published plugin version
     * is compatible with the requested core version at all.
     */
    public static function pluginNoCompatibleVersion(
        string $pluginId,
        ?string $currentVersion,
        string $coreVersion,
        bool $blocking = true,
    ): self {
        return new self(
            component: self::COMPONENT_PLUGIN,
            componentId: $pluginId,
            currentVersion: $currentVersion,
            targetVersion: null,
            requiredRange: '*',
            blocking: $blocking,
            message: sprintf(
                'Plugin %s has no published version compatible with TPF Workbench %s.',
                $pluginId,
                $coreVersion,
            ),
        );
    }

    /**
     * Build the canonical compatibility error for a CORE update that is blocked
     * by an installed plugin whose declared core range does not admit the target
     * core version. The blocking `component` is the plugin (it is what must be
     * updated/removed/unpinned), while `current_version` / `target_version` are
     * the CORE versions of the attempted update and `required_range` is the
     * plugin's required core range. Used by the core update preflight
     * ({@see \App\Service\System\SystemUpdateService}) so it speaks the same
     * shape as the plugin install/update flow.
     */
    public static function coreUpdateBlockedByPlugin(
        string $pluginId,
        string $currentCoreVersion,
        string $coreTargetVersion,
        string $requiredCoreRange,
        bool $pinned = false,
        bool $blocking = true,
    ): self {
        return new self(
            component: self::COMPONENT_PLUGIN,
            componentId: $pluginId,
            currentVersion: $currentCoreVersion,
            targetVersion: $coreTargetVersion,
            requiredRange: $requiredCoreRange,
            blocking: $blocking,
            message: sprintf(
                'Plugin %s requires TPF Workbench %s and is not compatible with target version %s (current %s).%s',
                $pluginId,
                $requiredCoreRange,
                $coreTargetVersion,
                $currentCoreVersion,
                $pinned
                    ? ' This plugin is pinned, so it will not be auto-updated; unpin and update it to a compatible version, or remove it, before updating core.'
                    : ' Update or remove the plugin, or choose a compatible target version.',
            ),
        );
    }

    /**
     * Build the canonical compatibility error for a FRONTEND-only update that is
     * blocked because the running core's `requiredFrontendRange` does not admit
     * the target frontend version (the running core forbids that frontend). The
     * operator must upgrade the core first, or pick a frontend within the range.
     *
     * `component` is the frontend (the artifact the operator is updating),
     * `current_version`/`target_version` are the FRONTEND versions, and
     * `required_range` is the core's required frontend range. Mirrors the
     * TPF Workbench Manager's `@tpfwb/manager-resolver` frontend-update verdict so the operator
     * sees the same shape regardless of which side raised it.
     */
    public static function frontendUpdateBlockedByCore(
        string $currentFrontendVersion,
        string $targetFrontendVersion,
        string $coreVersion,
        string $requiredFrontendRange,
        bool $blocking = true,
    ): self {
        return new self(
            component: self::COMPONENT_FRONTEND,
            componentId: 'tpfwb-frontend',
            currentVersion: $currentFrontendVersion,
            targetVersion: $targetFrontendVersion,
            requiredRange: $requiredFrontendRange,
            blocking: $blocking,
            message: sprintf(
                'The running TPF Workbench core %s only supports frontend %s, so frontend %s cannot be installed. Update the core to a version that supports frontend %s first, or choose a frontend within %s.',
                $coreVersion,
                $requiredFrontendRange,
                $targetFrontendVersion,
                $targetFrontendVersion,
                $requiredFrontendRange,
            ),
        );
    }

    /**
     * Build the canonical compatibility error for a FRONTEND-only update that is
     * blocked because the target frontend's `backendCompatibility.requiredCoreRange`
     * does not admit the running core version (the new frontend needs a different
     * core). The operator must upgrade the core first.
     *
     * `component` is the frontend, `current_version`/`target_version` are the
     * FRONTEND versions, and `required_range` is the frontend's required core
     * range. The other half of the bidirectional frontend ⇄ core check.
     */
    public static function frontendUpdateRequiresCore(
        string $currentFrontendVersion,
        string $targetFrontendVersion,
        string $coreVersion,
        string $requiredCoreRange,
        bool $blocking = true,
    ): self {
        return new self(
            component: self::COMPONENT_FRONTEND,
            componentId: 'tpfwb-frontend',
            currentVersion: $currentFrontendVersion,
            targetVersion: $targetFrontendVersion,
            requiredRange: $requiredCoreRange,
            blocking: $blocking,
            message: sprintf(
                'TPF Workbench frontend %s requires core %s, but this instance runs core %s. Update the core to a compatible version first, then update the frontend.',
                $targetFrontendVersion,
                $requiredCoreRange,
                $coreVersion,
            ),
        );
    }

    /**
     * Build the canonical compatibility error for a MOBILE-PREVIEW update that is
     * blocked because the target preview's `backendCompatibility.requiredCoreRange`
     * does not admit the running core version (the new preview needs a different
     * core). The optional `tpfwb-mobile-preview` image talks to the private
     * backend, so it is core-coupled; the operator must upgrade the core first.
     *
     * `component` is the mobile preview, `current_version`/`target_version` are
     * the PREVIEW versions, and `required_range` is the preview's required core
     * range. Mirrors the TPF Workbench Manager's resolver verdict so the operator sees
     * the same shape regardless of which side raised it. (There is no opposite
     * direction: the core declares no required mobile-preview range — the preview
     * is optional and auxiliary.)
     */
    public static function mobilePreviewUpdateRequiresCore(
        string $currentMobilePreviewVersion,
        string $targetMobilePreviewVersion,
        string $coreVersion,
        string $requiredCoreRange,
        bool $blocking = true,
    ): self {
        return new self(
            component: self::COMPONENT_MOBILE_PREVIEW,
            componentId: 'tpfwb-mobile-preview',
            currentVersion: $currentMobilePreviewVersion,
            targetVersion: $targetMobilePreviewVersion,
            requiredRange: $requiredCoreRange,
            blocking: $blocking,
            message: sprintf(
                'TPF Workbench mobile preview %s requires core %s, but this instance runs core %s. Update the core to a compatible version first, then update the mobile preview.',
                $targetMobilePreviewVersion,
                $requiredCoreRange,
                $coreVersion,
            ),
        );
    }

    /**
     * Build the canonical compatibility error for the plugin-API axis.
     */
    public static function pluginIncompatibleWithApi(
        string $pluginId,
        ?string $currentVersion,
        ?string $targetVersion,
        string $requiredApiRange,
        string $pluginApiVersion,
        bool $blocking = true,
    ): self {
        return new self(
            component: self::COMPONENT_PLUGIN,
            componentId: $pluginId,
            currentVersion: $currentVersion,
            targetVersion: $targetVersion,
            requiredRange: $requiredApiRange,
            blocking: $blocking,
            message: sprintf(
                'Plugin %s requires plugin API %s, but the host provides %s.',
                $pluginId,
                $requiredApiRange,
                $pluginApiVersion,
            ),
        );
    }

    /**
     * @return array{
     *     component: string,
     *     component_id: string,
     *     current_version: string|null,
     *     target_version: string|null,
     *     required_range: string,
     *     blocking: bool,
     *     message: string
     * }
     */
    public function toArray(): array
    {
        return [
            'component' => $this->component,
            'component_id' => $this->componentId,
            'current_version' => $this->currentVersion,
            'target_version' => $this->targetVersion,
            'required_range' => $this->requiredRange,
            'blocking' => $this->blocking,
            'message' => $this->message,
        ];
    }
}

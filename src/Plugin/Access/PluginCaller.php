<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Access;

use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Registry\PluginRegistryService;
use App\Service\Auth\UserContextService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Security\CallerHoldingsService;

/**
 * {@see PluginCallerInterface} on the host's own sources: the user context of
 * the request and what the caller holds ({@see \App\Service\Security\CallerHoldingsService},
 * the core's one answer to "which permissions does this person hold").
 */
final class PluginCaller implements PluginCallerInterface
{
    public function __construct(
        private readonly UserContextService $userContext,
        private readonly CallerHoldingsService $holdings,
        private readonly PluginRegistryService $registry,
        private readonly CmsPreferenceService $preferences,
    ) {
    }

    public function userId(): ?int
    {
        return $this->userContext->getEffectiveUserId();
    }

    public function userPublicId(): ?string
    {
        return $this->userContext->getCurrentUser()?->getPublicId();
    }

    public function timezone(): \DateTimeZone
    {
        $code = $this->userContext->getCurrentUser()?->getTimezone()?->getLookupCode()
            ?? $this->preferences->getDefaultTimezone()?->getLookupCode();
        if (is_string($code) && $code !== '') {
            try {
                return new \DateTimeZone($code);
            } catch (\Exception) {
                // An unknown zone name falls back to UTC.
            }
        }

        return new \DateTimeZone('UTC');
    }

    public function holds(string $pluginId, string $permission): bool
    {
        $this->assertDeclared($pluginId, $permission);
        $userId = $this->userContext->getCurrentUser()?->getId();

        // The same holdings the page rights and the role checks read (the superuser holds every permission).
        return $userId !== null && $this->holdings->holdsPermission($userId, $permission);
    }

    private function assertDeclared(string $pluginId, string $permission): void
    {
        $plugin = $this->registry->findByPluginId($pluginId);
        if ($plugin === null || !$plugin->isEnabled()) {
            throw new \InvalidArgumentException(sprintf('Plugin "%s" is not installed and enabled.', $pluginId));
        }
        foreach ((new PluginManifest($plugin->getManifestJson()))->getPermissions() as $declared) {
            if (($declared['key'] ?? null) === $permission) {
                return;
            }
        }

        throw new \InvalidArgumentException(sprintf('Plugin "%s" does not declare the permission "%s".', $pluginId, $permission));
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\EventListener;

use App\Plugin\Event\Lifecycle\PluginDisabledEvent;
use App\Plugin\Event\Lifecycle\PluginEnabledEvent;
use App\Plugin\Event\Lifecycle\PluginLifecycleEvent;
use App\Plugin\Event\Lifecycle\PluginPurgedEvent;
use App\Plugin\Event\Lifecycle\PluginUninstalledEvent;
use App\Plugin\Event\Lifecycle\PluginUpdatedEvent;
use App\Plugin\Manifest\PluginManifest;
use App\Service\Cache\Core\CacheService;
use App\Service\Sync\ChangeNoticeService;
use App\Service\Text\SystemTextResolver;
use App\Service\Text\TextStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Keeps the system texts in step with the plugins: the texts of an enabled plugin (manifest `texts`, translatable
 * settings) are part of the catalogue, so enabling, disabling, updating or uninstalling a plugin clears the cached
 * catalogue and texts and tells the clients to refetch them. A purge also deletes the administrators' overrides of the
 * plugin's texts (keys `<plugin id>.*` of the owner `system`) and the texts of the items of its resource types (owners
 * `res:<type>`, the types its manifest registers); an uninstall keeps them for a reinstall.
 *
 * Best-effort like the other listeners that follow a committed lifecycle change: a failure is logged and does not turn
 * a finished step into an error.
 */
final class PluginTextsListener
{
    public function __construct(
        private readonly TextStore $texts,
        private readonly CacheService $cache,
        private readonly ChangeNoticeService $notices,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: PluginEnabledEvent::class)]
    #[AsEventListener(event: PluginDisabledEvent::class)]
    #[AsEventListener(event: PluginUpdatedEvent::class)]
    #[AsEventListener(event: PluginUninstalledEvent::class)]
    public function onCatalogueChanged(PluginLifecycleEvent $event): void
    {
        $this->refresh($event->plugin->getPluginId());
    }

    #[AsEventListener(event: PluginPurgedEvent::class)]
    public function onPurged(PluginPurgedEvent $event): void
    {
        $pluginId = $event->plugin->getPluginId();

        try {
            $this->texts->pruneKeys(TextStore::OWNER_SYSTEM, SystemTextResolver::OWNER_ID, $pluginId . '.', []);
            foreach ((new PluginManifest($event->plugin->getManifestJson()))->getResourceTypeCodes() as $type) {
                $this->texts->deleteOwnerKind(TextStore::OWNER_RESOURCE_PREFIX . $type);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not delete the texts of a purged plugin.', [
                'plugin' => $pluginId,
                'exception' => $e,
            ]);
        }
        $this->refresh($pluginId);
    }

    private function refresh(string $pluginId): void
    {
        try {
            $this->cache->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
            $this->notices->systemTextsChanged();
        } catch (\Throwable $e) {
            $this->logger->error('Could not refresh the system texts after a plugin lifecycle step.', [
                'plugin' => $pluginId,
                'exception' => $e,
            ]);
        }
    }
}

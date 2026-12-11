<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Plugin\Lifecycle;

use App\Entity\Plugin\Plugin;
use App\Entity\Plugin\PluginOperation;
use App\Exception\ServiceException;
use App\Plugin\Archive\PluginArchivePromoter;
use App\Plugin\Bundle\PluginBundlesFileWriter;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Event\Lifecycle\PluginUninstalledEvent;
use App\Plugin\Messenger\UninstallPluginMessage;
use App\Repository\Plugin\PluginRepository;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Removes plugin packages while preserving plugin-owned data.
 *
 * Mirrors {@see PluginInstaller}/{@see PluginUpdater}:
 *
 *   1. `request()` creates the `plugin_operations` row, takes the
 *      per-plugin lock, and dispatches `UninstallPluginMessage` onto
 *      the `plugin_ops` Messenger transport. Returns immediately so
 *      the UI can subscribe to the Mercure progress topic.
 *   2. The worker (`UninstallPluginHandler`) executes
 *      `composer remove`, streams its output into
 *      `plugin_operations.logs_json`, then calls `finalize()` below.
 *   3. `finalize()` deletes the `plugins` row, regenerates the
 *      bundles file, updates the lock file, dispatches
 *      `PluginUninstalledEvent`, and releases the lock.
 *
 * Plugin-owned tables stay in place and rows tagged with `id_plugins`
 * keep their FK NULL (ON DELETE SET NULL). Re-installing the plugin
 * reconnects the existing data via the manifest's
 * `dataAccess.ownedTables` declaration, and gives the plugin its
 * catalogue rows back (styles, fields, permissions, lookups, ...) with the
 * same ids: {@see PluginCatalogueOwnership} writes down which rows were its
 * own before the plugin row is deleted (F248).
 */
final class PluginUninstaller
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PluginRepository $plugins,
        private readonly PluginOperationLock $lock,
        private readonly PluginOperationRecorder $recorder,
        private readonly PluginBundlesFileWriter $bundlesWriter,
        private readonly PluginLockFileWriter $lockFileWriter,
        private readonly PluginArchivePromoter $archivePromoter,
        private readonly PluginApiRouteSynchronizer $apiRouteSynchronizer,
        private readonly InstallModeResolver $installModeResolver,
        private readonly TransactionService $transactions,
        private readonly EventDispatcherInterface $events,
        private readonly MessageBusInterface $messageBus,
        private readonly PluginCacheInvalidator $cacheInvalidator,
        private readonly PluginDependencyGuard $dependencyGuard,
        private readonly PluginCatalogueOwnership $catalogueOwnership,
    ) {
    }

    /**
     * Stage 1 — record + dispatch. The Messenger worker takes it from
     * here and calls {@see finalize()}.
     */
    public function request(string $pluginId): PluginOperation
    {
        $this->lock->assertCanStart($pluginId);

        try {
            $plugin = $this->plugins->findOneByPluginId($pluginId);
            if (!$plugin instanceof Plugin) {
                throw ServiceException::withText('plugin_not_installed', sprintf('Plugin "%s" is not installed.', $pluginId), Response::HTTP_NOT_FOUND);
            }

            // C21: an enabled plugin that requires this one blocks the uninstall.
            $this->dependencyGuard->assertNoEnabledDependents($pluginId);

            $installMode = $this->installModeResolver->resolve();
            $operation = $this->recorder->start(
                $pluginId,
                PluginOperation::TYPE_UNINSTALL,
                $installMode,
                null,
                $plugin->getVersion(),
            );

            $opId = $operation->getId();
            if (!is_int($opId)) {
                throw new \LogicException('PluginOperation id was not generated.');
            }
            $this->messageBus->dispatch(new UninstallPluginMessage(
                operationId: $opId,
                pluginId: $pluginId,
            ));

            return $operation;
        } catch (\Throwable $e) {
            $this->lock->release($pluginId);
            throw $e;
        }
    }

    /**
     * Stage 2 — invoked by the Messenger worker after composer remove
     * succeeded. Deletes the plugin row, regenerates artefacts, fires
     * the lifecycle event, releases the lock.
     */
    public function finalize(PluginOperation $operation): void
    {
        $pluginId = $operation->getPluginId();
        try {
            $plugin = $this->plugins->findOneByPluginId($pluginId);
            if (!$plugin instanceof Plugin) {
                // Idempotent: already deleted by a previous failed attempt.
                $this->recorder->succeed($operation, 'Plugin already uninstalled');
                return;
            }

            $this->recorder->markRunning($operation, 'Finalizing plugin uninstall');
            $pluginVersion = $plugin->getVersion();
            $manifestAtUninstall = $plugin->getManifestJson();

            // F248: the plugin row is about to go, and with it `id_plugins` of every
            // catalogue row the plugin wrote. Remember which rows were its own, so
            // a reinstall gets them back with the same ids.
            $this->catalogueOwnership->remember($operation, $plugin);

            // Drop the plugin-owned `api_routes` rows BEFORE removing
            // the plugin entity. The `composer remove` step in the
            // worker already deleted the controller classes those
            // rows point at; leaving them behind (the `id_plugins`
            // FK `ON DELETE SET NULL` would otherwise just orphan
            // them with `id_plugins = NULL`) would let `ApiRouteLoader`
            // keep dispatching to controllers that no longer exist.
            // Other plugin-tagged shared rows (styles, permissions,
            // lookups, fields) intentionally stay around with their
            // ownership null'd — that's the "uninstall keeps data"
            // contract; `purge` is the destructive cleanup.
            $removedRoutes = $this->apiRouteSynchronizer->removeAllForPlugin($plugin);
            if ($removedRoutes > 0) {
                $this->recorder->appendLog($operation, 'plugin-api-routes-removed', [
                    'count' => $removedRoutes,
                ]);
            }

            $this->em->beginTransaction();
            try {
                $this->em->remove($plugin);
                $this->em->flush();
                $this->em->commit();
            } catch (\Throwable $e) {
                $this->em->rollback();
                $this->recorder->fail($operation, $e, 'uninstall');
                throw $e;
            }

            // Uninstall preserves plugin-owned data but removes the
            // bundle, routes, styles, permissions, and lookups. Every
            // cached list that touched those rows must be invalidated
            // — otherwise admin sidebars, the page editor, and the
            // permission resolver keep serving the uninstalled
            // plugin's surface until Redis is flushed by hand.
            // The plugin's own cache categories (`cacheCategories`, C4) first:
            // after this the registry no longer knows them.
            $this->cacheInvalidator->clearPluginCategories($pluginId, $manifestAtUninstall);
            $this->cacheInvalidator->invalidateAllCaches();
            $this->bundlesWriter->regenerate();
            $this->lockFileWriter->removePlugin($pluginId, $operation->getInstallMode());

            // Remove the promoted artefacts so `public/plugin-artifacts/`
            // does not keep serving the ESM bundle of an uninstalled
            // plugin and `var/plugins/<id>-<ver>/` does not pile up
            // stale staging/installed copies. Best-effort: cleanup
            // errors are recorded into the operation log but do not
            // fail the uninstall (the DB row is already gone).
            $cleanupErrors = $this->archivePromoter->cleanupArtifacts($pluginId, $pluginVersion);
            $this->recorder->appendLog($operation, 'cleanup-artifacts', [
                'pluginId' => $pluginId,
                'version' => $pluginVersion,
                'errors' => $cleanupErrors,
            ], 90);

            $this->transactions->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'plugins',
                null,
                false,
                sprintf('Plugin uninstalled: %s', $pluginId),
            );

            $this->recorder->succeed($operation, 'Plugin uninstalled', null, $plugin->getVersion());
            $this->events->dispatch(new PluginUninstalledEvent($plugin, $operation));
        } finally {
            $this->lock->release($pluginId);
        }
    }
}

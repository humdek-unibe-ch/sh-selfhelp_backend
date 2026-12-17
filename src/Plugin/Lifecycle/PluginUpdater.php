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
use App\Plugin\Backup\PluginBackupHookInterface;
use App\Plugin\Bundle\PluginBundlesFileWriter;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Event\Lifecycle\PluginUpdatedEvent;
use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Manifest\ResolvedSource;
use App\Plugin\Messenger\UpdatePluginMessage;
use App\Plugin\Migration\PluginMigrationsRunner;
use App\Plugin\Registry\PluginRegistryService;
use App\Plugin\Security\PluginCapabilityValidator;
use App\Plugin\Security\PluginMigrationScanner;
use App\Plugin\Versioning\PluginCompatibilityValidator;
use App\Plugin\Versioning\SemverHelper;
use App\Repository\Plugin\PluginRepository;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Updates an installed plugin to a new manifest version.
 *
 * Mirrors `PluginInstaller`:
 *   - `request()` validates compatibility/version-diff/capabilities and
 *     dispatches `UpdatePluginMessage` so the Messenger worker can run
 *     `composer require <package>:<newVersion>` and promote any new
 *     `.tpfwbplugin` artifacts.
 *   - `finalize()` persists the updated plugin row, regenerates the
 *     bundles file, refreshes the lock file, and dispatches
 *     `PluginUpdatedEvent`.
 *
 * Signature verification of the incoming source happens upstream in
 * `ManifestResolver` / `PluginArchiveValidator`.
 */
final class PluginUpdater
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PluginRepository $plugins,
        private readonly PluginOperationLock $lock,
        private readonly PluginOperationRecorder $recorder,
        private readonly PluginCapabilityValidator $capabilityValidator,
        private readonly PluginCompatibilityValidator $compatibilityValidator,
        private readonly PluginBackupHookInterface $backupHook,
        private readonly InstallModeResolver $installModeResolver,
        private readonly PluginLockFileReader $lockFileReader,
        private readonly PluginLockFileWriter $lockFileWriter,
        private readonly PluginBundlesFileWriter $bundlesWriter,
        private readonly PluginRegistryService $registry,
        private readonly PluginMigrationScanner $migrationScanner,
        private readonly PluginMigrationsRunner $migrationsRunner,
        private readonly PluginApiRouteSynchronizer $apiRouteSynchronizer,
        private readonly PluginCatalogueSynchronizer $catalogueSynchronizer,
        private readonly TransactionService $transactions,
        private readonly EventDispatcherInterface $events,
        private readonly MessageBusInterface $messageBus,
        private readonly PluginCacheInvalidator $cacheInvalidator,
        private readonly PluginDependencyGuard $dependencyGuard,
        private readonly ClockInterface $clock,
    ) {
    }

    public function request(
        PluginManifest $newManifest,
        ResolvedSource $resolved,
        bool $forceMajor = false,
        bool $backupBefore = false,
    ): PluginOperation {
        $pluginId = $newManifest->getPluginId();
        $this->lock->assertCanStart($pluginId);

        try {
            $existing = $this->plugins->findOneByPluginId($pluginId);
            if (!$existing instanceof Plugin) {
                throw ServiceException::withText('plugin_not_installed', sprintf(
                    'Cannot update plugin "%s": not installed. Use install instead.',
                    $pluginId
                ), Response::HTTP_NOT_FOUND);
            }

            $diff = SemverHelper::diffKind($existing->getVersion(), $newManifest->getVersion());
            if ($diff === 'same') {
                throw ServiceException::withText('plugin_already_at_version', sprintf(
                    'Plugin "%s" is already at version %s.',
                    $pluginId,
                    $newManifest->getVersion()
                ), Response::HTTP_CONFLICT);
            }
            if ($diff === 'downgrade') {
                throw ServiceException::withText('plugin_downgrade', sprintf(
                    'Cannot update plugin "%s" to an older version (%s → %s). Use rollback instead.',
                    $pluginId,
                    $existing->getVersion(),
                    $newManifest->getVersion()
                ), Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if ($diff === 'major' && !$forceMajor) {
                throw ServiceException::withText('plugin_major_update', sprintf(
                    'Plugin "%s" major update requested (%s → %s). Pass --force-major to acknowledge breaking changes.',
                    $pluginId,
                    $existing->getVersion(),
                    $newManifest->getVersion()
                ), Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $compat = $this->compatibilityValidator->check($newManifest);
            if ($compat['severity'] === 'blocking') {
                throw ServiceException::withText(
                    'plugin_incompatible',
                    'Plugin compatibility check failed: ' . implode('; ', $compat['reasons']),
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    ['compatibility' => $compat]
                );
            }

            // C21: the new version's required dependencies and conflicts.
            $this->dependencyGuard->assertCanActivate($newManifest);
            // ... and the enabled plugins that require this one must still be satisfied by the new version.
            $this->dependencyGuard->assertUpdateKeepsDependents($pluginId, $newManifest->getVersion());

            $capabilities = $this->capabilityValidator->validate($newManifest, $resolved);
            $migrationScan = $this->migrationScanner->scan($newManifest);
            $this->apiRouteSynchronizer->preflightValidate($newManifest, $resolved);
            $installMode = $this->installModeResolver->resolve();

            $operation = $this->recorder->start(
                $pluginId,
                PluginOperation::TYPE_UPDATE,
                $installMode,
                $newManifest->getVersion(),
                $existing->getVersion(),
            );

            // Backup is requested either by `--backup-before` (CLI) or
            // whenever the diff implies destructive schema work.
            $shouldBackup = $backupBefore || $diff === 'major' || $diff === 'minor';
            $backup = $shouldBackup
                ? $this->backupHook->beforeDestructive(
                    $pluginId,
                    PluginOperation::TYPE_UPDATE,
                    $this->affectedTables($existing),
                )
                : null;

            $this->recorder->snapshot($operation, [
                'currentManifest' => $existing->getManifestJson(),
                'newManifest' => $newManifest->toArray(),
                'capabilities' => $capabilities,
                'compatibility' => $compat,
                'lockFileBefore' => $this->lockFileReader->readRaw(),
                'diffKind' => $diff,
                'backup' => $backup,
                'resolvedSource' => [
                    'kind' => $resolved->kind,
                    'sourceName' => $resolved->sourceName,
                    'manifestUrl' => $resolved->manifestUrl,
                    'keyId' => $resolved->keyId,
                    'signature' => $resolved->signature,
                    'expectedChecksums' => $resolved->expectedChecksums,
                    'composer' => $resolved->composer,
                    'runtime' => $resolved->runtime,
                    'archiveStagingDir' => $resolved->archiveStagingDir,
                    // Same rationale as PluginInstaller — the runbook
                    // for managed-mode updates of standalone archives
                    // needs the backend dir + archive mode so the
                    // operator can wire the path repo correctly.
                    'archiveMode' => $resolved->archiveMode,
                    'archiveBackendDir' => $resolved->archiveBackendDir,
                ],
                'migrationScan' => $migrationScan,
            ]);

            $this->recorder->setRollbackPlan($operation, [
                'restoreLockFile' => true,
                'regenerateBundles' => true,
                'restorePackages' => true,
            ]);

            $this->transactions->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'plugins',
                $existing->getId(),
                false,
                sprintf('Plugin update requested: %s %s → %s (mode=%s, source=%s)', $pluginId, $existing->getVersion(), $newManifest->getVersion(), $installMode, $resolved->kind)
            );

            $opId = $operation->getId();
            if (!is_int($opId)) {
                throw new \LogicException('PluginOperation id was not generated.');
            }
            $this->messageBus->dispatch(new UpdatePluginMessage(
                operationId: $opId,
                manifestArray: $newManifest->toArray(),
                resolvedSource: $resolved,
            ));

            return $operation;
        } catch (\Throwable $e) {
            $this->lock->release($pluginId);
            throw $e;
        }
    }

    public function finalize(PluginOperation $operation, PluginManifest $newManifest): Plugin
    {
        $plugin = $this->plugins->findOneByPluginId($newManifest->getPluginId());
        if (!$plugin instanceof Plugin) {
            throw new \LogicException('Plugin disappeared between request() and finalize().');
        }

        $this->recorder->markRunning($operation, 'Finalizing plugin update');

        $bundleClass = $newManifest->getBackendBundleClass();
        if ($bundleClass !== null && $bundleClass !== '' && !class_exists($bundleClass)) {
            $packageHint = $newManifest->getBackendPackage() ?? $newManifest->getPluginId();
            $error = ServiceException::withText('plugin_bundle_not_autoloadable', sprintf(
                'Backend bundle class "%s" is not autoloadable after composer require. The Messenger worker reported success but the bundle did not register; check composer.json + autoload-dump for package "%s" at version "%s".',
                $bundleClass,
                $packageHint,
                $newManifest->getVersion(),
            ), Response::HTTP_PRECONDITION_FAILED);
            $this->recorder->fail($operation, $error, 'finalize:bundle-missing');
            $this->lock->release($newManifest->getPluginId());
            throw $error;
        }

        try {
            $this->em->beginTransaction();
            try {
                $frontendRuntime = $this->resolveFrontendRuntimeMetadata($newManifest, $operation);
                $plugin->setVersion($newManifest->getVersion());
                $plugin->setPluginApiVersion($newManifest->getPluginApiVersion());
                $plugin->setTrustLevel($newManifest->getTrustLevel());
                $plugin->setBackendPackage($newManifest->getBackendPackage());
                $plugin->setBackendBundleClass($newManifest->getBackendBundleClass());
                $plugin->setFrontendRuntimeUrl($frontendRuntime['entrypointUrl']);
                $plugin->setFrontendRuntimeStylesheetUrl($frontendRuntime['stylesheetUrl']);
                $plugin->setFrontendRuntimeIntegrity($frontendRuntime['integrity']);
                $plugin->setFrontendRuntimeFormat($frontendRuntime['format']);
                $plugin->setMobilePackage($newManifest->getMobilePackage());
                $plugin->setMobilePackageVersion($newManifest->getMobilePackageVersion());
                $plugin->setManifestJson($newManifest->toArray());
                $plugin->setCapabilitiesJson($this->capabilityValidator->validate($newManifest));
                $plugin->setDescription($newManifest->getDescription());
                $plugin->setName($newManifest->getName());
                $this->applySigningMetadata($plugin, $operation);
                $plugin->touchUpdatedAt(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
                $this->em->flush();
                $this->em->commit();
            } catch (\Throwable $e) {
                $this->em->rollback();
                $this->recorder->fail($operation, $e, 'finalize');
                throw $e;
            }

            $this->registry->invalidate();
            $this->bundlesWriter->regenerate();

            // Architecture §7: minor + major plugin updates always
            // carry a Doctrine migration. Run any pending plugin
            // migrations between bundles-file regeneration and lock-
            // file upsert so the new version's schema/style/permission
            // changes land before the lock file claims the new version
            // is fully installed.
            $migrationResult = $this->migrationsRunner->migrate($newManifest);
            $this->recorder->appendLog($operation, 'plugin-migrations', $migrationResult, 80);

            // Reconcile plugin-owned `api_routes` rows with the new
            // manifest: rows whose name/version still appear are
            // updated in place, rows the new manifest no longer
            // declares are deleted, and any new rows are inserted.
            // Runs AFTER the migration so any newly declared
            // permissions are resolvable by name.
            // Catalogue rows declared by the new manifest (rule 7.8):
            // renames in place, new rows, updated metadata, removed
            // permissions / lookups / style-field links.
            $catalogue = $this->catalogueSynchronizer->sync($plugin, $newManifest);
            $this->recorder->appendLog($operation, 'plugin-catalogue-sync', $catalogue, 83);

            $this->apiRouteSynchronizer->sync($plugin, $newManifest);
            $this->recorder->appendLog($operation, 'plugin-api-routes-sync', [
                'routes' => count($newManifest->getApiRoutes()),
            ], 85);

            // The new migration may have added/changed rows in
            // `styles`, `permissions`, `rel_permissions_roles`,
            // `lookups`, … and the route sync above re-shaped
            // `api_routes` / `rel_api_routes_permissions`. Invalidate
            // every impacted category so the next request sees the
            // upgraded CMS surface without an operator flushing Redis.
            $this->cacheInvalidator->invalidatePluginSurfaceCaches();

            $this->lockFileWriter->upsertPlugin($plugin, $newManifest);

            $this->recorder->succeed($operation, 'Plugin updated', $plugin, $plugin->getVersion());
            $this->events->dispatch(new PluginUpdatedEvent(
                $plugin,
                $operation,
                $operation->getFromVersion(),
                $plugin->getVersion(),
            ));

            return $plugin;
        } finally {
            $this->lock->release($newManifest->getPluginId());
        }
    }

    /**
     * Lift the signing keyId + signature out of the operation's
     * `resolvedSource` snapshot (written by `request()`) and pin them
     * on the `Plugin` entity so the lock file can render them.
     */
    private function applySigningMetadata(Plugin $plugin, PluginOperation $operation): void
    {
        $snapshots = $operation->getSnapshotsJson() ?? [];
        $resolved = $snapshots['resolvedSource'] ?? null;
        if (!is_array($resolved)) {
            return;
        }
        $keyId = $resolved['keyId'] ?? null;
        $signature = $resolved['signature'] ?? null;
        $plugin->setSigningKeyId(is_string($keyId) && $keyId !== '' ? $keyId : null);
        $plugin->setSignatureEd25519(is_string($signature) && $signature !== '' ? $signature : null);
    }

    /**
     * @return list<string>
     */
    private function affectedTables(Plugin $plugin): array
    {
        $data = $plugin->getManifestJson();
        $dataAccess = isset($data['dataAccess']) && is_array($data['dataAccess']) ? $data['dataAccess'] : [];
        $owned = $dataAccess['ownedTables'] ?? [];
        return is_array($owned) ? array_values(array_filter($owned, 'is_string')) : [];
    }

    /**
     * @return array{
     *     entrypointUrl: string|null,
     *     stylesheetUrl: string|null,
     *     integrity: string|null,
     *     format: string
     * }
     */
    private function resolveFrontendRuntimeMetadata(PluginManifest $manifest, PluginOperation $operation): array
    {
        $runtime = [
            'entrypointUrl' => $manifest->getFrontendRuntimeEntrypoint(),
            'stylesheetUrl' => $manifest->getFrontendRuntimeStylesheet(),
            'integrity' => $manifest->getFrontendRuntimeIntegrity(),
            'format' => $manifest->getFrontendRuntimeFormat(),
        ];

        $resolved = $this->getResolvedSourceSnapshot($operation);
        $kind = is_array($resolved) && is_string($resolved['kind'] ?? null) ? $resolved['kind'] : null;

        // Registry / URL updates: same self-host rationale as
        // PluginInstaller — trust the manifest rewrite emitted by the
        // worker over the snapshot's absolute URL. See
        // {@see PluginInstaller::resolveFrontendRuntimeMetadata()}.
        if ($this->isPromotedRuntimeWebPath($runtime['entrypointUrl'])) {
            return $runtime;
        }

        // Archive updates rewrite the manifest in the worker after
        // promoting runtime files into public/plugin-artifacts/.
        // Be defensive here too: if the worker hands finalize() an
        // archive manifest that still contains archive-relative paths
        // like `dist/plugin.esm.js`, persist the promoted public path
        // instead of leaking the raw manifest value into the DB.
        if ($kind === ResolvedSource::KIND_ARCHIVE) {
            $pluginVersionDir = rawurlencode($manifest->getPluginId() . '-' . $manifest->getVersion());
            if ($this->isArchiveRelativeRuntimePath($runtime['entrypointUrl'])) {
                $runtime['entrypointUrl'] = '/plugin-artifacts/' . $pluginVersionDir . '/plugin.esm.js';
            }
            if ($this->isArchiveRelativeRuntimePath($runtime['stylesheetUrl'])) {
                $runtime['stylesheetUrl'] = '/plugin-artifacts/' . $pluginVersionDir . '/plugin.css';
            }
            return $runtime;
        }

        if ($operation->getInstallMode() === Plugin::INSTALL_MODE_DEVELOPMENT
            && $kind === ResolvedSource::KIND_PASTE
        ) {
            $devEntrypoint = $manifest->getFrontendDevEntrypointUrl();
            if (is_string($devEntrypoint) && $devEntrypoint !== '') {
                $runtime['entrypointUrl'] = $devEntrypoint;
                // Mirror of `PluginInstaller::resolveFrontendRuntimeMetadata()`:
                // the archive-relative `dist/plugin.css` from the
                // manifest must be rewritten to an absolute sibling
                // of the dev entrypoint so the host injects a <link>
                // whose href points at the plugin's Vite dev runtime
                // instead of the current admin page's directory.
                if (is_string($runtime['stylesheetUrl']) && $runtime['stylesheetUrl'] !== '') {
                    $runtime['stylesheetUrl'] = $this->deriveDevStylesheetUrl($devEntrypoint);
                }
            }
            return $runtime;
        }

        $resolvedRuntime = $this->normaliseStringKeyArray($resolved['runtime'] ?? null);
        if ($resolvedRuntime !== null) {
            $runtime['entrypointUrl'] = $this->stringOrFallback($resolvedRuntime, 'entrypointUrl', $runtime['entrypointUrl']);
            $runtime['stylesheetUrl'] = $this->stringOrFallback($resolvedRuntime, 'stylesheetUrl', $runtime['stylesheetUrl']);
            $runtime['integrity'] = $this->stringOrFallback($resolvedRuntime, 'integrity', $runtime['integrity']);
            $runtime['format'] = $this->stringOrFallback($resolvedRuntime, 'format', $runtime['format']) ?? 'esm';
        }

        return $runtime;
    }

    /**
     * @return array<string,mixed>|null
     */
    private function getResolvedSourceSnapshot(PluginOperation $operation): ?array
    {
        $snapshots = $operation->getSnapshotsJson() ?? [];
        return $this->normaliseStringKeyArray($snapshots['resolvedSource'] ?? null);
    }

    /**
     * @return array<string,mixed>|null
     */
    private function normaliseStringKeyArray(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $out = [];
        foreach ($value as $key => $entry) {
            if (is_string($key)) {
                $out[$key] = $entry;
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $data
     */
    private function stringOrFallback(array $data, string $key, ?string $fallback): ?string
    {
        $value = $data[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private function isArchiveRelativeRuntimePath(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        if (str_starts_with($value, '/')) {
            return false;
        }

        return !preg_match('#^[a-z][a-z0-9+.-]*://#i', $value);
    }

    private function isPromotedRuntimeWebPath(?string $value): bool
    {
        return is_string($value) && str_starts_with($value, '/plugin-artifacts/');
    }

    /**
     * Mirror of `PluginInstaller::deriveDevStylesheetUrl()` — replaces
     * the trailing path segment of `$devEntrypointUrl` with
     * `plugin.css` so the host injects an absolute URL pointing at
     * the plugin's Vite dev runtime. Kept as a sibling helper rather
     * than extracting into a trait because the Installer / Updater
     * already duplicate their other runtime-URL helpers and the
     * convention is intentional.
     */
    private function deriveDevStylesheetUrl(string $devEntrypointUrl): string
    {
        $hashPos = strpos($devEntrypointUrl, '#');
        $base = $hashPos !== false ? substr($devEntrypointUrl, 0, $hashPos) : $devEntrypointUrl;
        $queryPos = strpos($base, '?');
        if ($queryPos !== false) {
            $base = substr($base, 0, $queryPos);
        }
        $lastSlash = strrpos($base, '/');
        if ($lastSlash === false) {
            return $devEntrypointUrl;
        }
        return substr($base, 0, $lastSlash + 1) . 'plugin.css';
    }
}

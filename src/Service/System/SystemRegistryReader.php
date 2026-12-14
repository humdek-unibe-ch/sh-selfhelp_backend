<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Service\System;

use App\Plugin\Registry\Unified\CoreRelease;
use App\Plugin\Registry\Unified\FrontendRelease;
use App\Plugin\Registry\Unified\MobilePreviewRelease;
use App\Plugin\Registry\Unified\UnifiedRegistryClient;
use Psr\Log\LoggerInterface;

/**
 * The ONE registry reader the instance-scoped system layer uses for its
 * advisory update preflight, registry-reachability health, and advisory feed.
 *
 * It is a thin, fail-soft adapter over the SAME signed {@see UnifiedRegistryClient}
 * the plugin install/Available flow uses, so there is a single registry HTTP +
 * Ed25519-verification path on the backend (the previous unsigned
 * `HttpSystemRegistryGateway` is gone). Core release metadata used by the
 * preflight is therefore signature-verified before the operator ever sees it; a
 * tampered or unsigned core release degrades to `null` (the TPF Workbench Manager
 * remains the final verifier that re-checks signatures + image digests before
 * pulling anything).
 *
 * Every method returns null / false on ANY failure so the CMS never blocks on
 * registry availability (an existing instance must keep running through a
 * registry outage).
 */
class SystemRegistryReader
{
    public function __construct(
        private readonly UnifiedRegistryClient $client,
        private readonly LoggerInterface $logger,
        private readonly string $registryUrl,
    ) {
    }

    /**
     * Fetch the signed, signature-verified core release document for a version,
     * or null when the registry is unreachable, the version is not published, or
     * the signature does not verify.
     */
    public function getCoreRelease(string $version): ?CoreRelease
    {
        try {
            $index = $this->client->fetchIndex($this->registryUrl);
            foreach ($index->coreRefsSorted() as $ref) {
                if ($ref->version === $version) {
                    return $this->client->fetchCoreRelease($index->resolveUrl($ref->releaseUrl), [], $ref);
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->logger->info('System registry core-release fetch failed; preflight degrades to offline mode.', [
                'version' => $version,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The core release refs published in the registry index (newest first), or
     * null when the registry is unreachable. Feeds the admin "Request an
     * update" version picker; only refs are read here — the SIGNED release
     * document is still fetched + verified per version by the preflight.
     *
     * @return list<array{version: string, channel: string, blocked: bool}>|null
     */
    public function listCoreReleases(): ?array
    {
        try {
            $index = $this->client->fetchIndex($this->registryUrl);

            $releases = [];
            foreach ($index->coreRefsSorted() as $ref) {
                $releases[] = ['version' => $ref->version, 'channel' => $ref->channel, 'blocked' => $ref->blocked];
            }

            return $releases;
        } catch (\Throwable $e) {
            $this->logger->info('System registry core-release listing failed; releases degrade to offline mode.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Fetch the signed, signature-verified frontend release document for a
     * version, or null when the registry is unreachable, the version is not
     * published, or the signature does not verify. Used by the frontend-only
     * update preflight to read the frontend's `backendCompatibility.requiredCoreRange`
     * so the CMS can apply the SAME bidirectional frontend ⇄ core compatibility
     * rule the TPF Workbench Manager enforces at execution time.
     */
    public function getFrontendRelease(string $version): ?FrontendRelease
    {
        try {
            $index = $this->client->fetchIndex($this->registryUrl);
            foreach ($index->frontendRefsSorted() as $ref) {
                if ($ref->version === $version) {
                    return $this->client->fetchFrontendRelease($index->resolveUrl($ref->releaseUrl), [], $ref);
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->logger->info('System registry frontend-release fetch failed; preflight degrades to offline mode.', [
                'version' => $version,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The frontend release refs published in the registry index (newest first),
     * or null when the registry is unreachable. Feeds the CMS frontend-only
     * update version picker; only refs are read here — the frontend ships
     * independently of the core, so a newer compatible frontend can exist for an
     * instance already on the newest core. The TPF Workbench Manager remains the
     * trusted verifier that re-resolves compatibility + verifies the signed
     * Docker release before pulling.
     *
     * @return list<array{version: string, channel: string, blocked: bool}>|null
     */
    public function listFrontendReleases(): ?array
    {
        try {
            $index = $this->client->fetchIndex($this->registryUrl);

            $releases = [];
            foreach ($index->frontendRefsSorted() as $ref) {
                $releases[] = ['version' => $ref->version, 'channel' => $ref->channel, 'blocked' => $ref->blocked];
            }

            return $releases;
        } catch (\Throwable $e) {
            $this->logger->info('System registry frontend-release listing failed; releases degrade to offline mode.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Fetch the signed, signature-verified mobile-preview release document for a
     * version, or null when the registry is unreachable, the version is not
     * published, or the signature does not verify. Used by the mobile-preview
     * update preflight to read the preview's `backendCompatibility.requiredCoreRange`
     * so the CMS can apply the SAME preview ⇄ core compatibility rule the TPF Workbench
     * Manager enforces at execution time.
     */
    public function getMobilePreviewRelease(string $version): ?MobilePreviewRelease
    {
        try {
            $index = $this->client->fetchIndex($this->registryUrl);
            foreach ($index->mobilePreviewRefsSorted() as $ref) {
                if ($ref->version === $version) {
                    return $this->client->fetchMobilePreviewRelease($index->resolveUrl($ref->releaseUrl), [], $ref);
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->logger->info('System registry mobile-preview-release fetch failed; preflight degrades to offline mode.', [
                'version' => $version,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The mobile-preview release refs published in the registry index (newest
     * first), or null when the registry is unreachable. Feeds the CMS
     * mobile-preview update version picker; only refs are read here — the
     * optional preview ships independently of the core, so a newer compatible
     * preview can exist for an instance already on the newest core. The TPF Workbench
     * Manager remains the trusted verifier that re-resolves compatibility + the
     * per-plugin RN/Expo gate before any image is pulled.
     *
     * @return list<array{version: string, channel: string, blocked: bool}>|null
     */
    public function listMobilePreviewReleases(): ?array
    {
        try {
            $index = $this->client->fetchIndex($this->registryUrl);

            $releases = [];
            foreach ($index->mobilePreviewRefsSorted() as $ref) {
                $releases[] = ['version' => $ref->version, 'channel' => $ref->channel, 'blocked' => $ref->blocked];
            }

            return $releases;
        } catch (\Throwable $e) {
            $this->logger->info('System registry mobile-preview-release listing failed; releases degrade to offline mode.', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Whether the official registry index is currently reachable + parseable.
     * Used by the health endpoint to report registry availability without
     * blocking the instance.
     */
    public function isReachable(): bool
    {
        try {
            $this->client->fetchIndex($this->registryUrl);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Fetch the security-advisory feed, or null when the registry is unreachable
     * or no feed is published. The feed is informational (not signature-gated).
     *
     * @return array<string,mixed>|null
     */
    public function getAdvisoryFeed(): ?array
    {
        try {
            $index = $this->client->fetchIndex($this->registryUrl);

            return $this->client->fetchAdvisoryFeed($index);
        } catch (\Throwable $e) {
            $this->logger->info('System registry advisory fetch failed; advisories degrade to "could not check".', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Registry\Unified;

use App\Plugin\Registry\Unified\CanonicalJson;
use App\Plugin\Registry\Unified\RegistryIndex;
use App\Plugin\Registry\Unified\RegistryReleaseRef;
use App\Plugin\Registry\Unified\UnifiedRegistryClient;
use App\Plugin\Security\PluginSignatureVerifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Cross-installer SAME-FIXTURE parity — backend ⟷ official registry (#49 / #53).
 *
 * {@see CrossInstallerManagerFixtureParityTest} proves the backend verifies a
 * CORE release the Manager authored. This closes the other half of "one registry
 * feeds both installers": it consumes the ACTUAL entries the official
 * `tpfwb-registry` publishes — its `registry.json` index plus the signed
 * `releases/core/*.json` and `releases/plugins/*.json` documents — through the
 * SAME {@see UnifiedRegistryClient} the live admin flows use.
 *
 * The registry signs with `sign-release.mjs`, which ships NO inline
 * `security.signedPayload` (only `signedPayloadSha256`), so the backend MUST
 * recompute the canonical JSON to (a) match the digest and (b) verify the
 * Ed25519 signature. A passing verification proves the backend {@see CanonicalJson}
 * is byte-identical to the registry `canonicalStringify` that produced the
 * signature — genuine cross-installer canonical parity on the real published data.
 *
 * The registry always publishes a core release, so it carries the proof. The plugin
 * test runs on whatever plugin releases the index lists and skips while it lists none
 * (the retired SurveyJS releases were removed on 2026-12-05; a plugin release exists
 * again once one is built for the current plugin API).
 *
 * Skipped automatically when the sibling registry repo is not checked out (CI
 * isolation); runs in the dev workspace layout.
 */
#[Group('plugin')]
final class CrossInstallerRegistryFixtureParityTest extends TestCase
{
    private const BASE_URL = 'https://humdek-unibe-ch.github.io/tpfwb-registry';

    private function registryRoot(): string
    {
        // The registry checkout was renamed from plugins/tpfwb-registry to
        // tpfwb-registry on 2026-06-10 (GitHub repo name unchanged); accept both
        // workspace layouts.
        $workspace = \dirname(__DIR__, 5);
        foreach (['/tpfwb-registry', '/plugins/tpfwb-registry'] as $candidate) {
            if (is_file($workspace . $candidate . '/registry.json')) {
                return $workspace . $candidate;
            }
        }

        return $workspace . '/tpfwb-registry';
    }

    private function trustedVerifier(): PluginSignatureVerifier
    {
        // Trust exactly what the registry publishes: the ACTIVE public keys in
        // its committed keys/trusted-keys.json (the `prod` publisher key —
        // nothing secret is checked in). The published release documents must
        // verify against the registry's own published trust anchors.
        $raw = (string) file_get_contents($this->registryRoot() . '/keys/trusted-keys.json');
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['keys'] ?? null, 'registry trusted-keys.json must list keys');

        $trusted = [];
        foreach ($decoded['keys'] as $key) {
            if (is_array($key) && ($key['status'] ?? null) === 'active'
                && is_string($key['keyId'] ?? null) && is_string($key['publicKey'] ?? null)) {
                $trusted[$key['keyId']] = $key['publicKey'];
            }
        }
        self::assertNotSame([], $trusted, 'registry trusted-keys.json must contain at least one active key');
        self::assertArrayNotHasKey(
            'tpfwb-official-2026',
            $trusted,
            'the retired deterministic bootstrap key must never reappear in production trust',
        );

        return new PluginSignatureVerifier(
            $trusted,
            true,
            new NullLogger(),
            'test',
        );
    }

    /**
     * Parse the official `registry.json` into the backend's {@see RegistryIndex},
     * skipping the test when the sibling registry repo is not checked out.
     */
    private function loadIndex(string $root): RegistryIndex
    {
        $indexPath = $root . '/registry.json';
        if (!is_file($indexPath)) {
            self::markTestSkipped('tpfwb-registry repo not checked out alongside the backend.');
        }

        $decodedIndex = json_decode((string) file_get_contents($indexPath), true);
        self::assertIsArray($decodedIndex);
        $indexData = [];
        foreach ($decodedIndex as $key => $value) {
            $indexData[(string) $key] = $value;
        }

        return RegistryIndex::fromArray($indexData, 'official registry.json');
    }

    /**
     * The same client the live admin flows use, reading the registry checkout
     * instead of the network (the published base URL maps onto the checkout).
     */
    private function clientReadingTheCheckout(string $root): UnifiedRegistryClient
    {
        $http = new MockHttpClient(function (string $method, string $url) use ($root): MockResponse {
            $rel = ltrim(str_replace(self::BASE_URL, '', $url), '/');
            $file = $root . '/' . $rel;
            if (is_file($file)) {
                return new MockResponse((string) file_get_contents($file));
            }
            return new MockResponse('not found', ['http_code' => 404]);
        });

        return new UnifiedRegistryClient($http, $this->trustedVerifier(), new NullLogger());
    }

    /**
     * Direct canonical-byte parity on a real signed release document: the backend
     * canonical encoder over the security-stripped document reproduces the EXACT
     * digest the registry signer recorded. No inline signedPayload exists, so this
     * is genuine recomputation parity.
     */
    private function assertBackendCanonicalJsonMatchesTheRegistrySigner(string $root, RegistryReleaseRef $ref): void
    {
        $releasePath = $root . '/' . ltrim($ref->releaseUrl, '/');
        self::assertFileExists($releasePath);
        $decoded = json_decode((string) file_get_contents($releasePath), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['security']);
        self::assertArrayNotHasKey('signedPayload', $decoded['security'], 'registry sign-release.mjs ships no inline payload');
        $clone = $decoded;
        unset($clone['security']);
        $declaredHash = $decoded['security']['signedPayloadSha256'] ?? null;
        self::assertIsString($declaredHash);
        $expectedHash = strtolower((string) preg_replace('/^sha256:/i', '', $declaredHash));
        self::assertSame(
            $expectedHash,
            hash('sha256', CanonicalJson::encode($clone)),
            sprintf('backend canonical JSON of the registry-authored %s@%s is byte-identical to the registry signer', $ref->id, $ref->version),
        );
    }

    public function testBackendConsumesTheOfficialRegistryCoreRelease(): void
    {
        $root = $this->registryRoot();
        $index = $this->loadIndex($root);

        // (1) The newest core release is the one the backend reads for advisory preflight.
        // The official catalogue was emptied in the 2026-12-09 rebrand (first release is a
        // follow-up task); with none listed there is nothing to compare.
        $refs = $index->coreRefsSorted();
        if ($refs === []) {
            self::markTestSkipped('The official registry lists no core release yet.');
        }
        $newest = $refs[0];

        // (2) Canonical-byte parity on the real signed document.
        $this->assertBackendCanonicalJsonMatchesTheRegistrySigner($root, $newest);

        // (3) Full client path: follow the ref to its signed release document and
        //     Ed25519-verify it against the registry's published trust anchors.
        $release = $this->clientReadingTheCheckout($root)->fetchCoreRelease(
            $index->resolveUrl($newest->releaseUrl),
            [],
            $newest,
        );
        self::assertSame($newest->id, $release->id);
        self::assertSame($newest->version, $release->version);
    }

    public function testBackendConsumesTheOfficialRegistryPluginReleases(): void
    {
        $root = $this->registryRoot();
        $index = $this->loadIndex($root);

        // The registry lists a plugin release only while its plugin API and manifest
        // shape are current (the retired SurveyJS 0.1.0 to 0.3.4 were removed on
        // 2026-12-05). With none listed there is nothing to compare; this test runs
        // again as soon as one is published.
        $refsById = $index->pluginRefsById();
        if ($refsById === []) {
            self::markTestSkipped('The official registry lists no plugin release yet.');
        }

        // (1) Canonical-byte parity on every real signed plugin release document.
        foreach ($refsById as $refs) {
            foreach ($refs as $ref) {
                $this->assertBackendCanonicalJsonMatchesTheRegistrySigner($root, $ref);
            }
        }

        // (2) Full client path: follow each ref to its signed release document and
        //     Ed25519-verify it through the SAME client the admin flow uses.
        $byId = $this->clientReadingTheCheckout($root)->fetchPluginReleases($index);
        foreach ($refsById as $pluginId => $refs) {
            self::assertArrayHasKey($pluginId, $byId, sprintf('plugin "%s" is fetched and verified', $pluginId));
            self::assertCount(\count($refs), $byId[$pluginId], sprintf('every listed release of "%s" is fetched and verified', $pluginId));
            foreach ($byId[$pluginId] as $release) {
                self::assertTrue($release->official);
            }
        }
    }
}

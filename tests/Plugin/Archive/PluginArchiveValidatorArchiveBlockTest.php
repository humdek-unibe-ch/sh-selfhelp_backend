<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Archive;

use App\Plugin\Archive\PluginArchiveException;
use App\Plugin\Archive\PluginArchiveValidator;
use App\Plugin\Manifest\PluginManifestLoader;
use App\Plugin\Manifest\PluginManifestValidator;
use App\Plugin\Manifest\ResolvedSource;
use App\Plugin\Security\PluginSignatureVerifier;
use App\Plugin\Security\SignedPayloadBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Plugin API 0.5.0: the `archive` block of an archive's `plugin.json` is required. An archive
 * without it is refused naming the block; nothing is defaulted to `connected`. The same archive
 * with `{"mode": "connected"}` validates, so the refusal is caused by the missing block alone.
 */
#[Group('plugin')]
final class PluginArchiveValidatorArchiveBlockTest extends TestCase
{
    private const KEY_ID = 'humdek-2026-01';

    private string $stagingDir;
    private Filesystem $fs;
    private string $publicKey;

    /** @var non-empty-string */
    private string $privateKey;

    protected function setUp(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('ext-sodium is required.');
        }
        $this->fs = new Filesystem();
        $this->stagingDir = sys_get_temp_dir() . '/sh-archive-block-' . bin2hex(random_bytes(4));
        $this->fs->mkdir($this->stagingDir);

        $keypair = sodium_crypto_sign_keypair();
        $this->publicKey = base64_encode(sodium_crypto_sign_publickey($keypair));
        $this->privateKey = sodium_crypto_sign_secretkey($keypair);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->stagingDir)) {
            $this->fs->remove($this->stagingDir);
        }
    }

    public function testAConnectedArchiveWithItsArchiveBlockValidates(): void
    {
        $this->stage(['mode' => 'connected']);

        $result = $this->validator()->validate($this->stagingDir);

        self::assertSame('qa-archive-block-probe', $result['manifest']->getPluginId());
        self::assertSame(ResolvedSource::KIND_ARCHIVE, $result['resolved']->kind);
        self::assertSame(ResolvedSource::ARCHIVE_MODE_CONNECTED, $result['resolved']->archiveMode);
    }

    public function testAnArchiveWithoutTheArchiveBlockIsRefusedNamingTheBlock(): void
    {
        $this->stage(null);

        try {
            $this->validator()->validate($this->stagingDir);
            self::fail('An archive without the archive block must be refused.');
        } catch (PluginArchiveException $e) {
            self::assertStringContainsString('"archive" block', $e->getMessage());
        }
    }

    /**
     * Writes a connected archive with a valid signature over the payload that carries `$archive`
     * (null leaves the block out of `plugin.json`; the signature is then over a payload with
     * the connected block, as a publisher that forgot the block in the manifest would produce).
     *
     * @param array<string, mixed>|null $archive
     */
    private function stage(?array $archive): void
    {
        $artifacts = $this->stagingDir . '/artifacts';
        $this->fs->mkdir($artifacts);
        file_put_contents($artifacts . '/plugin.esm.js', "export const register = () => ({ id: 'qa-archive-block-probe' });\n");
        file_put_contents(
            $artifacts . '/SHA256SUMS',
            hash_file('sha256', $artifacts . '/plugin.esm.js') . "  artifacts/plugin.esm.js\n",
        );

        $composer = ['package' => 'humdek/qa-archive-block-probe', 'version' => '1.0.0'];
        $compatibility = ['selfhelp' => '>=0.1.0 <0.2.0', 'php' => '^8.4'];
        $manifest = [
            'id' => 'qa-archive-block-probe',
            'name' => 'QA archive block probe',
            'version' => '1.0.0',
            'pluginApiVersion' => '0.5.0',
            'compatibility' => $compatibility,
            'backend' => [
                'bundleClass' => 'Humdek\\QaArchiveBlockProbeBundle\\HumdekQaArchiveBlockProbeBundle',
                'composer' => $composer,
            ],
            'frontend' => ['runtime' => ['entrypoint' => 'dist/plugin.esm.js', 'format' => 'esm']],
            'security' => ['trustLevel' => 'reviewed', 'capabilities' => ['backendBundle', 'frontendStyles']],
        ];
        if ($archive !== null) {
            $manifest['archive'] = $archive;
        }
        file_put_contents($this->stagingDir . '/plugin.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $signedPayload = (new SignedPayloadBuilder())->build([
            'pluginId' => 'qa-archive-block-probe',
            'version' => '1.0.0',
            'composer' => $composer,
            'runtime' => ['entrypointUrl' => 'artifacts/plugin.esm.js', 'format' => 'esm'],
            'checksums' => ['frontendEsm' => 'sha256-' . hash_file('sha256', $artifacts . '/plugin.esm.js')],
            'compatibility' => $compatibility,
            'archive' => ['mode' => 'connected'],
        ]);
        file_put_contents($this->stagingDir . '/signature.json', json_encode([
            'keyId' => self::KEY_ID,
            'signature' => base64_encode(sodium_crypto_sign_detached($signedPayload, $this->privateKey)),
            'signedPayload' => $signedPayload,
        ], JSON_PRETTY_PRINT) . "\n");
    }

    private function validator(): PluginArchiveValidator
    {
        $schema = (string) realpath(__DIR__ . '/../../../docs/plugins/plugin-manifest.schema.json');
        self::assertFileExists($schema);

        return new PluginArchiveValidator(
            new PluginManifestLoader(new PluginManifestValidator($schema)),
            new SignedPayloadBuilder(),
            new PluginSignatureVerifier(trustedKeys: [self::KEY_ID => $this->publicKey], requireSignature: true, appEnv: 'test'),
        );
    }
}

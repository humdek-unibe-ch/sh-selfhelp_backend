<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Release-manifest floor for the current wave (core 0.2.0: the December revision rework; plugin API 0.5.0;
 * the frontend that adopts the new screens and routes and the one-shape contracts of the leftover cleanup is 0.2.2).
 * Registry pairing uses supports.frontend (not shared SemVer alone).
 * Mobile pairing is intentionally one-directional via mobile supports.core.
 *
 * The release gate of `docker-release.yml` reads the same three declarations (`selfhelp_cms_version_default`,
 * `selfhelp_plugin_api_version_default` and `release-manifest.json`); a test here keeps them in step before a tag
 * is made.
 */
final class ReleaseManifestWaveTest extends TestCase
{
    use \App\Tests\Support\NarrowsJson;

    private const CORE_VERSION = '0.2.0';
    private const PLUGIN_API_VERSION = '0.5.0';

    public function testSupportsFrontendRequires022ForCore020(): void
    {
        $manifest = $this->loadManifest();
        self::assertSame('core', $manifest['kind'] ?? null);
        $supports = self::asArray($manifest['supports'] ?? null);
        self::assertSame('>=0.2.2 <0.3.0', $supports['frontend'] ?? null);
        self::assertSame('>=1.7.0', $supports['manager'] ?? null);
        self::assertSame(self::PLUGIN_API_VERSION, $manifest['pluginApiVersion'] ?? null);
    }

    public function testCore020WithFrontend022IsSupportedByDeclaredRange(): void
    {
        $range = $this->frontendSupportRange();
        self::assertTrue($this->satisfiesPre1Range('0.2.2', $range));
        self::assertTrue($this->satisfiesPre1Range('0.2.7', $range), 'a patch of the same minor pairs');
    }

    public function testCore020RejectsFrontendBelow022AndFromTheNextMinor(): void
    {
        $range = $this->frontendSupportRange();
        self::assertFalse($this->satisfiesPre1Range('0.1.79', $range), 'the frontend of the last 0.1 wave does not know the new routes');
        self::assertFalse($this->satisfiesPre1Range('0.2.1', $range), 'a 0.2.1 frontend still sends the retired request shapes');
        self::assertFalse($this->satisfiesPre1Range('0.3.0', $range), 'every pre-1.0 minor is breaking');
    }

    public function testTheHostDeclarationsAgreeWithTheManifestAndTheChangelog(): void
    {
        // The service file uses container tags (`!tagged_iterator`); the parameters are all this test reads.
        $services = Yaml::parseFile(dirname(__DIR__, 3) . '/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);
        $parameters = self::asArray(self::asArray($services)['parameters'] ?? null);

        $pluginApiOfTheHost = $parameters['selfhelp_plugin_api_version_default'] ?? null;

        self::assertSame(self::CORE_VERSION, $parameters['selfhelp_cms_version_default'] ?? null);
        self::assertSame(self::PLUGIN_API_VERSION, $pluginApiOfTheHost);
        self::assertSame(
            $pluginApiOfTheHost,
            $this->loadManifest()['pluginApiVersion'] ?? null,
            'docker-release.yml refuses a tag whose manifest names another plugin API version than services.yaml',
        );

        $changelog = (string) file_get_contents(dirname(__DIR__, 3) . '/CHANGELOG.md');
        self::assertMatchesRegularExpression(
            '/\A# v' . preg_quote(self::CORE_VERSION, '/') . '\b/',
            $changelog,
            'the newest entry of CHANGELOG.md is the version this tree declares',
        );
    }

    public function testDoesNotDeclareSupportsMobile(): void
    {
        $manifest = $this->loadManifest();
        $supports = self::asArray($manifest['supports'] ?? null);
        self::assertIsString($supports['frontend'] ?? null);
        self::assertArrayNotHasKey(
            'mobile',
            $supports,
            'core does not declare supports.mobile; mobile→core is one-directional via mobile supports.core',
        );
    }

    public function testAuthDeepLinkPatternsMatchSeededPageRoutes(): void
    {
        // Mobile pre-auth deep-link ownership keeps these patterns locally;
        // they must stay aligned with the seeded page_routes migration.
        $migration = (string) file_get_contents(
            dirname(__DIR__, 3) . '/migrations/Version20260710093044.php',
        );
        self::assertStringContainsString("'/validate/{user_id}/{token}'", $migration);
        self::assertStringContainsString("'/reset/{user_id}/{token}'", $migration);
        self::assertStringContainsString("'token' => '[A-Za-z0-9._~-]+'", $migration);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadManifest(): array
    {
        $path = dirname(__DIR__, 3) . '/release-manifest.json';
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return self::asArray($decoded);
    }

    private function frontendSupportRange(): string
    {
        $manifest = $this->loadManifest();
        $supports = self::asArray($manifest['supports'] ?? null);
        $range = $supports['frontend'] ?? null;
        self::assertIsString($range);

        return $range;
    }

    /**
     * Minimal checker for the wave's `>=X.Y.Z <A.B.C` style ranges without
     * requiring composer/semver in the unit-test autoload path.
     */
    private function satisfiesPre1Range(string $version, string $range): bool
    {
        if (!preg_match('/^>=(\d+\.\d+\.\d+)\s+<(\d+\.\d+\.\d+)$/', trim($range), $m)) {
            self::fail('Unexpected supports.frontend range: ' . $range);
        }

        return version_compare($version, $m[1], '>=') && version_compare($version, $m[2], '<');
    }
}

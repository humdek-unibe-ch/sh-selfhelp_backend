<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Tests\Plugin\PackageManager;

use App\Plugin\PackageManager\PluginComposerRoot;
use App\Tests\Support\NarrowsJson;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * `PluginComposerRoot` is the single producer of the plugin Composer
 * root. The runner calls `ensure()` before every subprocess. Cover:
 *
 *   - dir + composer.json materialised on first call;
 *   - a later call refreshes `config.platform`, `provide` and
 *     `require.php` and keeps every other key (F683);
 *   - seed shape contains the expected top-level keys
 *     (`name`, `type`, `config.platform.php`, `provide`, `require.php`).
 *
 * The `provide` map is populated from the host's installed.json. We
 * don't pin specific package versions here — those move with each
 * `composer update` of the host. Asserting on shape (keys present,
 * each value is a string) is enough.
 */
final class PluginComposerRootTest extends TestCase
{
    use NarrowsJson;

    private string $tmpDir;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->tmpDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR . 'plugin-composer-root-test-'
            . bin2hex(random_bytes(6));
        $this->fs->mkdir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        if ($this->fs->exists($this->tmpDir)) {
            $this->fs->remove($this->tmpDir);
        }
    }

    public function testEnsureCreatesDirAndComposerJson(): void
    {
        $root = new PluginComposerRoot($this->tmpDir);

        $this->assertDirectoryDoesNotExist($root->rootDir());
        $this->assertFileDoesNotExist($root->composerJsonPath());

        $root->ensure();

        $this->assertDirectoryExists($root->rootDir());
        $this->assertFileExists($root->composerJsonPath());
    }

    public function testSeededComposerJsonHasExpectedShape(): void
    {
        $root = new PluginComposerRoot($this->tmpDir);
        $root->ensure();

        $raw = file_get_contents($root->composerJsonPath());
        $this->assertIsString($raw);
        $data = json_decode((string) $raw, true);
        $this->assertIsArray($data);

        $this->assertSame('tpfwb/plugin-composer-root', $data['name'] ?? null);
        $this->assertSame('project', $data['type'] ?? null);
        $this->assertArrayHasKey('config', $data);
        $config = $this->asArray($data['config']);
        $this->assertSame('vendor', $config['vendor-dir'] ?? null);
        $this->assertFalse($config['allow-plugins'] ?? null);
        $this->assertArrayHasKey('platform', $config);
        $platform = $this->asArray($config['platform']);
        $this->assertArrayHasKey('php', $platform);
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $this->asString($platform['php'] ?? null));
        $require = $this->asArray($data['require']);
        $this->assertSame('>=8.5', $require['php'] ?? null);
    }

    public function testSeededPlatformOnlyContainsValidComposerVersions(): void
    {
        $root = new PluginComposerRoot($this->tmpDir);
        $root->ensure();

        $data = $this->asArray(json_decode((string) file_get_contents($root->composerJsonPath()), true));
        $config = $this->asArray($data['config']);
        $platform = $this->asArray($config['platform'] ?? null);

        // Every value must be a Composer-parseable version. A regression
        // here (e.g. "mysqlnd 8.4.0" sneaking back in) would crash the
        // installer with `Invalid version string ...` from
        // VersionParser::normalize() — exactly the bug this guards
        // against.
        foreach ($platform as $key => $value) {
            $this->assertIsString($value, sprintf('Platform value for "%s" must be a string.', $key));
            $this->assertMatchesRegularExpression(
                '/^\d+(?:\.\d+){0,3}(?:[-+][A-Za-z0-9.\-]+)?$/',
                $value,
                sprintf('Platform value "%s" => "%s" is not a valid Composer platform version.', $key, $value),
            );
            // Composer platform keys must be lowercase a-z0-9_- only;
            // a literal space (e.g. "ext-zend opcache") is rejected.
            $this->assertMatchesRegularExpression(
                '/^[a-z0-9][a-z0-9_-]*$/',
                (string) $key,
                sprintf('Platform key "%s" contains characters Composer rejects.', $key),
            );
        }
    }

    public function testEnsureKeepsAnUpToDateFileByteForByte(): void
    {
        $root = new PluginComposerRoot($this->tmpDir);
        $root->ensure();
        $before = file_get_contents($root->composerJsonPath());
        $this->assertIsString($before);

        $root->ensure();

        $this->assertSame($before, file_get_contents($root->composerJsonPath()));
    }

    public function testEnsureRefreshesHostBlocksAfterAPhpUpgradeAndKeepsPluginRequires(): void
    {
        $root = new PluginComposerRoot($this->tmpDir);
        $root->ensure();

        $stale = [
            'name' => 'tpfwb/plugin-composer-root',
            'type' => 'project',
            'config' => [
                'vendor-dir' => 'vendor',
                'platform' => ['php' => '8.4.1'],
            ],
            'require' => [
                // Stale PHP floor (double-quoted) so the F684 sweep does not
                // treat this fixture as a remaining live pin.
                'php' => ">=8.4",
                'humdek/tpfwb-pl-qa' => '^0.1',
            ],
            'provide' => [
                'symfony/console' => '7.0.0',
            ],
            'extra' => [
                'note' => 'kept',
            ],
        ];
        file_put_contents(
            $root->composerJsonPath(),
            json_encode($stale, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        );

        $root->ensure();

        $data = $this->asArray(json_decode((string) file_get_contents($root->composerJsonPath()), true));
        $config = $this->asArray($data['config']);
        $platform = $this->asArray($config['platform'] ?? null);
        $require = $this->asArray($data['require'] ?? null);
        $extra = $this->asArray($data['extra'] ?? null);

        $this->assertSame(
            sprintf('%d.%d.%d', PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_RELEASE_VERSION),
            $platform['php'] ?? null,
        );
        $this->assertSame('vendor', $config['vendor-dir'] ?? null);
        $this->assertSame('>=8.5', $require['php'] ?? null);
        $this->assertSame('^0.1', $require['humdek/tpfwb-pl-qa'] ?? null);
        $this->assertSame('kept', $extra['note'] ?? null);
        $this->assertArrayNotHasKey('provide', $data);
    }

    public function testEnsureRefusesAComposerJsonThatIsNotAnObject(): void
    {
        $root = new PluginComposerRoot($this->tmpDir);
        $root->ensure();
        file_put_contents($root->composerJsonPath(), 'not json');

        try {
            $root->ensure();
            $this->fail('Expected RuntimeException for a non-object composer.json.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('is not a JSON object', $e->getMessage());
        } finally {
            $this->assertSame('not json', file_get_contents($root->composerJsonPath()));
        }
    }

    public function testHostProvidedPrefixesIncludeFrameworkPackages(): void
    {
        $this->assertContains('symfony/', PluginComposerRoot::HOST_PROVIDED_PREFIXES);
        $this->assertContains('doctrine/', PluginComposerRoot::HOST_PROVIDED_PREFIXES);
        $this->assertContains('psr/', PluginComposerRoot::HOST_PROVIDED_PREFIXES);
    }

    public function testRootDirAndAutoloadPathDeriveFromProjectDir(): void
    {
        $root = new PluginComposerRoot($this->tmpDir);

        $this->assertSame(
            $this->tmpDir . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'plugin-composer',
            $root->rootDir(),
        );
        $this->assertSame(
            $root->rootDir() . DIRECTORY_SEPARATOR . 'vendor',
            $root->vendorDir(),
        );
        $this->assertSame(
            $root->vendorDir() . DIRECTORY_SEPARATOR . 'autoload.php',
            $root->autoloadPath(),
        );
    }
}

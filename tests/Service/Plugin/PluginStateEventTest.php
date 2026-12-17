<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Plugin;

use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Lifecycle\PluginEnabler;
use App\Service\Cache\Core\CacheService;
use App\Service\Sync\RealtimeEventNames;
use App\Tests\Support\MercureTestRecorder;
use App\Tests\Support\Plugin\QaPlatformPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\Mercure\Update;

/**
 * Enabling a plugin publishes one `plugin-state` update with `change` `enabled` (P6-A6, D318).
 *
 * `PluginEnabler::enable` writes `config/tpfwb_plugin_bundles.php` and `tpfwb.plugins.lock.json`;
 * tearDown restores those files so the working tree is unchanged.
 */
final class PluginStateEventTest extends QaKernelTestCase
{
    /** @var array<string, string|false> path => original contents, or false when the file was missing */
    private array $fileSnapshots = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fileSnapshots = [];
        foreach ($this->touchedPaths() as $path) {
            $this->fileSnapshots[$path] = is_file($path) ? (string) file_get_contents($path) : false;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->fileSnapshots as $path => $contents) {
            if ($contents === false) {
                if (is_file($path)) {
                    @unlink($path);
                }
                continue;
            }
            file_put_contents($path, $contents);
        }
        QaPlatformPluginFixture::forgetCaches(
            $this->service(CacheService::class),
            $this->service(PluginCacheInvalidator::class),
        );
        parent::tearDown();
    }

    public function testEnablePublishesPluginState(): void
    {
        QaPlatformPluginFixture::install(
            $this->em,
            $this->service(PluginCatalogueSynchronizer::class),
            $this->service(PluginCacheInvalidator::class),
            false,
        );

        $hub = $this->service(MercureTestRecorder::class);
        $hub->reset();

        $this->service(PluginEnabler::class)->enable(QaPlatformPluginFixture::PLUGIN_ID);

        $stateUpdates = [];
        foreach ($hub->getUpdates() as $update) {
            self::assertInstanceOf(Update::class, $update);
            if ($update->getType() === RealtimeEventNames::PLUGIN_STATE) {
                $stateUpdates[] = $update;
            }
        }

        self::assertCount(1, $stateUpdates, 'Enable publishes one plugin-state update.');
        $payload = json_decode($stateUpdates[0]->getData(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(QaPlatformPluginFixture::PLUGIN_ID, $payload['pluginId'] ?? null);
        self::assertSame('enabled', $payload['change'] ?? null);
        self::assertTrue($payload['enabled'] ?? false);
    }

    /**
     * @return list<string>
     */
    private function touchedPaths(): array
    {
        $root = self::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($root);

        return [
            $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'tpfwb_plugin_bundles.php',
            $root . DIRECTORY_SEPARATOR . 'tpfwb.plugins.lock.json',
            $root . DIRECTORY_SEPARATOR . 'tpfwb.plugins.lock.json.bak',
            $root . DIRECTORY_SEPARATOR . 'tpfwb.plugins.lock.json.tmp',
        ];
    }
}

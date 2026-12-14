<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Plugin\Plugin;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Event\Lifecycle\PluginDisabledEvent;
use App\Plugin\Event\Lifecycle\PluginEnabledEvent;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Service\Cache\Core\CacheService;
use App\Service\Mercure\MercureTopicResolver;
use App\Service\Sync\ChangeNotifier;
use App\Service\Sync\SyncTag;
use App\Service\Text\SystemTextService;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * P3-A2: the cached public texts follow the plugins and the overrides. Enabling or disabling a plugin adds or removes
 * its texts from `GET /texts/{audience}` and an override write changes the answer; each sends the `texts` tag to the
 * public topic.
 */
final class SystemTextNoticeTest extends QaKernelTestCase
{
    private const ENGLISH = 2;
    private const PLUGIN_KEY = QaItemPluginFixture::PLUGIN_ID . '.banner.close';

    private SystemTextService $texts;
    private ChangeNotifier $notifier;
    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->texts = $this->service(SystemTextService::class);
        $this->notifier = $this->service(ChangeNotifier::class);

        $this->plugin = QaItemPluginFixture::install($this->em, $this->service(PluginCatalogueSynchronizer::class), $this->service(PluginCacheInvalidator::class));
        $manifest = QaItemPluginFixture::manifestData();
        $manifest['pluginApiVersion'] = '0.6.0';
        $manifest['texts'] = [['key' => 'banner.close', 'default' => 'Close the QA banner', 'format' => 'text', 'audience' => 'web']];
        $this->plugin->setManifestJson($manifest);
        $this->em->flush();
        $this->service(PluginCacheInvalidator::class)->invalidatePluginSurfaceCaches();
        $this->forgetTexts();
    }

    protected function tearDown(): void
    {
        QaItemPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        $this->forgetTexts();
        parent::tearDown();
    }

    public function testEnablingAPluginServesItsTextsAndSendsTheNotice(): void
    {
        $this->setPluginEnabled(false);
        self::assertArrayNotHasKey(self::PLUGIN_KEY, $this->webTexts(), 'A disabled plugin has no texts.');

        $this->setPluginEnabled(true);
        $this->notifier->reset();
        $this->service(EventDispatcherInterface::class)->dispatch(new PluginEnabledEvent($this->plugin, null));

        self::assertSame('Close the QA banner', $this->webTexts()[self::PLUGIN_KEY] ?? null, 'The cached texts were cleared.');
        $this->assertTextsNoticeSent();
    }

    public function testDisablingAPluginRemovesItsTextsAndSendsTheNotice(): void
    {
        self::assertArrayHasKey(self::PLUGIN_KEY, $this->webTexts());

        $this->setPluginEnabled(false);
        $this->notifier->reset();
        $this->service(EventDispatcherInterface::class)->dispatch(new PluginDisabledEvent($this->plugin, null));

        self::assertArrayNotHasKey(self::PLUGIN_KEY, $this->webTexts(), 'The cached texts were cleared.');
        $this->assertTextsNoticeSent();
    }

    public function testAnOverrideWriteSendsTheNotice(): void
    {
        self::assertSame('Close the QA banner', $this->webTexts()[self::PLUGIN_KEY] ?? null);
        $this->notifier->reset();

        $this->texts->writeEntries([['key' => self::PLUGIN_KEY, 'language_id' => self::ENGLISH, 'content' => 'Close']]);

        self::assertSame('Close', $this->webTexts()[self::PLUGIN_KEY]);
        $this->assertTextsNoticeSent();
    }

    /** @return array<string, string> */
    private function webTexts(): array
    {
        return $this->texts->publicTexts('web', self::ENGLISH)['texts'];
    }

    /** What the plugin orchestrator does around the event: the row's state and the plugin caches, not the texts. */
    private function setPluginEnabled(bool $enabled): void
    {
        $this->plugin->setEnabled($enabled);
        $this->em->flush();
        $this->service(PluginCacheInvalidator::class)->invalidatePluginSurfaceCaches();
    }

    private function assertTextsNoticeSent(): void
    {
        $public = $this->service(MercureTopicResolver::class)->syncPublicTopic();
        self::assertSame([$public => [SyncTag::TEXTS]], $this->notifier->pending());
    }

    private function forgetTexts(): void
    {
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
    }
}

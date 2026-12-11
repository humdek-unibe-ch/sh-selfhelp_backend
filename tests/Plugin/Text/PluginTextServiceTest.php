<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Text;

use App\Entity\Plugin\Plugin;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Event\Lifecycle\PluginPurgedEvent;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Text\PluginTextServiceInterface;
use App\Service\Cache\Core\CacheService;
use App\Service\Text\TextStore;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * P3-A6: a plugin keeps the texts of its items through {@see PluginTextServiceInterface} (owner `res:<type>`), and a
 * purge of the plugin removes them. The QA items plugin registers the type `qa_item`.
 */
final class PluginTextServiceTest extends QaKernelTestCase
{
    private const GERMAN = 1;
    private const ENGLISH = 2;
    private const ITEM = 5;
    private const OWNER = TextStore::OWNER_RESOURCE_PREFIX . QaItemPluginFixture::TYPE_CODE;

    private PluginTextServiceInterface $pluginTexts;
    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plugin = QaItemPluginFixture::install($this->em, $this->service(PluginCatalogueSynchronizer::class), $this->service(PluginCacheInvalidator::class));
        $pluginTexts = self::getContainer()->get('test.plugin_texts');
        self::assertInstanceOf(PluginTextServiceInterface::class, $pluginTexts);
        $this->pluginTexts = $pluginTexts;
    }

    protected function tearDown(): void
    {
        QaItemPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        parent::tearDown();
    }

    public function testAWrittenTextIsReadInItsLanguage(): void
    {
        $this->pluginTexts->write(QaItemPluginFixture::TYPE_CODE, self::ITEM, 'title', self::GERMAN, 'Hallo');
        $this->pluginTexts->write(QaItemPluginFixture::TYPE_CODE, self::ITEM, 'title', self::ENGLISH, 'Hello');

        self::assertSame(['title' => 'Hallo'], $this->pluginTexts->read(QaItemPluginFixture::TYPE_CODE, self::ITEM, self::GERMAN));
        self::assertSame(['title' => 'Hello'], $this->pluginTexts->read(QaItemPluginFixture::TYPE_CODE, self::ITEM, self::ENGLISH));
        self::assertSame(
            [self::ITEM => ['title' => [self::GERMAN => 'Hallo', self::ENGLISH => 'Hello']]],
            $this->service(TextStore::class)->all(self::OWNER, [self::ITEM]),
        );
    }

    public function testWritingNullDeletesTheText(): void
    {
        $this->pluginTexts->write(QaItemPluginFixture::TYPE_CODE, self::ITEM, 'title', self::GERMAN, 'Hallo');
        $this->pluginTexts->write(QaItemPluginFixture::TYPE_CODE, self::ITEM, 'title', self::GERMAN, null);

        self::assertSame([], $this->service(TextStore::class)->all(self::OWNER, [self::ITEM]));
        self::assertSame([], $this->pluginTexts->read(QaItemPluginFixture::TYPE_CODE, self::ITEM, self::GERMAN));
    }

    public function testATypeNoEnabledPluginRegistersIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->pluginTexts->write('qa_unknown_type', self::ITEM, 'title', self::GERMAN, 'Hallo');
    }

    public function testAPurgeRemovesTheTextsOfThePluginsItems(): void
    {
        $this->pluginTexts->write(QaItemPluginFixture::TYPE_CODE, self::ITEM, 'title', self::GERMAN, 'Hallo');
        $this->pluginTexts->write(QaItemPluginFixture::TYPE_CODE, self::ITEM + 1, 'title', self::ENGLISH, 'Hello');

        $this->service(EventDispatcherInterface::class)->dispatch(new PluginPurgedEvent($this->plugin, null));

        self::assertSame([], $this->service(TextStore::class)->ownerIdsOf(self::OWNER), 'No text of res:qa_item is left.');
    }
}

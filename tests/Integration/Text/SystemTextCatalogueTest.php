<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Plugin\Registry\PluginRegistryService;
use App\Service\Cache\Core\CacheService;
use App\Service\Text\SystemTextCatalogue;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The system text catalogue (P3 step 3): the four core files load, and a broken file stops with a message that names
 * the file and the key.
 */
#[Group('text-store')]
final class SystemTextCatalogueTest extends QaKernelTestCase
{
    private ?string $dir = null;

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function testCoreFilesLoad(): void
    {
        $entries = $this->service(SystemTextCatalogue::class)->entries();

        self::assertArrayHasKey('mail.confirm.subject', $entries);
        self::assertSame('Bitte bestätigen Sie Ihr Konto', $entries['mail.confirm.subject']->defaults['de-CH']);
        self::assertSame(['system.special.activation_link'], $entries['mail.confirm.body']->requiredPlaceholders);
        foreach ($entries as $key => $entry) {
            if ($entry->pluginId === null) {
                self::assertMatchesRegularExpression(SystemTextCatalogue::KEY_PATTERN, $key);
                self::assertNotSame('', $entry->defaults['en-GB']);
            }
        }
    }

    public function testDuplicateKeyRefused(): void
    {
        $this->expectBroken(<<<'YAML'
            texts:
              - { key: server.qa.twice, format: text, audience: server, defaults: { en-GB: One } }
              - { key: server.qa.twice, format: text, audience: server, defaults: { en-GB: Two } }
            YAML, 'server.qa.twice');
    }

    public function testWrongAreaRefused(): void
    {
        $this->expectBroken(<<<'YAML'
            texts:
              - { key: web.qa.elsewhere, format: text, audience: server, defaults: { en-GB: Text } }
            YAML, 'web.qa.elsewhere');
    }

    public function testMissingEnglishRefused(): void
    {
        $this->expectBroken(<<<'YAML'
            texts:
              - { key: server.qa.no_english, format: text, audience: server, defaults: { de-CH: Nur Deutsch } }
            YAML, 'server.qa.no_english');
    }

    public function testRequiredPlaceholderNotDeclaredRefused(): void
    {
        $this->expectBroken(<<<'YAML'
            texts:
              - { key: server.qa.link, format: text, audience: server, placeholders: [], required_placeholders: [system.special.reset_link], defaults: { en-GB: Text } }
            YAML, 'server.qa.link');
    }

    private function expectBroken(string $yaml, string $key): void
    {
        $this->dir = sys_get_temp_dir() . '/qa_system_texts_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/server.yaml', $yaml);
        $catalogue = new SystemTextCatalogue($this->dir, $this->service(PluginRegistryService::class), $this->service(CacheService::class));

        try {
            $catalogue->entries();
            self::fail('A broken catalogue must not load.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('server.yaml', $e->getMessage());
            self::assertStringContainsString('"' . $key . '"', $e->getMessage());
        }
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Manifest;

use App\Plugin\Manifest\PluginManifestValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The manifest keys of plugin API 0.6.0: `texts` and `settings[].translatable`. A translatable setting is a string
 * with an audience and an English default, never a secret or an environment override; both keys need
 * `pluginApiVersion` 0.6.0. Runs on the real validator and the canonical schema, DB-free.
 */
final class PluginManifestValidatorTextsTest extends TestCase
{
    private PluginManifestValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new PluginManifestValidator(
            \dirname(__DIR__, 3) . '/docs/plugins/plugin-manifest.schema.json'
        );
    }

    public function testValidManifestWithTextsAndATranslatableSetting(): void
    {
        self::assertSame([], $this->validator->validate($this->manifest()));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedSettings(): iterable
    {
        yield 'secret' => [['secret' => true], 'Setting "welcome_title" is translatable and cannot be a secret.'];
        yield 'number type' => [['type' => 'number', 'default' => 3], 'Setting "welcome_title" is translatable and must have type "string".'];
        yield 'envOverride' => [['envOverride' => 'QA_WELCOME_TITLE'], 'Setting "welcome_title" is translatable and cannot have an envOverride.'];
        yield 'no audience' => [['audience' => null], 'Setting "welcome_title" is translatable and needs an audience.'];
        yield 'no default' => [['default' => null], 'Setting "welcome_title" is translatable and needs a default (the English text).'];
    }

    /**
     * @param array<string, mixed> $change keys of the translatable setting to set; null removes the key
     */
    #[DataProvider('refusedSettings')]
    public function testTranslatableSettingRefused(array $change, string $error): void
    {
        $manifest = $this->manifest();
        $settings = $manifest['settings'];
        self::assertIsArray($settings);
        $setting = $settings[0];
        self::assertIsArray($setting);
        foreach ($change as $key => $value) {
            if ($value === null) {
                unset($setting[$key]);
            } else {
                $setting[$key] = $value;
            }
        }
        $manifest['settings'] = [$setting];

        self::assertSame([$error], $this->validator->validate($manifest));
    }

    public function testTextsBelowApiVersion060Refused(): void
    {
        $manifest = $this->manifest('0.5.0');
        unset($manifest['settings']);

        self::assertSame(
            ['[texts] needs pluginApiVersion 0.6.0 or newer (the manifest declares 0.5.0).'],
            $this->validator->validate($manifest),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(string $apiVersion = '0.6.0'): array
    {
        return [
            'id' => 'qa-texts-probe',
            'name' => 'QA Texts Probe',
            'version' => '1.0.0',
            'pluginApiVersion' => $apiVersion,
            'compatibility' => ['selfhelp' => '>=0.1.0'],
            'security' => ['trustLevel' => 'untrusted', 'capabilities' => []],
            'texts' => [
                ['key' => 'greeting', 'default' => 'Hello {{name}}', 'format' => 'text', 'audience' => 'web', 'placeholders' => ['name'], 'required_placeholders' => ['name']],
                ['key' => 'mail.subject', 'default' => 'Your survey', 'format' => 'text', 'audience' => 'mail', 'group' => 'mail'],
            ],
            'settings' => [
                ['key' => 'welcome_title', 'label' => 'Welcome title', 'type' => 'string', 'translatable' => true, 'audience' => 'web', 'default' => 'Welcome'],
            ],
        ];
    }
}

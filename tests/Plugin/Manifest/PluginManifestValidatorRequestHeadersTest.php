<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Manifest;

use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Manifest\PluginManifestValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `security.requestHeaders` (plugin API 0.4.0): the headers a plugin lets through CORS. Only plugin headers of the
 * form `X-...`, never a core or forwarding header, and only for a plugin that targets 0.4.0. Real validator and
 * canonical schema, DB-free.
 */
final class PluginManifestValidatorRequestHeadersTest extends TestCase
{
    private PluginManifestValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new PluginManifestValidator(\dirname(__DIR__, 3) . '/docs/plugins/plugin-manifest.schema.json');
    }

    public function testAPluginHeaderIsAcceptedAndReadBack(): void
    {
        $manifest = $this->manifest(['X-SurveyJs-Guest-Key', 'X-SurveyJs-Claim-Token']);

        self::assertSame([], $this->validator->validate($manifest));
        self::assertSame(['X-SurveyJs-Guest-Key', 'X-SurveyJs-Claim-Token'], (new PluginManifest($manifest))->getRequestHeaders());
    }

    public function testAnOlderPluginApiCannotDeclareIt(): void
    {
        $errors = $this->validator->validate($this->manifest(['X-SurveyJs-Guest-Key'], '0.3.0'));

        self::assertSame(['[security.requestHeaders] needs pluginApiVersion 0.4.0 or newer (the manifest declares 0.3.0).'], $errors);
    }

    /** @return iterable<string, array{string}> */
    public static function reservedHeaders(): iterable
    {
        yield 'a core header' => ['X-Client-Type'];
        yield 'a core header in another case' => ['x-page-version'];
        yield 'the api key header' => ['X-Api-Key'];
        yield 'a forwarding header' => ['X-Forwarded-For'];
        yield 'the real address header' => ['X-Real-IP'];
        yield 'the method override' => ['X-HTTP-Method-Override'];
    }

    #[DataProvider('reservedHeaders')]
    public function testACoreOrForwardingHeaderIsRefused(string $header): void
    {
        $errors = $this->validator->validate($this->manifest([$header]));

        self::assertSame([sprintf('[security.requestHeaders] "%s" is a core or forwarding header; a plugin cannot declare it.', $header)], $errors);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedHeaders(): iterable
    {
        yield 'no X- prefix' => ['Authorization'];
        yield 'a space' => ['X-Guest Key'];
        yield 'a wildcard' => ['X-*'];
    }

    #[DataProvider('malformedHeaders')]
    public function testAHeaderOfAnotherFormIsRefusedByTheSchema(string $header): void
    {
        self::assertNotSame([], $this->validator->validate($this->manifest([$header])));
    }

    /**
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    private function manifest(array $headers, string $apiVersion = '0.4.0'): array
    {
        return [
            'id' => 'qa-headers-probe',
            'name' => 'QA Headers Probe',
            'version' => '1.0.0',
            'pluginApiVersion' => $apiVersion,
            'compatibility' => ['selfhelp' => '>=0.1.0'],
            'security' => ['trustLevel' => 'untrusted', 'capabilities' => [], 'requestHeaders' => $headers],
        ];
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Plugin;

use App\Entity\Plugin\Plugin;
use App\Plugin\Registry\PluginRegistryService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Plugin API 0.4.0: the request headers an enabled plugin declares (`security.requestHeaders`) pass the CORS
 * preflight, so a cross-origin client (the mobile app in a browser) can send a plugin secret as a header instead of
 * in the URL. A disabled plugin's headers do not, and the core headers stay allowed.
 */
#[Group('security')]
final class PluginCorsRequestHeadersTest extends QaWebTestCase
{
    private const ORIGIN = 'http://localhost:8081';
    private const HEADER = 'X-Qa-Probe-Secret';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->assertQaBaselineLoaded($em);
    }

    public function testAnEnabledPluginsDeclaredHeaderPassesThePreflight(): void
    {
        $this->plugin(enabled: true);

        $response = $this->preflight('x-qa-probe-secret,x-client-type');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::ORIGIN, $response->headers->get('Access-Control-Allow-Origin'));
        $allowed = strtolower((string) $response->headers->get('Access-Control-Allow-Headers'));
        self::assertStringContainsString('x-qa-probe-secret', $allowed);
        self::assertStringContainsString('x-client-type', $allowed, 'The configured core headers stay allowed.');
    }

    public function testADisabledPluginsHeaderIsRefused(): void
    {
        $this->plugin(enabled: false);

        $response = $this->preflight('x-qa-probe-secret');

        self::assertSame(400, $response->getStatusCode());
        self::assertStringNotContainsString('x-qa-probe-secret', strtolower((string) $response->headers->get('Access-Control-Allow-Headers')));
    }

    private function plugin(bool $enabled): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $plugin = new Plugin('qa-cors-probe', 'QA CORS probe', '1.0.0', '0.4.0', new \DateTimeImmutable('now'));
        $plugin->setEnabled($enabled);
        $plugin->setManifestJson([
            'id' => 'qa-cors-probe',
            'name' => 'QA CORS probe',
            'version' => '1.0.0',
            'pluginApiVersion' => '0.4.0',
            'security' => ['trustLevel' => 'untrusted', 'capabilities' => [], 'requestHeaders' => [self::HEADER]],
        ]);
        $em->persist($plugin);
        $em->flush();
        $registry = self::getContainer()->get(PluginRegistryService::class);
        self::assertInstanceOf(PluginRegistryService::class, $registry);
        $registry->invalidate();
    }

    private function preflight(string $headers): \Symfony\Component\HttpFoundation\Response
    {
        $this->client->request('OPTIONS', '/cms-api/v1/languages', server: [
            'HTTP_ORIGIN' => self::ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => $headers,
        ]);

        return $this->client->getResponse();
    }
}

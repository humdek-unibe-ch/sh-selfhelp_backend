<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Service\Cache\Core\CacheService;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\System\MobileAppTextService;
use App\Service\Text\TextStore;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('security')]
final class ClientVersionControllerTest extends QaWebTestCase
{
    use InteractsWithCmsDefaultLanguage;

    private const VERSION_ENDPOINT = '/cms-api/v1/client-version';
    private const ADMIN_PAGES = '/cms-api/v1/admin/pages';
    private const LANGUAGES = '/cms-api/v1/languages';
    private const MOBILE = ['HTTP_X_CLIENT_TYPE' => 'mobile'];
    private const ORIGIN = 'http://localhost:8081';
    /** The system texts the fallback test overrides. */
    private const OVERRIDDEN = ['mobile.update_required.title', 'mobile.update_required.text', 'mobile.update_available.text'];

    public function testRefusalComesBeforeAuthenticationAndPermissionsOnPublicAndGuardedRoutes(): void
    {
        $user = $this->loginAsQaUser();
        $this->assertEnvelope401($this->jsonRequest('GET', self::ADMIN_PAGES));
        $this->assertEnvelope403($this->jsonRequest('GET', self::ADMIN_PAGES, token: $user));

        $this->assertUpdateRequired(self::ADMIN_PAGES);
        $this->assertUpdateRequired(self::ADMIN_PAGES, $user);
        $this->assertUpdateRequired(self::LANGUAGES);
        $this->assertUpdateRequired('/cms-api/v1/qa-unmatched-client-route');
        $this->assertUpdateRequired(self::VERSION_ENDPOINT);
    }

    public function testRefusalComesBeforeMaintenance(): void
    {
        $dir = self::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($dir);
        $lock = $dir . '/var/maintenance_mode.lock';
        $backup = is_file($lock) ? (string) file_get_contents($lock) : null;
        try {
            file_put_contents($lock, "{\"message\":\"qa\",\"since\":\"2027-03-01T00:00:00+00:00\",\"updated_by\":\"qa\"}\n");
            $this->assertEnvelopeError($this->jsonRequest('GET', self::ADMIN_PAGES, token: $this->loginAsQaAdmin()), 503);
            $this->assertUpdateRequired(self::ADMIN_PAGES);
            $this->assertUpdateRequired(self::LANGUAGES);
        } finally {
            if ($backup === null) {
                if (is_file($lock)) {
                    unlink($lock);
                }
            } else {
                file_put_contents($lock, $backup);
            }
        }
    }

    public function testHealthAndCorsPreflightRemainReachableWithoutAVersion(): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/health', extraHeaders: self::MOBILE));

        $this->client->request('OPTIONS', self::LANGUAGES, server: [
            'HTTP_ORIGIN' => self::ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-client-type,x-client-version',
        ] + self::MOBILE);
        $headers = $this->client->getResponse()->headers;
        self::assertTrue($this->client->getResponse()->isSuccessful());
        self::assertSame(self::ORIGIN, $headers->get('Access-Control-Allow-Origin'));
        self::assertStringContainsString('x-client-version', strtolower((string) $headers->get('Access-Control-Allow-Headers')));
    }

    public function testRecommendedReleaseIsExposedToCorsClientsWithSupportedOlderVersions(): void
    {
        $this->withEnvironment('TPFWB_MOBILE_APP_RECOMMENDED_VERSION', '0.4.0', function (): void {
            foreach (['0.3.0' => 'available', '0.4.0' => null] as $version => $hint) {
                $envelope = $this->jsonRequest('GET', self::VERSION_ENDPOINT, extraHeaders: self::MOBILE + [
                    'HTTP_X_CLIENT_VERSION' => $version,
                    'HTTP_ORIGIN' => self::ORIGIN,
                ]);
                self::assertSame('0.4.0', $this->assertEnvelopeSuccess($envelope)['recommended_version']);
                $headers = $this->client->getResponse()->headers;
                self::assertSame($hint, $headers->get('X-Client-Update'));
                self::assertStringContainsString('x-client-update', strtolower((string) $headers->get('Access-Control-Expose-Headers')));
            }

            foreach ([[], ['HTTP_X_CLIENT_TYPE' => 'web']] as $headers) {
                $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::LANGUAGES, extraHeaders: $headers + [
                    'HTTP_X_CLIENT_VERSION' => '0.1.0',
                ]));
                self::assertNull($this->client->getResponse()->headers->get('X-Client-Update'));
            }
        });
    }

    public function testConfiguredMinimumAppliesToIncomingRequests(): void
    {
        $this->withEnvironment('TPFWB_MOBILE_APP_MINIMUM_VERSION', '0.4.0', function (): void {
            $data = $this->assertUpdateRequired(self::LANGUAGES, version: '0.3.5');
            self::assertSame('0.4.0', $data['minimum_version']);
            self::assertSame('0.4.0', $data['recommended_version']);
        });
    }

    public function testRouteIsPublicAcrossThePermissionMatrixAndMatchesItsSchema(): void
    {
        $db = $this->service(EntityManagerInterface::class)->getConnection();
        self::assertSame(1, self::coerceInt($db->fetchOne(
            "SELECT COUNT(*) FROM api_routes ar WHERE ar.route_name = 'client_version_get' AND ar.version = 'v1'
             AND ar.is_public = 1 AND NOT EXISTS (SELECT 1 FROM rel_api_routes_permissions arp WHERE arp.id_api_routes = ar.id)",
        )));

        foreach ([null, $this->loginAsQaUser(), $this->loginAsQaEditor(), $this->loginAsQaAdmin()] as $token) {
            $envelope = $this->jsonRequest('GET', self::VERSION_ENDPOINT, token: $token);
            $this->assertEnvelopeSuccess($envelope);
            self::assertSame($token !== null, $envelope['logged_in']);
            $this->assertResponseSchema();
            $this->assertTextsShape(self::asArray($envelope['data']));
        }
    }

    protected function tearDown(): void
    {
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    /**
     * The texts are the system texts `mobile.*`: an override in the requested language, else the default language's
     * override, else the shipped English text. Markup an override holds is dropped (the app draws plain text).
     */
    public function testReadsSystemTextsAndFallsBackFromGermanToDefaultThenShipped(): void
    {
        $db = $this->service(EntityManagerInterface::class)->getConnection();
        $german = self::coerceInt($db->fetchOne("SELECT id FROM languages WHERE locale = 'de-CH'"));
        $english = self::coerceInt($db->fetchOne("SELECT id FROM languages WHERE locale = 'en-GB'"));
        $store = $this->service(TextStore::class);
        $path = self::VERSION_ENDPOINT . '?language_id=' . $german;
        $this->writeCmsDefaultLanguage($english);

        $this->writeOverrides($store, $english, ['qa Default title', 'qa Default required', 'qa Default available']);
        $this->writeOverrides($store, $german, ['qa Aktualisierung nötig', 'qa Bitte aktualisieren.', '<p>qa Neue App &amp; Funktionen verfügbar.</p>']);

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $path));
        $texts = $this->assertTextsShape($data);
        self::assertSame('qa Aktualisierung nötig', $texts['update_required_title']);
        self::assertSame('qa Bitte aktualisieren.', $texts['update_required_text']);
        self::assertSame('qa Neue App & Funktionen verfügbar.', $texts['update_available_text']);
        $blocked = $this->assertUpdateRequired(self::LANGUAGES . '?language_id=' . $german);
        self::assertSame($data, $blocked);

        $this->deleteOverrides($store, $german);
        $texts = $this->assertTextsShape($this->assertEnvelopeSuccess($this->jsonRequest('GET', $path)));
        self::assertSame('qa Default title', $texts['update_required_title']);
        self::assertSame('qa Default required', $texts['update_required_text']);
        self::assertSame('qa Default available', $texts['update_available_text']);

        $this->deleteOverrides($store, $english);
        $texts = $this->assertTextsShape($this->assertEnvelopeSuccess($this->jsonRequest('GET', $path)));
        self::assertSame('Update required', $texts['update_required_title']);
        self::assertSame('Please update the app to continue.', $texts['update_required_text']);
        self::assertSame('A new version of the app is available.', $texts['update_available_text']);
    }

    /** @param list<string> $contents the three texts of {@see self::OVERRIDDEN}, in that order */
    private function writeOverrides(TextStore $store, int $languageId, array $contents): void
    {
        foreach (self::OVERRIDDEN as $index => $key) {
            $store->write(TextStore::OWNER_SYSTEM, 0, $key, $languageId, $contents[$index]);
        }
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
    }

    private function deleteOverrides(TextStore $store, int $languageId): void
    {
        foreach (self::OVERRIDDEN as $key) {
            $store->delete(TextStore::OWNER_SYSTEM, 0, $key, $languageId);
        }
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_TEXTS)->invalidateCategory();
    }

    /** @return array<string, mixed> */
    private function assertUpdateRequired(string $path, ?string $token = null, ?string $version = null): array
    {
        $headers = $version === null ? self::MOBILE : self::MOBILE + ['HTTP_X_CLIENT_VERSION' => $version];
        $envelope = $this->jsonRequest('GET', $path, token: $token, extraHeaders: $headers);
        self::assertSame(Response::HTTP_UPGRADE_REQUIRED, $this->client->getResponse()->getStatusCode());
        $this->assertEnvelopeError($envelope, Response::HTTP_UPGRADE_REQUIRED);
        self::assertSame('client_update_required', $envelope['error']);
        self::assertFalse($envelope['logged_in']);
        $this->assertResponseSchema();
        $data = self::asArray($envelope['data']);
        $this->assertTextsShape($data);

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    private function assertTextsShape(array $data): array
    {
        self::assertArrayHasKey('texts', $data);
        $texts = self::asArray($data['texts']);
        $shaped = [];
        foreach (array_keys(MobileAppTextService::WIRE_KEYS) as $key) {
            self::assertArrayHasKey($key, $texts);
            self::assertIsString($texts[$key]);
            $shaped[$key] = $texts[$key];
        }
        self::assertSame(array_keys(MobileAppTextService::WIRE_KEYS), array_keys($shaped));

        return $shaped;
    }

    private function assertResponseSchema(): void
    {
        $content = json_decode((string) $this->client->getResponse()->getContent(), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($content);
        $validator = $this->service(JsonSchemaValidationService::class);
        self::assertSame([], $validator->validate($content, 'responses/frontend/client_version'));
    }

    private function withEnvironment(string $name, string $value, callable $test): void
    {
        $envBefore = $_ENV[$name] ?? null;
        $serverBefore = $_SERVER[$name] ?? null;
        $_ENV[$name] = $_SERVER[$name] = $value;

        try {
            $test();
        } finally {
            if ($envBefore === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $envBefore;
            }
            if ($serverBefore === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $serverBefore;
            }
        }
    }
}

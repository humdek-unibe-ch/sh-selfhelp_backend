<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Language;
use App\Service\Cache\Core\CacheService;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\System\MobileAppTextDefaults;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('security')]
final class ClientVersionControllerTest extends QaWebTestCase
{
    private const VERSION_ENDPOINT = '/cms-api/v1/client-version';
    private const ADMIN_PAGES = '/cms-api/v1/admin/pages';
    private const LANGUAGES = '/cms-api/v1/languages';
    private const MOBILE = ['HTTP_X_CLIENT_TYPE' => 'mobile'];
    private const ORIGIN = 'http://localhost:8081';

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
        $this->withEnvironment('SELFHELP_MAINTENANCE_MODE', 'true', function (): void {
            $this->assertEnvelopeError($this->jsonRequest('GET', self::ADMIN_PAGES, token: $this->loginAsQaAdmin()), 503);
            $this->assertUpdateRequired(self::ADMIN_PAGES);
            $this->assertUpdateRequired(self::LANGUAGES);
        });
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
        $this->withEnvironment('SELFHELP_MOBILE_APP_RECOMMENDED_VERSION', '0.3.0', function (): void {
            foreach (['0.2.0' => 'available', '0.3.0' => null] as $version => $hint) {
                $envelope = $this->jsonRequest('GET', self::VERSION_ENDPOINT, extraHeaders: self::MOBILE + [
                    'HTTP_X_CLIENT_VERSION' => $version,
                    'HTTP_ORIGIN' => self::ORIGIN,
                ]);
                self::assertSame('0.3.0', $this->assertEnvelopeSuccess($envelope)['recommended_version']);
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
        $this->withEnvironment('SELFHELP_MOBILE_APP_MINIMUM_VERSION', '0.3.0', function (): void {
            $data = $this->assertUpdateRequired(self::LANGUAGES, version: '0.2.5');
            self::assertSame('0.3.0', $data['minimum_version']);
            self::assertSame('0.3.0', $data['recommended_version']);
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

    public function testReadsLiveTranslationsAndFallsBackFromGermanToDefaultThenCode(): void
    {
        $db = $this->service(EntityManagerInterface::class)->getConnection();
        $pageId = self::coerceInt($db->fetchOne("SELECT id FROM pages WHERE keyword = 'sh-mobile-config'"));
        $german = self::coerceInt($db->fetchOne("SELECT id FROM languages WHERE locale = 'de-CH'"));
        $english = self::coerceInt($db->fetchOne("SELECT id FROM languages WHERE locale = 'en-GB'"));
        $preferencesPageId = self::coerceInt($db->fetchOne("SELECT id FROM pages WHERE keyword = 'sh-cms-preferences'"));
        $defaultField = self::coerceInt($db->fetchOne("SELECT id FROM fields WHERE name = 'default_language_id'"));
        $titleField = self::coerceInt($db->fetchOne("SELECT id FROM fields WHERE name = 'mobile_update_required_title'"));
        $requiredField = self::coerceInt($db->fetchOne("SELECT id FROM fields WHERE name = 'mobile_update_required_text'"));
        $availableField = self::coerceInt($db->fetchOne("SELECT id FROM fields WHERE name = 'mobile_update_available_text'"));
        $admin = $this->loginAsQaAdmin();
        $path = self::VERSION_ENDPOINT . '?language_id=' . $german;

        try {
            $this->writePage($preferencesPageId, $admin, [
                ['fieldId' => $defaultField, 'languageId' => Language::INDEPENDENT_ID, 'content' => (string) $english],
            ]);
            $this->writePage($pageId, $admin, [
                ['fieldId' => $titleField, 'languageId' => $english, 'content' => 'qa Default title'],
                ['fieldId' => $requiredField, 'languageId' => $english, 'content' => 'qa Default required'],
                ['fieldId' => $availableField, 'languageId' => $english, 'content' => 'qa Default available'],
                ['fieldId' => $titleField, 'languageId' => $german, 'content' => 'qa Aktualisierung nötig'],
                ['fieldId' => $requiredField, 'languageId' => $german, 'content' => 'qa Bitte aktualisieren.'],
                ['fieldId' => $availableField, 'languageId' => $german, 'content' => '<p>qa Neue App &amp; Funktionen verfügbar.</p>'],
            ]);

            $entries = $this->assertEnvelopeSuccess($this->jsonRequest(
                'GET',
                '/cms-api/v1/admin/translations/entries?kind=page&status=all&q=sh-mobile-config&language_id=' . $german,
                token: $admin,
            ));
            $translationIds = array_map(static fn (mixed $entry): mixed => self::jsonGet($entry, 'unit_id'), self::asList($entries['entries']));
            foreach (MobileAppTextDefaults::fieldNames() as $fieldName) {
                self::assertContains('page:' . $pageId . ':field:' . $fieldName, $translationIds);
            }
            $preferencesEntries = $this->assertEnvelopeSuccess($this->jsonRequest(
                'GET',
                '/cms-api/v1/admin/translations/entries?kind=page&status=all&q=sh-cms-preferences&language_id=' . $german,
                token: $admin,
            ));
            $preferencesIds = array_map(static fn (mixed $entry): mixed => self::jsonGet($entry, 'unit_id'), self::asList($preferencesEntries['entries']));
            self::assertNotContains('page:' . $preferencesPageId . ':field:app_update_required_text', $preferencesIds);
            self::assertNotContains('page:' . $preferencesPageId . ':field:app_update_available_text', $preferencesIds);

            $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', $path));
            $texts = $this->assertTextsShape($data);
            self::assertSame('qa Aktualisierung nötig', $texts['update_required_title']);
            self::assertSame('qa Bitte aktualisieren.', $texts['update_required_text']);
            self::assertSame('qa Neue App & Funktionen verfügbar.', $texts['update_available_text']);
            $blocked = $this->assertUpdateRequired(self::LANGUAGES . '?language_id=' . $german);
            self::assertSame($data, $blocked);

            $this->writePage($pageId, $admin, [
                ['fieldId' => $titleField, 'languageId' => $german, 'content' => ''],
                ['fieldId' => $requiredField, 'languageId' => $german, 'content' => ''],
                ['fieldId' => $availableField, 'languageId' => $german, 'content' => ''],
            ]);
            $texts = $this->assertTextsShape($this->assertEnvelopeSuccess($this->jsonRequest('GET', $path)));
            self::assertSame('qa Default title', $texts['update_required_title']);
            self::assertSame('qa Default required', $texts['update_required_text']);
            self::assertSame('qa Default available', $texts['update_available_text']);

            $this->writePage($pageId, $admin, [
                ['fieldId' => $titleField, 'languageId' => $english, 'content' => ''],
                ['fieldId' => $requiredField, 'languageId' => $english, 'content' => ''],
                ['fieldId' => $availableField, 'languageId' => $english, 'content' => ''],
            ]);
            $texts = $this->assertTextsShape($this->assertEnvelopeSuccess($this->jsonRequest('GET', $path)));
            self::assertSame(MobileAppTextDefaults::TEXTS['update_required_title'], $texts['update_required_title']);
            self::assertSame(MobileAppTextDefaults::TEXTS['update_required_text'], $texts['update_required_text']);
            self::assertSame(MobileAppTextDefaults::TEXTS['update_available_text'], $texts['update_available_text']);
        } finally {
            // The transaction rolls back the fixture writes. Clear the non-transactional cache as well.
            $this->service(CacheService::class)->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
            $this->service(CacheService::class)->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $preferencesPageId);
        }
    }

    /** @param list<array{fieldId: int, languageId: int, content: string}> $fields */
    private function writePage(int $pageId, string $token, array $fields): void
    {
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::ADMIN_PAGES . '/' . $pageId, [
            'pageData' => new \stdClass(),
            'fields' => $fields,
        ], $token));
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
        foreach (array_keys(MobileAppTextDefaults::TEXTS) as $key) {
            self::assertArrayHasKey($key, $texts);
            self::assertIsString($texts[$key]);
            $shaped[$key] = $texts[$key];
        }
        self::assertSame(array_keys(MobileAppTextDefaults::TEXTS), array_keys($shaped));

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

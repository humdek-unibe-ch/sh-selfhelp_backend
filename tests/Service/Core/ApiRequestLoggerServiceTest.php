<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\Entity\ApiRequestLog;
use App\EventListener\ApiRequestLoggerService;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Behavioural coverage for {@see ApiRequestLoggerService} — specifically the
 * security-critical redaction (plan Phase 7: "sensitive request logging
 * redaction"). Asserted through the public {@see ApiRequestLoggerService::logRequest()}
 * entrypoint (never the private sanitisers) and the persisted {@see ApiRequestLog}.
 */
#[Group('security')]
final class ApiRequestLoggerServiceTest extends QaKernelTestCase
{
    private ApiRequestLoggerService $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = $this->service(ApiRequestLoggerService::class);
    }

    public function testSensitiveBodyFieldsAreMaskedInTheLog(): void
    {
        $request = $this->jsonRequestWithSecrets();
        $response = new JsonResponse(['ok' => true]);

        $hash = $this->logger->startRequest($request);
        $log = $this->logger->logRequest($request, $response, $hash);

        self::assertInstanceOf(ApiRequestLog::class, $log);

        $params = json_decode((string) $log->getRequestParams(), true);
        self::assertIsArray($params);
        self::assertArrayHasKey('json', $params);
        $json = $this->asArray($params['json']);

        self::assertSame('qa-logger@selfhelp.test', $json['email'], 'Non-sensitive fields are preserved.');
        self::assertSame('********', $json['password'], 'Password must be masked.');
        self::assertSame('********', $json['token'], 'Token must be masked.');
        self::assertSame('********', $json['api_key'], 'API key must be masked.');
    }

    public function testRefreshTokensAndPasswordChangesAreMaskedInTheLog(): void
    {
        $request = Request::create('/cms-api/v1/auth/refresh-token', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'refresh_token' => 'qa-secret-refresh',
            'current_password' => 'qa-secret-old',
            'new_password' => 'qa-secret-new',
        ]));

        $log = $this->logger->logRequest($request, new JsonResponse(['ok' => true]), $this->logger->startRequest($request));

        $params = (string) $log->getRequestParams();
        self::assertStringNotContainsString('qa-secret', $params, 'Token and password values must never be logged.');
        self::assertStringContainsString('refresh_token', $params, 'Masked keys stay visible for debugging.');
    }

    public function testTokensInTheResponseAreMaskedInTheLog(): void
    {
        $request = $this->jsonRequestWithSecrets();
        $response = new JsonResponse(['status' => 200, 'data' => [
            'access_token' => 'qa-secret-access',
            'refresh_token' => 'qa-secret-refresh',
            'user' => ['email' => 'qa-logger@selfhelp.test'],
        ]]);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        $body = (string) $log->getResponseData();
        self::assertStringNotContainsString('qa-secret', $body, 'Issued tokens must never be logged.');
        self::assertStringContainsString('qa-logger@selfhelp.test', $body, 'The rest of the response is kept.');
    }

    public function testSensitiveHeadersAreStrippedFromTheLog(): void
    {
        $request = $this->jsonRequestWithSecrets();
        $response = new JsonResponse(['ok' => true]);

        $hash = $this->logger->startRequest($request);
        $log = $this->logger->logRequest($request, $response, $hash);

        $headers = strtolower((string) $log->getRequestHeaders());

        self::assertStringNotContainsString('authorization', $headers, 'Authorization header must never be logged.');
        self::assertStringNotContainsString('x-api-key', $headers, 'X-Api-Key header must never be logged.');
        // The raw bearer secret value must never leak via any field.
        self::assertStringNotContainsString('super-secret-bearer', $headers);
    }

    /**
     * A plugin's guest secrets (the SurveyJS guest key and claim token) are never logged, whether they come as
     * headers (web, the app), as query parameters (the app's browser shell) or in the response.
     */
    public function testGuestKeysAndClaimTokensAreMaskedInHeadersQueryAndResponse(): void
    {
        $request = Request::create(
            '/cms-api/v1/plugins/qa-plugin/published/SV_1/progress',
            'GET',
            ['page_id' => '494', 'guest_key' => 'qa-secret-guest-query', 'claim_token' => 'qa-secret-claim-query'],
            [],
            [],
            ['HTTP_X_SURVEYJS_GUEST_KEY' => 'qa-secret-guest-header', 'HTTP_X_SURVEYJS_CLAIM_TOKEN' => 'qa-secret-claim-header'],
        );
        $response = new JsonResponse(['data' => ['state' => ['guestKey' => 'qa-secret-guest-issued', 'claimKey' => 'qa-claim-name']]]);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        $logged = (string) $log->getRequestHeaders() . (string) $log->getRequestParams() . (string) $log->getResponseData();
        self::assertStringNotContainsString('qa-secret', $logged, 'Guest keys and claim tokens must never be logged.');
        self::assertStringContainsString('x-surveyjs-guest-key', strtolower($logged), 'Masked header names stay visible for debugging.');
        self::assertStringContainsString('494', (string) $log->getRequestParams(), 'Other query parameters are kept.');
        self::assertStringContainsString('qa-claim-name', (string) $log->getResponseData(), 'A name that is no secret is kept.');
    }

    public function testLogRecordsTheResponseStatusAndMethod(): void
    {
        $request = $this->jsonRequestWithSecrets();
        $response = new JsonResponse(['ok' => true], 201);

        $hash = $this->logger->startRequest($request);
        $log = $this->logger->logRequest($request, $response, $hash);

        self::assertSame(201, $log->getStatusCode());
        self::assertSame('POST', $log->getMethod());
        self::assertNotEmpty((string) $log->getResponseData(), 'Response body must be captured.');
    }

    /**
     * A file download (here a zip) is stored as a short description, never as its bytes: a strict MySQL refuses
     * invalid UTF-8 in the text column, and the failed write turned every binary export into a 500 in CI (F432).
     */
    public function testABinaryDownloadIsLoggedAsADescriptionNotAsItsBytes(): void
    {
        $request = Request::create('/cms-api/v1/admin/data/export', 'POST');
        $bytes = "PK" . random_bytes(64) . "ÿþ";
        $response = new Response($bytes, 200, ['Content-Type' => 'application/zip']);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        self::assertSame(sprintf('[binary application/zip, %d bytes]', strlen($bytes)), $log->getResponseData());
        $this->em->clear();
        $stored = $this->em->find(ApiRequestLog::class, $log->getId());
        self::assertInstanceOf(ApiRequestLog::class, $stored, 'the log row is written');
    }

    /** A long text body is cut on a character boundary, so what is stored stays valid UTF-8. */
    public function testALongBodyIsTruncatedOnACharacterBoundary(): void
    {
        $request = Request::create('/cms-api/v1/pages', 'GET');
        $response = new Response(str_repeat('a', 9999) . str_repeat('ü', 10), 200, ['Content-Type' => 'text/plain']);

        $log = $this->logger->logRequest($request, $response, $this->logger->startRequest($request));

        $stored = (string) $log->getResponseData();
        self::assertTrue(mb_check_encoding($stored, 'UTF-8'), 'the truncated body is valid UTF-8');
        self::assertStringEndsWith('... [truncated]', $stored);
    }

    private function jsonRequestWithSecrets(): Request
    {
        return Request::create(
            '/cms-api/v1/auth/login',
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer super-secret-bearer',
                'HTTP_X_API_KEY' => 'super-secret-key',
            ],
            (string) json_encode([
                'email' => 'qa-logger@selfhelp.test',
                'password' => 'qa-secret-pass',
                'token' => 'qa-secret-token',
                'api_key' => 'qa-secret-apikey',
            ]),
        );
    }
}

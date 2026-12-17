<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Tests\Support;

use App\DataFixtures\Test\QaBaselineFixture;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base class for HTTP/controller tests. Provides:
 *   - real JWT login as the seeded QA personas (no hardcoded credentials);
 *   - JSON request helpers;
 *   - response-envelope assertions (status + shape, plan §13);
 *   - a fail-fast QA-baseline check in setUp (plan §10 / §32).
 *
 * Replaces the old BaseControllerTest pattern that hardcoded a developer's
 * personal email/password.
 */
abstract class QaWebTestCase extends WebTestCase
{
    use CreatesPageVersionAwareClient;
    use InteractsWithQaBaseline;
    use NarrowsJson;

    protected KernelBrowser $client;

    /** @var array<string, string> email => access token, cached per test. */
    private array $tokenCache = [];

    protected function setUp(): void
    {
        $this->client = static::createPageVersionAwareClient();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertQaBaselineLoaded($em);

        // The page edit lock (C9) lives in a cache pool that the DAMA rollback does not
        // reach: start every test with no lease.
        $leases = self::getContainer()->get('cache.page_edit_lock');
        if ($leases instanceof CacheItemPoolInterface) {
            $leases->clear();
        }
    }

    // -- Login helpers ------------------------------------------------------

    protected function loginAs(string $email, string $password = QaBaselineFixture::QA_PASSWORD): string
    {
        if (isset($this->tokenCache[$email])) {
            return $this->tokenCache[$email];
        }

        $this->client->request(
            'POST',
            '/cms-api/v1/auth/login',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR)
        );

        $response = $this->client->getResponse();
        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
            sprintf('Login failed for %s: %s', $email, (string) $response->getContent())
        );

        $data = $this->decode($response);
        $payload = $data['data'] ?? null;
        self::assertIsArray($payload, 'Login response missing data');
        self::assertArrayHasKey('access_token', $payload, 'Login response missing data.access_token');
        $accessToken = $payload['access_token'];
        self::assertIsString($accessToken, 'access_token must be a string');

        return $this->tokenCache[$email] = $accessToken;
    }

    protected function loginAsQaAdmin(): string
    {
        return $this->loginAs(QaBaselineFixture::QA_ADMIN_EMAIL);
    }

    protected function loginAsQaEditor(): string
    {
        return $this->loginAs(QaBaselineFixture::QA_EDITOR_EMAIL);
    }

    protected function loginAsQaUser(): string
    {
        return $this->loginAs(QaBaselineFixture::QA_USER_EMAIL);
    }

    protected function loginAsQaGuest(): string
    {
        return $this->loginAs(QaBaselineFixture::QA_GUEST_EMAIL);
    }

    // -- Container helpers --------------------------------------------------

    /**
     * Fetch a public service from the test container with a precise type.
     *
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    protected function service(string $id): object
    {
        /** @var T $service */
        $service = self::getContainer()->get($id);

        return $service;
    }

    // -- Request helpers ----------------------------------------------------

    /**
     * @param array<string, string> $extra additional server headers
     * @return array<string, string>
     */
    protected function authHeaders(string $token, array $extra = []): array
    {
        return [
            'HTTP_Authorization' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/json',
        ] + $extra;
    }

    /**
     * Extra header key that tells the client not to add `X-Page-Version` (for tests of
     * the missing-header answer); see {@see PageVersionAwareBrowser}.
     */
    protected const NO_PAGE_VERSION = PageVersionAwareBrowser::NO_PAGE_VERSION;

    /**
     * Perform a JSON request and return the decoded envelope.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, string> $extraHeaders
     * @return array<string, mixed>
     */
    protected function jsonRequest(
        string $method,
        string $uri,
        ?array $body = null,
        ?string $token = null,
        array $extraHeaders = [],
    ): array {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($token !== null) {
            $headers['HTTP_Authorization'] = 'Bearer ' . $token;
        }
        $headers = array_merge($headers, $extraHeaders);

        $this->client->request(
            $method,
            $uri,
            [],
            [],
            $headers,
            $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : null
        );

        return $this->decode($this->client->getResponse());
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(Response $response): array
    {
        $content = (string) $response->getContent();
        $decoded = json_decode($content, true);
        self::assertIsArray($decoded, 'Response body was not a JSON object: ' . $content);

        // Rebuild with string keys so the type is a precise array<string, mixed>
        // (json_decode of a JSON object always yields string keys at runtime).
        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    // -- Envelope assertions (plan §13) -------------------------------------

    /**
     * Assert the standard success envelope and return its `data` payload.
     *
     * @param array<string, mixed> $envelope
     * @return array<string, mixed>
     */
    protected function assertEnvelopeSuccess(array $envelope, int $expectedStatus = Response::HTTP_OK): array
    {
        self::assertArrayHasKey('status', $envelope, 'Envelope missing "status"');
        self::assertSame(
            $expectedStatus,
            $envelope['status'],
            'Unexpected envelope status. Envelope: ' . json_encode(
                ['status' => $envelope['status'] ?? null, 'message' => $envelope['message'] ?? null, 'error' => $envelope['error'] ?? null],
            ),
        );
        self::assertArrayHasKey('error', $envelope, 'Envelope missing "error"');
        self::assertNull($envelope['error'], 'Success envelope must have null error');
        self::assertArrayHasKey('logged_in', $envelope, 'Envelope missing "logged_in"');
        self::assertArrayHasKey('meta', $envelope, 'Envelope missing "meta"');
        self::assertArrayHasKey('data', $envelope, 'Envelope missing "data"');

        $payload = $envelope['data'];
        if (!is_array($payload)) {
            return [];
        }

        $result = [];
        foreach ($payload as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $envelope
     */
    protected function assertEnvelopeError(array $envelope, int $expectedStatus): void
    {
        self::assertArrayHasKey('status', $envelope, 'Envelope missing "status"');
        self::assertSame($expectedStatus, $envelope['status'], 'Unexpected error envelope status');
        self::assertArrayHasKey('error', $envelope, 'Error envelope missing "error"');
    }

    /** @param array<string, mixed> $e */
    protected function assertEnvelope400(array $e): void
    {
        $this->assertEnvelopeError($e, Response::HTTP_BAD_REQUEST);
    }

    /** @param array<string, mixed> $e */
    protected function assertEnvelope401(array $e): void
    {
        $this->assertEnvelopeError($e, Response::HTTP_UNAUTHORIZED);
    }

    /** @param array<string, mixed> $e */
    protected function assertEnvelope403(array $e): void
    {
        $this->assertEnvelopeError($e, Response::HTTP_FORBIDDEN);
    }

    /** @param array<string, mixed> $e */
    protected function assertEnvelope404(array $e): void
    {
        $this->assertEnvelopeError($e, Response::HTTP_NOT_FOUND);
    }

    /**
     * A public id of a person or a record, as a participant or visitor now sees it.
     */
    protected function publicRecordId(mixed $value, string $message = 'The answer names the record by its public id'): string
    {
        self::assertIsString($value, $message);
        self::assertTrue(\App\Service\Core\PublicId::isValid($value), $message);

        return $value;
    }

    /**
     * The stored integer of a record named by its public id.
     */
    protected function internalRecordId(string $publicId): int
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $id = $em->getConnection()->fetchOne('SELECT id FROM data_rows WHERE public_id = ?', [$publicId]);
        self::assertTrue(is_numeric($id), 'The public id names a stored record');

        return (int) $id;
    }

    /**
     * The public id of a stored record.
     */
    protected function publicIdOfRecord(int $id): string
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $publicId = $em->getConnection()->fetchOne('SELECT public_id FROM data_rows WHERE id = ?', [$id]);
        self::assertIsString($publicId);
        self::assertTrue(\App\Service\Core\PublicId::isValid($publicId), 'The stored record has a public id');

        return $publicId;
    }

    /**
     * A public id, whether the test holds the integer or already the public id.
     */
    protected function recordToken(int|string $id): string
    {
        if (is_string($id) && \App\Service\Core\PublicId::isValid($id)) {
            return $id;
        }
        if (is_string($id) && !is_numeric($id)) {
            return $id;
        }

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $publicId = $em->getConnection()->fetchOne('SELECT public_id FROM data_rows WHERE id = ?', [(int) $id]);
        if (is_string($publicId) && \App\Service\Core\PublicId::isValid($publicId)) {
            return $publicId;
        }

        // An unknown integer stays an integer so a public route can answer 404.
        return (string) (int) $id;
    }

    /**
     * The public id of a user.
     */
    protected function publicIdOfUser(\App\Entity\User $user): string
    {
        return $user->getPublicId();
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The Firebase side of a push notification: it signs a JWT with the app's service account, caches the OAuth
 * access token per `client_email` for its lifetime minus 60 seconds, and posts the message to FCM HTTP v1.
 */
class FirebaseMessagingClient extends BaseService
{
    /** @var array<string, array{token: string, expires_at: int}> */
    private array $accessTokens = [];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Send one message to one device token.
     *
     * @param array<string, mixed> $serviceAccount decoded Firebase service-account JSON
     * @param array<string, mixed> $data FCM data map (`url`, `job`)
     *
     * @return string `ok`, `unregistered`, or `error:<message>`
     */
    public function send(array $serviceAccount, string $token, string $title, string $body, array $data): string
    {
        $accessToken = $this->accessToken($serviceAccount);
        if ($accessToken === null) {
            return 'error:Failed to obtain Firebase access token';
        }

        $payload = [
            'message' => [
                'token' => $token,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => $this->stringData($data),
            ],
        ];

        $response = $this->postJson(
            sprintf('https://fcm.googleapis.com/v1/projects/%s/messages:send', $this->asString($serviceAccount['project_id'] ?? '')),
            $payload,
            [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json',
            ],
        );

        if ($response['status'] === 404 || $this->isUnregistered($response['body'])) {
            return 'unregistered';
        }
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return 'ok';
        }

        $message = $this->errorMessage($response['body']);

        return 'error:' . ($message !== '' ? $message : 'HTTP ' . $response['status']);
    }

    /**
     * @param array<string, mixed> $serviceAccount
     */
    private function accessToken(array $serviceAccount): ?string
    {
        $email = $this->asString($serviceAccount['client_email'] ?? '');
        $now = $this->clock->now()->getTimestamp();
        if ($email !== '' && isset($this->accessTokens[$email]) && $this->accessTokens[$email]['expires_at'] > $now) {
            return $this->accessTokens[$email]['token'];
        }

        $created = $this->createFirebaseAccessToken($serviceAccount);
        if ($created === null) {
            return null;
        }
        if ($email !== '') {
            $this->accessTokens[$email] = [
                'token' => $created['token'],
                'expires_at' => $now + max(0, $created['expires_in'] - 60),
            ];
        }

        return $created['token'];
    }

    /**
     * @param array<string, mixed> $serviceAccount
     *
     * @return array{token: string, expires_in: int}|null
     */
    private function createFirebaseAccessToken(array $serviceAccount): ?array
    {
        $now = $this->clock->now()->getTimestamp();
        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode((string) json_encode([
            'iss' => $serviceAccount['client_email'] ?? '',
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'exp' => $now + 3600,
            'iat' => $now,
        ]));

        $unsignedJwt = $header . '.' . $payload;
        $privateKey = openssl_pkey_get_private($this->asString($serviceAccount['private_key'] ?? ''));
        if ($privateKey === false) {
            $this->logger->error('Failed to load Firebase private key');

            return null;
        }

        $signature = '';
        if (!openssl_sign($unsignedJwt, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            $this->logger->error('Failed to sign Firebase JWT');

            return null;
        }

        $assertion = $unsignedJwt . '.' . $this->base64UrlEncode($this->asString($signature));
        $response = $this->postForm('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded) || !isset($decoded['access_token'])) {
            $this->logger->error('Failed to exchange Firebase JWT for access token');

            return null;
        }

        $expiresIn = isset($decoded['expires_in']) && is_numeric($decoded['expires_in']) ? (int) $decoded['expires_in'] : 3600;

        return [
            'token' => $this->asString($decoded['access_token']),
            'expires_in' => $expiresIn,
        ];
    }

    private function isUnregistered(string $body): bool
    {
        if (str_contains($body, 'UNREGISTERED')) {
            return true;
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return false;
        }
        $error = $decoded['error'] ?? null;
        if (!is_array($error)) {
            return false;
        }
        if (($error['status'] ?? null) === 'UNREGISTERED' || ($error['status'] ?? null) === 'NOT_FOUND') {
            return true;
        }
        $details = $error['details'] ?? null;
        if (!is_array($details)) {
            return false;
        }
        foreach ($details as $detail) {
            if (is_array($detail) && (($detail['errorCode'] ?? null) === 'UNREGISTERED')) {
                return true;
            }
        }

        return false;
    }

    private function errorMessage(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $message = $decoded['error']['message'] ?? null;
            if (is_string($message) && $message !== '') {
                return $message;
            }
        }

        return trim($body);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, string>
     */
    private function stringData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $out[(string) $key] = is_scalar($value) ? (string) $value : '';
        }

        return $out;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param array<string, string> $data
     *
     * @return array{status: int, body: string}
     */
    private function postForm(string $url, array $data): array
    {
        return $this->sendHttpRequest($url, http_build_query($data), [
            'Content-Type: application/x-www-form-urlencoded',
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $headers
     *
     * @return array{status: int, body: string}
     */
    public function postJson(string $url, array $payload, array $headers): array
    {
        return $this->sendHttpRequest($url, (string) json_encode($payload), $headers);
    }

    /**
     * @param list<string> $headers
     *
     * @return array{status: int, body: string}
     */
    private function sendHttpRequest(string $url, string $body, array $headers): array
    {
        $status = 0;
        $responseBody = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
            ]);
            $responseBody = (string) curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

            return ['status' => $status, 'body' => $responseBody];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'ignore_errors' => true,
                'timeout' => 30,
            ],
        ]);
        $responseBody = (string) @file_get_contents($url, false, $context);
        $responseHeaders = http_get_last_response_headers() ?? [];
        if (isset($responseHeaders[0]) && preg_match('/\s(\d{3})\s/', $responseHeaders[0], $matches)) {
            $status = (int) $matches[1];
        }

        return ['status' => $status, 'body' => $responseBody];
    }
}

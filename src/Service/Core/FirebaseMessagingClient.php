<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use Psr\Log\LoggerInterface;

/**
 * The Firebase side of a push notification: it reads the service account, signs the JWT and exchanges it for an OAuth
 * access token, and posts the message to the FCM HTTP v1 endpoint (curl, or a stream when curl is missing).
 */
class FirebaseMessagingClient extends BaseService
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     *   Decoded Firebase service-account config or `null` when invalid.
     */
    public function decodeFirebaseServiceAccount(string $firebaseConfig): ?array
    {
        $configString = is_file($firebaseConfig) ? (string) file_get_contents($firebaseConfig) : $firebaseConfig;
        $decoded = json_decode($configString, true);

        if (!is_array($decoded) || !isset($decoded['project_id'], $decoded['client_email'], $decoded['private_key'])) {
            $this->logger->error('Invalid Firebase configuration for notification job');
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $serviceAccount
     *   The decoded Firebase service-account config.
     *
     * @return string|null
     *   An OAuth access token for Firebase Messaging, or `null` on failure.
     */
    public function createFirebaseAccessToken(array $serviceAccount): ?string
    {
        $now = time();
        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode((string) json_encode([
            'iss' => $serviceAccount['client_email'],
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
            $this->logger->error('Failed to exchange Firebase JWT for access token', ['response' => $response['body']]);
            return null;
        }

        return $this->asString($decoded['access_token']);
    }

    /**
     * Encode binary data using base64url formatting required by JWT.
     *
     * @param string $value
     *   The raw value to encode.
     *
     * @return string
     *   The base64url-encoded representation.
     */
    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @param array<string, string> $data
     *   Form fields to send.
     * @return array{status: int, body: string}
     *   HTTP status and response body.
     */
    private function postForm(string $url, array $data): array
    {
        return $this->sendHttpRequest($url, http_build_query($data), [
            'Content-Type: application/x-www-form-urlencoded',
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     *   JSON payload to send.
     * @param list<string> $headers
     *   HTTP headers to include with the request.
     * @return array{status: int, body: string}
     *   HTTP status and response body.
     */
    public function postJson(string $url, array $payload, array $headers): array
    {
        return $this->sendHttpRequest($url, (string) json_encode($payload), $headers);
    }

    /**
     * @param list<string> $headers
     *   HTTP headers to include with the request.
     * @return array{status: int, body: string}
     *   HTTP status and response body.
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

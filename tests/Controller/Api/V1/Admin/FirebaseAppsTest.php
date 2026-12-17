<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Revision\Kind\FirebaseAppRevisionAdapter;
use App\Service\Revision\RevisionChangeRow;
use App\Service\Revision\RevisionJournal;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Firebase apps hide the key, encrypt it, refuse a bad key, drop firebase_config,
 * hint the key in history, refuse a duplicate app id, and keep the key out of the logs (P6-A2).
 */
final class FirebaseAppsTest extends QaWebTestCase
{
    use AssertsResponseSchema;

    private const API = '/cms-api/v1';
    private const APPS = '/cms-api/v1/admin/push/apps';
    private const FIXTURE = __DIR__ . '/../../../../fixtures/push/qa-service-account.json';

    public function testCreateHidesTheKey(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::APPS, $this->createBody('qa.app.a', 'QA app A'), $admin), Response::HTTP_CREATED);
        $this->assertLastResponseMatchesSchema('responses/admin/push/app');

        self::assertSame(
            ['id', 'app_id', 'label', 'project_id', 'key_hint', 'created_at', 'updated_at'],
            array_keys($created),
        );
        $encoded = (string) json_encode($created, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('service_account', $encoded);
        self::assertStringNotContainsString('private_key', $encoded);
        $this->assertNoKeyField($created);
    }

    public function testKeyIsEncrypted(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::APPS, $this->createBody('qa.app.enc', 'QA encrypted'), $admin), Response::HTTP_CREATED);
        $id = $this->coerceInt($created['id'] ?? null);
        $stored = $this->connection()->fetchOne('SELECT service_account FROM firebase_apps WHERE id = ?', [$id]);
        self::assertIsString($stored);
        self::assertStringStartsWith('enc:v1:', $stored);
    }

    public function testInvalidKeyIs400(): void
    {
        $admin = $this->loginAsQaAdmin();
        $envelope = $this->jsonRequest('POST', self::APPS, [
            'app_id' => 'qa.app.bad',
            'label' => 'QA bad',
            'service_account' => '{"project_id":"qa"}',
        ], $admin);
        $this->assertEnvelope400($envelope);
        self::assertSame('firebase_key_invalid', $envelope['error'] ?? null);
    }

    public function testPreferencesHaveNoFirebase(): void
    {
        $this->service(CmsPreferenceService::class)->invalidateCmsPreferencesCaches();
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)
            ->invalidateItem('cms_preferences');

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/admin/cms-preferences', null, $this->loginAsQaAdmin()));
        self::assertArrayNotHasKey('firebase_config', $data);
    }

    public function testHistoryHintsTheKey(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::APPS, $this->createBody('qa.app.hist', 'QA history'), $admin), Response::HTTP_CREATED);
        $id = $this->coerceInt($created['id'] ?? null);

        $rotated = $this->fixture();
        $rotated['private_key_id'] = 'rotated-key-id-hint9999';
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::APPS . '/' . $id, [
            'service_account' => (string) json_encode($rotated, JSON_THROW_ON_ERROR),
        ], $admin));

        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::APPS . '/' . $id . '/history', null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        $items = $history['items'] ?? null;
        self::assertIsArray($items);
        self::assertNotSame([], $items);
        $last = $items[0];
        self::assertIsArray($last);
        $version = $this->coerceInt($last['version'] ?? ($history['current_version'] ?? 0));
        $secret = null;
        foreach ($this->service(RevisionJournal::class)->changes(FirebaseAppRevisionAdapter::KIND, $id, $version) as $row) {
            if ($row->path === 'service_account') {
                $secret = $row;
                break;
            }
        }
        self::assertInstanceOf(RevisionChangeRow::class, $secret);
        self::assertSame('changed (…9999)', $secret->after);
        self::assertStringNotContainsString('BEGIN PRIVATE KEY', (string) json_encode($history, JSON_THROW_ON_ERROR));
    }

    public function testDuplicateAppIdIs409(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::APPS, $this->createBody('qa.app.dup', 'QA first'), $admin), Response::HTTP_CREATED);
        $envelope = $this->jsonRequest('POST', self::APPS, $this->createBody('qa.app.dup', 'QA second'), $admin);
        $this->assertEnvelopeError($envelope, Response::HTTP_CONFLICT);
        self::assertSame('name_taken', $envelope['error'] ?? null);
    }

    public function testKeyIsNotInTheLogs(): void
    {
        $admin = $this->loginAsQaAdmin();
        $body = $this->createBody('qa.app.logs', 'QA logs');
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::APPS, $body, $admin), Response::HTTP_CREATED);

        $invalid = $this->fixture();
        unset($invalid['project_id']);
        $this->assertEnvelope400($this->jsonRequest('POST', self::APPS, [
            'app_id' => 'qa.app.logs.bad',
            'label' => 'QA logs bad',
            'service_account' => (string) json_encode($invalid, JSON_THROW_ON_ERROR),
        ], $admin));

        $needle = '%' . $this->privateKeyBodyPrefix() . '%';
        $logs = $this->intOf($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM api_request_logs WHERE request_params LIKE ? OR response_data LIKE ? OR error_message LIKE ?',
            [$needle, $needle, $needle],
        ));
        $transactions = $this->intOf($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM transactions WHERE transaction_log LIKE ?',
            [$needle],
        ));
        self::assertSame(0, $logs);
        self::assertSame(0, $transactions);
    }

    /**
     * @return array{app_id: string, label: string, service_account: string}
     */
    private function createBody(string $appId, string $label): array
    {
        return [
            'app_id' => $appId,
            'label' => $label,
            'service_account' => $this->fixtureJson(),
        ];
    }

    private function fixtureJson(): string
    {
        $json = file_get_contents(self::FIXTURE);
        self::assertIsString($json);

        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $decoded = json_decode($this->fixtureJson(), true);
        self::assertIsArray($decoded);
        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    private function privateKeyBodyPrefix(): string
    {
        $pem = $this->fixture()['private_key'] ?? '';
        self::assertIsString($pem);
        $body = preg_replace('/-----BEGIN [A-Z ]+-----|-----END [A-Z ]+-----|\s+/', '', $pem);
        self::assertIsString($body);
        self::assertGreaterThanOrEqual(40, strlen($body));

        return substr($body, 0, 40);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertNoKeyField(array $payload): void
    {
        foreach ($payload as $key => $value) {
            self::assertNotSame('service_account', $key);
            self::assertNotSame('private_key', $key);
            if (is_array($value)) {
                $nested = [];
                foreach ($value as $nestedKey => $nestedValue) {
                    $nested[(string) $nestedKey] = $nestedValue;
                }
                $this->assertNoKeyField($nested);
            }
        }
    }

    private function connection(): Connection
    {
        return $this->service(EntityManagerInterface::class)->getConnection();
    }

    private function intOf(mixed $value): int
    {
        self::assertTrue(is_int($value) || (is_string($value) && ctype_digit($value)), 'Expected a count.');

        return (int) $value;
    }
}

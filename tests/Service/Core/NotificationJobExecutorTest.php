<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Service\Core\FirebaseMessagingClient;
use App\Service\Core\LookupService;
use App\Service\Core\NotificationJobExecutor;
use App\Service\Push\DeviceService;
use App\Service\Push\FirebaseAppService;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\QaKernelTestCase;

/**
 * Push jobs send to every device with that app's key; a device without a key is skipped;
 * UNREGISTERED removes the device (P6-A3). Firebase is a double: tests never call it.
 */
final class NotificationJobExecutorTest extends QaKernelTestCase
{
    private const FIXTURE = __DIR__ . '/../../fixtures/push/qa-service-account.json';

    /** @var list<array{project_id: string, token: string, data: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<string, string> token => result */
    private array $answers = [];

    public function testSendsToEveryDeviceWithItsAppsKey(): void
    {
        $user = $this->qaUser();
        $this->registerDevice($user, 'qa-token-android', 'android', 'qa.app.a');
        $this->registerDevice($user, 'qa-token-ios', 'ios', 'qa.app.b');
        $this->storeApp('qa.app.a', 'QA app A', $this->keyJson('qa-push-project'));
        $this->storeApp('qa.app.b', 'QA app B', $this->keyJson('qa-push-project-b'));

        $job = $this->notificationJob($user);
        $this->installDouble();
        $result = $this->service(NotificationJobExecutor::class)->execute($job, 'system');

        self::assertTrue($result->isDone());
        self::assertCount(2, $this->calls);
        $projects = [$this->calls[0]['project_id'], $this->calls[1]['project_id']];
        sort($projects);
        self::assertSame(['qa-push-project', 'qa-push-project-b'], $projects);
        self::assertSame($job->getPublicId(), $this->calls[0]['data']['job'] ?? null);
        self::assertSame($job->getPublicId(), $this->calls[1]['data']['job'] ?? null);
    }

    public function testDeviceWithoutKeyIsSkipped(): void
    {
        $user = $this->qaUser();
        $this->registerDevice($user, 'qa-token-android', 'android', 'qa.app.a');
        $this->registerDevice($user, 'qa-token-ios', 'ios', 'qa.app.b');
        $this->storeApp('qa.app.a', 'QA app A', $this->keyJson('qa-push-project'));

        $job = $this->notificationJob($user);
        $this->installDouble();
        $result = $this->service(NotificationJobExecutor::class)->execute($job, 'system');

        self::assertTrue($result->isDone());
        self::assertCount(1, $this->calls);
        self::assertSame('qa-push-project', $this->calls[0]['project_id']);
        $log = $this->lastTransactionLog((int) $job->getId());
        self::assertStringContainsString('no_key 1', $log);
    }

    public function testUnregisteredRemovesTheDevice(): void
    {
        $user = $this->qaUser();
        $this->registerDevice($user, 'qa-token-gone', 'android', 'qa.app.a');
        $this->storeApp('qa.app.a', 'QA app A', $this->keyJson('qa-push-project'));
        $this->answers['qa-token-gone'] = 'unregistered';

        $job = $this->notificationJob($user);
        $this->installDouble();
        $this->service(NotificationJobExecutor::class)->execute($job, 'system');

        self::assertSame(0, $this->intOf($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM devices WHERE token = ?', ['qa-token-gone'])));
    }

    private function installDouble(): void
    {
        $double = new class($this) extends FirebaseMessagingClient {
            public function __construct(private NotificationJobExecutorTest $test)
            {
            }

            public function send(array $serviceAccount, string $token, string $title, string $body, array $data): string
            {
                return $this->test->recordSend($serviceAccount, $token, $data);
            }
        };
        self::getContainer()->set(FirebaseMessagingClient::class, $double);
    }

    /**
     * @param array<string, mixed> $serviceAccount
     * @param array<string, mixed> $data
     */
    public function recordSend(array $serviceAccount, string $token, array $data): string
    {
        $this->calls[] = [
            'project_id' => is_string($serviceAccount['project_id'] ?? null) ? $serviceAccount['project_id'] : '',
            'token' => $token,
            'data' => $data,
        ];

        return $this->answers[$token] ?? 'ok';
    }

    private function notificationJob(User $user): \App\Entity\ScheduledJob
    {
        return $this->jobs()->create(
            LookupService::JOB_TYPES_NOTIFICATION,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $user,
            new \DateTime('now', new \DateTimeZone('UTC')),
            'qa_push_job',
            ['notification' => ['subject' => 'QA title', 'body' => 'QA body', 'url' => '/qa']],
        );
    }

    private function registerDevice(User $user, string $token, string $platform, string $appId): void
    {
        $this->service(DeviceService::class)->register((int) $user->getId(), $token, $platform, $appId, null, null, null);
    }

    private function storeApp(string $appId, string $label, string $json): void
    {
        $this->service(FirebaseAppService::class)->create($appId, $label, $json);
    }

    private function keyJson(string $projectId): string
    {
        $decoded = json_decode((string) file_get_contents(self::FIXTURE), true);
        self::assertIsArray($decoded);
        $decoded['project_id'] = $projectId;

        return (string) json_encode($decoded, JSON_THROW_ON_ERROR);
    }

    private function qaUser(): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function jobs(): ScheduledJobFactory
    {
        return new ScheduledJobFactory($this->em);
    }

    private function lastTransactionLog(int $jobId): string
    {
        $log = $this->em->getConnection()->fetchOne(
            'SELECT transaction_log FROM transactions WHERE table_name = ? AND id_table_name = ? ORDER BY id DESC',
            ['scheduled_jobs', $jobId],
        );
        self::assertIsString($log);

        return $log;
    }

    private function intOf(mixed $value): int
    {
        self::assertTrue(is_int($value) || (is_string($value) && ctype_digit($value)), 'Expected a count.');

        return (int) $value;
    }
}

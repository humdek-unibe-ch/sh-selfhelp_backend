<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\InteractsWithFormRecordPages;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Push opened, prompt on the record, timeline job_opened (P6-A4).
 */
#[Group('security')]
final class PushOpenedTest extends QaWebTestCase
{
    use InteractsWithFormLists;
    use InteractsWithFormRecordPages;

    private const OPENED = '/cms-api/v1/notifications/opened';
    private const FIELD = 'qa_field';

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        $this->setUpFormLists();
    }

    public function testRecipientOpens(): void
    {
        $user = $this->qaUser();
        $job = $this->sentNotification($user);
        $token = $this->loginAsQaUser();

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::OPENED, [
            'job' => $job->getPublicId(),
        ], $token));

        self::assertTrue($data['opened'] ?? false);
        self::assertNotNull($this->openedAt((int) $job->getId(), (int) $user->getId()));
    }

    public function testSecondOpenIsFalse(): void
    {
        $user = $this->qaUser();
        $job = $this->sentNotification($user);
        $token = $this->loginAsQaUser();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::OPENED, [
            'job' => $job->getPublicId(),
        ], $token));
        $first = $this->openedAt((int) $job->getId(), (int) $user->getId());

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::OPENED, [
            'job' => $job->getPublicId(),
        ], $token));

        self::assertFalse($data['opened'] ?? true);
        self::assertSame($first, $this->openedAt((int) $job->getId(), (int) $user->getId()));
    }

    public function testOtherUserIsFalse(): void
    {
        $user = $this->qaUser();
        $job = $this->sentNotification($user);
        $other = $this->users()->createUser('qa_push_opened_other@tpfwb.test', 'QA Push Opened Other');
        $token = $this->loginAs((string) $other->getEmail());

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::OPENED, [
            'job' => $job->getPublicId(),
        ], $token));

        self::assertFalse($data['opened'] ?? true);
        self::assertNull($this->openedAt((int) $job->getId(), (int) $user->getId()));
    }

    public function testSubmitWithPromptStoresTheRef(): void
    {
        $user = $this->qaUser();
        $job = $this->sentNotification($user);
        [$pageId, $sectionId] = $this->publishedForm('qa_push_opened_submit');
        $token = $this->loginAsQaUser();

        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/forms/submit', [
            'page_id' => $pageId,
            'section_id' => $sectionId,
            'form_data' => [self::FIELD => 'qa_prompt'],
            'prompt' => $job->getPublicId(),
        ], $token));
        $recordId = $this->internalRecordId($this->publicRecordId($created['record_id'] ?? null));

        self::assertSame('job:' . $job->getId(), $this->promptRef($recordId));
    }

    public function testUpdateWithoutPromptKeepsTheRef(): void
    {
        $user = $this->qaUser();
        $job = $this->sentNotification($user);
        [$pageId, $sectionId] = $this->publishedForm('qa_push_opened_update');
        $token = $this->loginAsQaUser();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/forms/submit', [
            'page_id' => $pageId,
            'section_id' => $sectionId,
            'form_data' => [self::FIELD => 'qa_prompt'],
            'prompt' => $job->getPublicId(),
        ], $token));
        $publicId = $this->publicRecordId($created['record_id'] ?? null);
        $recordId = $this->internalRecordId($publicId);
        $version = $this->intOf($this->connection()->fetchOne('SELECT version FROM data_rows WHERE id = ?', [$recordId]));

        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', '/cms-api/v1/forms/update', [
            'page_id' => $pageId,
            'section_id' => $sectionId,
            'form_data' => [self::FIELD => 'qa_prompt_edited'],
            'update_based_on' => ['record_id' => $publicId],
            'expected_version' => $version,
        ], $token));

        self::assertSame('job:' . $job->getId(), $this->promptRef($recordId));
    }

    public function testTimelineShowsOpened(): void
    {
        $user = $this->qaUser();
        $job = $this->sentNotification($user);
        $token = $this->loginAsQaUser();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::OPENED, [
            'job' => $job->getPublicId(),
        ], $token));

        $admin = $this->loginAsQaAdmin();
        $timeline = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            sprintf('/cms-api/v1/admin/users/%d/timeline?kinds=job_opened', $user->getId()),
            null,
            $admin,
        ));
        $kinds = [];
        $events = $timeline['events'] ?? [];
        self::assertIsArray($events);
        foreach ($events as $event) {
            if (is_array($event) && isset($event['kind']) && is_string($event['kind'])) {
                $kinds[] = $event['kind'];
            }
        }

        self::assertContains('job_opened', $kinds);
    }

    /** @return array{0: int, 1: int} */
    private function publishedForm(string $keyword): array
    {
        $admin = $this->loginAsQaAdmin();
        [$pageId, $sectionId] = $this->createFormRecordPage($admin, $keyword);
        $this->publishFormPage($admin, $pageId);

        return [$pageId, $sectionId];
    }

    private function sentNotification(User $user): ScheduledJob
    {
        $job = (new ScheduledJobFactory($this->em()))->create(
            LookupService::JOB_TYPES_NOTIFICATION,
            LookupService::SCHEDULED_JOBS_STATUS_DONE,
            $user,
            new \DateTime('now', new \DateTimeZone('UTC')),
            'qa_push_opened',
            ['notification' => ['subject' => 'QA title', 'body' => 'QA body', 'url' => '/qa']],
        );

        return $job;
    }

    private function qaUser(): User
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->em(),
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(ClockInterface::class),
        );
    }

    private function openedAt(int $jobId, int $userId): mixed
    {
        return $this->connection()->fetchOne(
            'SELECT opened_at FROM scheduled_job_recipients WHERE id_scheduled_jobs = ? AND id_users = ? AND channel = ?',
            [$jobId, $userId, 'notification'],
        );
    }

    private function promptRef(int $recordId): ?string
    {
        $ref = $this->connection()->fetchOne('SELECT prompt_ref FROM data_rows WHERE id = ?', [$recordId]);

        return is_string($ref) ? $ref : null;
    }

    private function em(): EntityManagerInterface
    {
        $em = $this->service(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->em()->getConnection();
    }

    private function intOf(mixed $value): int
    {
        self::assertTrue(is_int($value) || (is_string($value) && ctype_digit($value)), 'Expected an integer.');

        return (int) $value;
    }
}

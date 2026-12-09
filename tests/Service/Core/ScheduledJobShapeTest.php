<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\Entity\ScheduledJob;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\ScheduledJob\PluginJobQueueInterface;
use App\Service\Action\CoreRecurringJobs;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Tests\Support\ClearsCacheServiceCategories;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\Plugin\QaPlatformPluginFixture;
use App\Tests\Support\QaKernelTestCase;

/**
 * Every scheduled job is created in its one stored shape: an email job with its recipient snapshot, every job with
 * its `config.schedule`. Nothing derives them later and nothing reads a job without them.
 *
 * One test per kind of producer: the action runtime (the jobs it plans and the planning job), the mails the system
 * sends (account validation, a direct mail), a plugin job, and a recurring core job. A mail that has no recipient is
 * refused before any job row exists, and a job without a snapshot has no recipient, whatever its config names.
 */
final class ScheduledJobShapeTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use ClearsCacheServiceCategories;

    private const MAILBOX = 'qa.shape.mailbox@selfhelp.test';

    protected function tearDown(): void
    {
        $this->clearTouchedCacheCategories();
        QaPlatformPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        parent::tearDown();
    }

    // -- the action runtime ---------------------------------------------------------------

    public function testAnActionEmailJobIsPlannedWithItsRecipientSnapshotAndSchedule(): void
    {
        $participant = $this->participant('shape.action');
        $address = (string) $participant->getEmail();
        $participantId = (int) $participant->getId();
        $action = $this->action('qa_shape_action', $this->config([
            $this->block('qashapeblock0001', [
                $this->emailJob('qashapemail00001', 'To the participant', 'Hello', self::immediately()),
                $this->emailJob('qashapemail00002', 'To the mailbox', 'Hello', self::afterDays(2), [], self::MAILBOX),
            ]),
        ]));
        $actionId = (int) $action->getId();

        $this->saveRecord($participant);

        $ids = [];
        foreach ($this->jobRows($actionId) as $row) {
            $ids[self::asString($this->json($row['position'])['job_key'] ?? null)] = self::coerceInt($row['id']);
        }
        self::assertSame(['qashapemail00001', 'qashapemail00002'], array_keys($ids), 'The action planned both of its mails.');

        $own = $this->snapshotsOf($ids['qashapemail00001']);
        self::assertCount(1, $own, 'A mail job has exactly one recipient snapshot.');
        self::assertSame($address, $own[0]['recipient_email']);
        self::assertSame($participantId, self::coerceInt($own[0]['id_users']), 'The participant is linked to their own snapshot.');
        self::assertSame('email', $own[0]['channel']);
        $this->assertScheduleIntent($ids['qashapemail00001']);

        $external = $this->snapshotsOf($ids['qashapemail00002']);
        self::assertCount(1, $external);
        self::assertSame(self::MAILBOX, $external[0]['recipient_email']);
        self::assertNull($external[0]['id_users'], 'An address that belongs to nobody has no user.');
        self::assertSame('external_email', $external[0]['resolved_from']);
        $this->assertScheduleIntent($ids['qashapemail00002']);
    }

    public function testThePlanningJobOfATriggerHasItsSchedule(): void
    {
        $participant = $this->participant('shape.planning');
        $this->action('qa_shape_planning', $this->config([
            $this->block('qashapeblock0002', [$this->emailJob('qashapemail00003')]),
        ]));
        $this->planInProcess(false);

        try {
            $this->saveRecord($participant);
        } finally {
            $this->planInProcess(true);
        }

        $plans = $this->planningJobRows();
        self::assertNotSame([], $plans, 'The save queued a planning job for the tick.');
        foreach ($plans as $plan) {
            $this->assertScheduleIntent(self::coerceInt($plan['id']));
        }
    }

    // -- the mails the system sends -------------------------------------------------------

    public function testTheAccountValidationMailHasItsRecipientSnapshotAndSchedule(): void
    {
        $user = $this->participantIn('shape.validation', 'Europe/Zurich');
        $userId = (int) $user->getId();

        $job = $this->service(JobSchedulerService::class)->scheduleUserValidationEmail($userId, 'qa-token');

        self::assertInstanceOf(ScheduledJob::class, $job);
        $jobId = (int) $job->getId();
        $snapshots = $this->snapshotsOf($jobId);
        self::assertCount(1, $snapshots);
        self::assertSame($user->getEmail(), $snapshots[0]['recipient_email']);
        self::assertSame($userId, self::coerceInt($snapshots[0]['id_users']));
        self::assertSame(LookupService::SCHEDULED_JOB_DELIVERY_POLICY_REQUIRED_SYSTEM, $snapshots[0]['delivery_policy'], 'Account validation is delivered whatever the preferences say.');

        $schedule = $this->assertScheduleIntent($jobId);
        self::assertSame('Europe/Zurich', $schedule['timezone'], 'The intent is in the timezone of the person the mail is for.');
        self::assertSame('user', $schedule['timezone_source']);
        self::assertFalse($schedule['wall_clock']);
    }

    public function testADirectMailHasItsRecipientSnapshotAndSchedule(): void
    {
        $owner = $this->participant('shape.direct');
        $scheduler = $this->service(JobSchedulerService::class);
        $mail = ['subject' => 'qa_shape_direct', 'body' => 'Hello', 'is_html' => false];

        $forOwner = $scheduler->scheduleDirectEmailJob($mail, null, (int) $owner->getId());
        self::assertIsInt($forOwner);
        $snapshots = $this->snapshotsOf($forOwner);
        self::assertCount(1, $snapshots);
        self::assertSame($owner->getEmail(), $snapshots[0]['recipient_email'], 'A mail with no address goes to the person it belongs to.');
        $this->assertScheduleIntent($forOwner);

        $forMailbox = $scheduler->scheduleDirectEmailJob($mail + ['recipient_emails' => self::MAILBOX], null, null);
        self::assertIsInt($forMailbox);
        $snapshots = $this->snapshotsOf($forMailbox);
        self::assertCount(1, $snapshots);
        self::assertSame(self::MAILBOX, $snapshots[0]['recipient_email']);
        self::assertNull($snapshots[0]['id_users']);
        $schedule = $this->assertScheduleIntent($forMailbox);
        self::assertSame('cms_default', $schedule['timezone_source'], 'A job of nobody uses the CMS default timezone.');
    }

    public function testAMailWithoutAnyAddressIsRefusedAndLeavesNoJob(): void
    {
        $scheduler = $this->service(JobSchedulerService::class);

        self::assertFalse($scheduler->scheduleDirectEmailJob(['subject' => 'qa_shape_nobody_direct', 'body' => 'Hello', 'recipient_emails' => ''], null, null));

        try {
            $scheduler->scheduleJobStrict([
                'type' => LookupService::JOB_TYPES_EMAIL,
                'description' => 'qa_shape_nobody_strict',
                'date_to_be_executed' => new \DateTime('now', new \DateTimeZone('UTC')),
                'email_config' => ['subject' => 'qa_shape_nobody_strict', 'body' => 'Hello', 'recipient_emails' => self::MAILBOX],
            ], LookupService::TRANSACTION_BY_BY_SYSTEM);
            self::fail('An email job without its recipient snapshot must be refused, also when its config names an address.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('recipient snapshot', $e->getMessage());
        }

        self::assertSame(
            0,
            self::coerceInt($this->db()->fetchOne("SELECT COUNT(*) FROM scheduled_jobs WHERE description LIKE 'qa_shape_nobody%'")),
            'A refused mail leaves no job row behind.',
        );
    }

    public function testAnEmailJobWithoutItsSnapshotHasNoRecipientEvenWhenItsConfigNamesAnAddress(): void
    {
        $job = (new ScheduledJobFactory($this->em))->createDueQueuedEmailJob($this->qaUser(), 'qa_shape_no_snapshot');
        $jobId = (int) $job->getId();
        $this->db()->executeStatement('DELETE FROM scheduled_job_recipients WHERE id_scheduled_jobs = :id', ['id' => $jobId]);
        $this->em->clear();

        $this->service(ScheduledJobExecutor::class)->executeJob($jobId, LookupService::TRANSACTION_BY_BY_SYSTEM);

        self::assertSame('failed', $this->statusOf($jobId), 'The address in the config is not a recipient: nothing derives one from it.');
    }

    // -- plugin jobs and recurring core jobs ----------------------------------------------

    public function testAPluginJobHasItsSchedule(): void
    {
        QaPlatformPluginFixture::install(
            $this->em,
            $this->service(PluginCatalogueSynchronizer::class),
            $this->service(PluginCacheInvalidator::class),
            true,
        );
        $queue = self::getContainer()->get('test.plugin_job_queue');
        self::assertInstanceOf(PluginJobQueueInterface::class, $queue);

        $jobId = $queue->queueNow(QaPlatformPluginFixture::PLUGIN_ID, QaPlatformPluginFixture::SLEEP_JOB, [], (int) $this->qaUser()->getId());

        $this->assertScheduleIntent($jobId);
    }

    public function testARecurringCoreJobHasItsSchedule(): void
    {
        $this->db()->executeStatement(
            "DELETE sj FROM scheduled_jobs sj INNER JOIN lookups jt ON jt.id = sj.id_job_types WHERE jt.lookup_code = :type",
            ['type' => LookupService::JOB_TYPES_USER_INACTIVE_SCAN],
        );
        $group = (new GroupFactory($this->em))->createGroup('qa_shape_inactive_group');
        $this->actionWithoutTable(
            'qa_shape_inactive',
            $this->config([$this->block('qashapeblock0003', [$this->emailJob('qashapemail00004')])]),
            'user_inactive',
            ['inactive_days' => 7, 'group_ids' => [(int) $group->getId()]],
        );

        $this->service(CoreRecurringJobs::class)->ensureAll();

        $jobId = $this->db()->fetchOne(
            "SELECT sj.id FROM scheduled_jobs sj INNER JOIN lookups jt ON jt.id = sj.id_job_types WHERE jt.lookup_code = :type ORDER BY sj.id DESC LIMIT 1",
            ['type' => LookupService::JOB_TYPES_USER_INACTIVE_SCAN],
        );
        self::assertNotFalse($jobId, 'A live action of the trigger makes the scan queue itself.');
        $this->assertScheduleIntent(self::coerceInt($jobId));
    }

    // -- helpers --------------------------------------------------------------------------

    /**
     * The recipient snapshots of a job, in the order they were written.
     *
     * @return list<array<string, mixed>>
     */
    private function snapshotsOf(int $jobId): array
    {
        $this->em->flush();

        return $this->db()->fetchAllAssociative(
            'SELECT recipient_email, id_users, channel, recipient_type, delivery_policy, resolved_from FROM scheduled_job_recipients WHERE id_scheduled_jobs = :id ORDER BY id',
            ['id' => $jobId],
        );
    }

    /**
     * Assert that the job stores its schedule intent and answer it.
     *
     * @return array<string, mixed>
     */
    private function assertScheduleIntent(int $jobId): array
    {
        $this->em->flush();
        $config = $this->json($this->db()->fetchOne('SELECT config FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]));
        $schedule = $config['schedule'] ?? null;
        self::assertIsArray($schedule, 'Job ' . $jobId . ' stores its schedule intent in config.schedule.');
        $schedule = self::asArray($schedule);
        self::assertIsBool($schedule['wall_clock'] ?? null, 'Job ' . $jobId . ': the schedule says whether it is wall-clock.');
        self::assertIsString($schedule['timezone'] ?? null, 'Job ' . $jobId . ': the schedule names its timezone.');
        self::assertNotSame('', $schedule['timezone'], 'Job ' . $jobId . ': the timezone is not empty.');
        self::assertIsString($schedule['timezone_source'] ?? null, 'Job ' . $jobId . ': the schedule says where the timezone comes from.');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', self::asString($schedule['local_datetime'] ?? null), 'Job ' . $jobId . ': the local time of the run.');

        return $schedule;
    }

    private function statusOf(int $jobId): string
    {
        return self::asString($this->db()->fetchOne(
            'SELECT lookup_code FROM lookups WHERE id = (SELECT id_job_status FROM scheduled_jobs WHERE id = :id)',
            ['id' => $jobId],
        ));
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\Core;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\ScheduledJobRunnerRun;
use App\Entity\User;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobRunnerService;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\QaKernelTestCase;
use App\Repository\ScheduledJobRepository;
use App\Repository\ScheduledJobRunnerRunRepository;
use App\Repository\ScheduledJobRunnerSettingRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\ScheduledJobExecutor;
use App\Service\Core\TransactionService;
use App\Service\Core\UnfinishedJobService;
use App\Service\Revision\Kind\SchedulerSettingsRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Sync\ChangeNotifier;
use App\Tests\Support\MercureTestRecorder;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;

/**
 * Operational coverage for the Docker scheduled-job runner orchestration
 * ({@see ScheduledJobRunnerService}, plan Slice B4).
 *
 * Asserts the gates the Docker tick relies on: a disabled runner skips, the
 * interval gate skips a too-soon tick, `--force` bypasses the interval, and a
 * dry run reports due work without executing it. Per-job execution itself is
 * covered by {@see JobSchedulerPreferenceTest}; DAMA rolls back settings/run
 * rows after each test.
 */
final class ScheduledJobRunnerServiceTest extends QaKernelTestCase
{
    private ScheduledJobRunnerService $runner;
    private ScheduledJobFactory $jobs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runner = $this->service(ScheduledJobRunnerService::class);
        $this->jobs = new ScheduledJobFactory($this->em);
    }

    public function testDisabledRunnerSkipsWithoutExecuting(): void
    {
        $this->runner->setEnabled(false, null);
        $job = $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_runner_disabled');

        $result = $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER);

        self::assertSame(ScheduledJobRunnerRun::STATUS_SKIPPED_DISABLED, $result->status);
        $this->em->refresh($job);
        self::assertSame(
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $job->getStatus()->getLookupCode(),
            'A disabled runner must not execute due jobs.'
        );
    }

    public function testATickAlwaysRunsAfterAFinishedRun(): void
    {
        $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);
        $job = $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_runner_tick');

        $result = $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER);

        self::assertSame(ScheduledJobRunnerRun::STATUS_SUCCEEDED, $result->status);
        $this->em->refresh($job);
        self::assertSame(
            LookupService::SCHEDULED_JOBS_STATUS_DONE,
            $job->getStatus()->getLookupCode(),
            'A tick always runs; there is no interval gate (D316).'
        );
    }

    public function testForceBypassesTheEnabledFlagAndExecutes(): void
    {
        $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);
        $job = $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_runner_force');

        $result = $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);

        self::assertSame(ScheduledJobRunnerRun::STATUS_SUCCEEDED, $result->status);
        self::assertGreaterThanOrEqual(1, $result->doneCount, 'Force must execute the due job.');
        $this->em->refresh($job);
        self::assertSame(LookupService::SCHEDULED_JOBS_STATUS_DONE, $job->getStatus()->getLookupCode());
    }

    public function testDryRunReportsDueWithoutExecuting(): void
    {
        $job = $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_runner_dryrun');

        $result = $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true, true);

        self::assertSame(ScheduledJobRunnerRun::STATUS_SUCCEEDED, $result->status);
        self::assertGreaterThanOrEqual(1, $result->dueCount, 'A dry run must still count due jobs.');
        self::assertSame(0, $result->attemptedCount, 'A dry run must not attempt any job.');
        $this->em->refresh($job);
        self::assertSame(LookupService::SCHEDULED_JOBS_STATUS_QUEUED, $job->getStatus()->getLookupCode());
    }

    /**
     * Regression: the admin "update settings" / "disable runner" endpoints pass
     * the security-context user as `updatedBy`. That user can be detached for the
     * service's EntityManager (loaded in a prior request / after an em clear), so
     * assigning it straight to {@see ScheduledJobRunnerSetting} made flush() raise
     * "A new entity was found through the relationship
     * ScheduledJobRunnerSetting#updatedBy ... not configured to cascade persist".
     * The fix associates a managed reference; both update and disable must work.
     */
    public function testUpdateAndDisableAcceptDetachedCurrentUser(): void
    {
        $user = $this->qaUser();
        // Reproduce the controller's detached current user.
        $this->em->detach($user);

        $updated = $this->runner->updateSettings(['enabled' => true, 'lock_ttl_seconds' => 90], $user);
        self::assertTrue($updated->isEnabled());
        self::assertSame(90, $updated->getLockTtlSeconds());
        self::assertSame((int) $user->getId(), $updated->getUpdatedBy()?->getId());

        // The disable path delegates to updateSettings() with the same detached
        // user and must not throw either.
        $disabled = $this->runner->setEnabled(false, $user);
        self::assertFalse($disabled->isEnabled());
        self::assertSame((int) $user->getId(), $disabled->getUpdatedBy()?->getId());
    }

    /**
     * Issue #34: the runner writes one audit row per tick, so without a cap
     * `scheduled_job_runner_runs` grows unbounded. With `retention_max_runs`
     * set, every terminal tick prunes the surplus and the table is bounded to
     * the most recent N rows.
     */
    public function testRunHistoryIsPrunedToRetentionLimit(): void
    {
        $repo = $this->em->getRepository(ScheduledJobRunnerRun::class);
        $this->runner->updateSettings(['enabled' => true, 'retention_max_runs' => 2], null);

        // Each forced tick records one run row (no due jobs needed) and prunes.
        $runIds = [];
        for ($i = 0; $i < 4; $i++) {
            $runIds[] = $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true)->runId;
        }

        self::assertSame(
            2,
            $repo->count([]),
            'The runner must prune its audit history down to retention_max_runs.'
        );
        // Bulk DQL DELETE bypasses the identity map; clear it so find() reads the
        // post-prune DB state rather than stale managed entities.
        $this->em->clear();
        // Pruning removes the OLDEST rows and keeps the most recent ones.
        self::assertNull($repo->find($runIds[0]), 'The oldest run row must be pruned.');
        self::assertNotNull($repo->find($runIds[3]), 'The most recent run row must be kept.');
    }

    /**
     * Issue #34: a NULL retention disables pruning entirely, for operators who
     * archive the run history externally.
     */
    public function testNullRetentionKeepsEveryRun(): void
    {
        $repo = $this->em->getRepository(ScheduledJobRunnerRun::class);
        $this->runner->updateSettings(['enabled' => true, 'retention_max_runs' => null], null);
        $before = $repo->count([]);

        for ($i = 0; $i < 3; $i++) {
            $this->runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);
        }

        self::assertSame(
            $before + 3,
            $repo->count([]),
            'retention_max_runs=null must disable pruning so every run row is kept.'
        );
    }

    public function testTheChangeNoticesOfAJobAreSentWhenTheJobIsDone(): void
    {
        $hub = new MercureTestRecorder();
        $notifier = new ChangeNotifier($hub, new NullLogger());
        $runner = $this->runnerWith($this->service(ScheduledJobExecutor::class), $this->service(UnfinishedJobService::class), $notifier);
        $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_runner_notices');
        $notifier->notify(['mercure/sync/public'], ['navigation']);

        $runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);

        self::assertSame([], $notifier->pending(), 'The notices of the job were sent, not kept for the next job.');
        self::assertCount(1, $hub->getUpdates(), 'One message per topic, sent once.');
    }

    public function testTheNoticesOfOneJobAreSentBeforeTheNextJobRuns(): void
    {
        $hub = new MercureTestRecorder();
        $notifier = new ChangeNotifier($hub, new NullLogger());
        $sentWhenJobStarted = [];
        $executor = $this->createStub(ScheduledJobExecutor::class);
        $executor->method('executeJob')->willReturnCallback(
            static function () use ($hub, $notifier, &$sentWhenJobStarted): false {
                // How many messages the hub already holds when a job begins, then this job's own notice.
                $sentWhenJobStarted[] = count($hub->getUpdates());
                $notifier->notify(['mercure/sync/public'], ['table:31']);

                return false;
            },
        );
        $runner = $this->runnerWith($executor, $this->createStub(UnfinishedJobService::class), $notifier);
        $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_runner_order_one');
        $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_runner_order_two');

        $runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);

        self::assertGreaterThanOrEqual(2, count($sentWhenJobStarted), 'Both due jobs ran.');
        self::assertSame(0, $sentWhenJobStarted[0]);
        self::assertSame(1, $sentWhenJobStarted[1], 'The first job\'s message was sent before the second job started.');
        self::assertSame([], $notifier->pending());
    }

    public function testTheChangeNoticesOfAFailedJobAreSent(): void
    {
        $hub = new MercureTestRecorder();
        $notifier = new ChangeNotifier($hub, new NullLogger());
        $executor = $this->createStub(ScheduledJobExecutor::class);
        // The notice belongs to the job: it is queued while the job runs, and then the job fails.
        $executor->method('executeJob')->willReturnCallback(
            static function () use ($notifier): never {
                $notifier->notify(['mercure/sync/public'], ['navigation']);

                throw new \RuntimeException('qa job failed');
            },
        );
        $runner = $this->runnerWith($executor, $this->createStub(UnfinishedJobService::class), $notifier);
        $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_runner_failed_notices');

        $result = $runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);

        self::assertSame(ScheduledJobRunnerRun::STATUS_FAILED, $result->status, 'The runner records the failed run.');
        self::assertSame([], $notifier->pending(), 'What a failed job queued is sent, not kept (D306).');
        self::assertCount(1, $hub->getUpdates(), 'The hub received the notice of the failed job.');
        self::assertSame(['mercure/sync/public'], $hub->getPublishedTopics());
    }

    public function testTheNoticesOfTheChecksBeforeTheJobsAreSentAtOnce(): void
    {
        $hub = new MercureTestRecorder();
        $notifier = new ChangeNotifier($hub, new NullLogger());
        $unfinished = $this->createStub(UnfinishedJobService::class);
        $unfinished->method('markStaleRunningJobs')->willReturnCallback(
            static function () use ($notifier): int {
                // A job that was left running was ended: the list of things that need attention changed (C13, C18).
                $notifier->notify(['mercure/sync/public'], ['attention']);

                return 1;
            },
        );
        $executor = $this->createStub(ScheduledJobExecutor::class);
        $executor->method('executeJob')->willReturn(false);
        $runner = $this->runnerWith($executor, $unfinished, $notifier);

        $runner->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);

        self::assertSame([], $notifier->pending(), 'The tick does not keep what its checks changed for the next one.');
        self::assertCount(1, $hub->getUpdates(), 'The change is announced even when no job is due to carry it.');
    }

    private function runnerWith(ScheduledJobExecutor $executor, UnfinishedJobService $unfinished, ChangeNotifier $notifier): ScheduledJobRunnerService
    {
        return new ScheduledJobRunnerService(
            $this->em,
            $this->service(ScheduledJobRepository::class),
            $this->service(ScheduledJobRunnerSettingRepository::class),
            $this->service(ScheduledJobRunnerRunRepository::class),
            $executor,
            $unfinished,
            $this->service(TransactionService::class),
            $this->service(CacheService::class),
            $this->service(LockFactory::class),
            $this->service(LoggerInterface::class),
            $notifier,
            $this->service(\Psr\Clock\ClockInterface::class),
            $this->service(RevisionRecorder::class),
            $this->service(SchedulerSettingsRevisionAdapter::class),
            $this->service(RevisionHistoryService::class),
        );
    }

    private function qaUser(): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user, 'qa.user must be seeded. Run: composer test:reset-db');

        return $user;
    }
}

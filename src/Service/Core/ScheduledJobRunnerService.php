<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use App\Entity\ScheduledJobRunnerRun;
use App\Entity\ScheduledJobRunnerSetting;
use App\Entity\User;
use App\Repository\ScheduledJobRepository;
use App\Repository\ScheduledJobRunnerRunRepository;
use App\Repository\ScheduledJobRunnerSettingRepository;
use App\Service\Action\ActionLifecycleService;
use App\Service\Action\CoreRecurringJobs;
use App\Service\Cache\Core\CacheService;
use App\Service\Revision\Kind\SchedulerSettingsRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Sync\ChangeNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * Docker-safe orchestrator for executing due scheduled jobs.
 *
 * Owns runner settings, the run-history audit, and a shared
 * non-blocking lock so overlapping ticks cannot run concurrently. Tick,
 * concurrency and per-run limit come from env (D316). Per-job
 * execution stays in {@see ScheduledJobExecutor::executeJob()}, which also
 * applies the atomic queued->running claim for double-execution safety.
 */
class ScheduledJobRunnerService
{
    private const LOCK_NAME = 'scheduled_jobs_runner';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ScheduledJobRepository $scheduledJobRepository,
        private readonly ScheduledJobRunnerSettingRepository $settingRepository,
        private readonly ScheduledJobRunnerRunRepository $runRepository,
        private readonly ScheduledJobExecutor $jobExecutor,
        private readonly UnfinishedJobService $unfinishedJobs,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        private readonly ChangeNotifier $changeNotifier,
        private readonly ClockInterface $clock,
        private readonly RevisionRecorder $recorder,
        private readonly SchedulerSettingsRevisionAdapter $schedulerSettingsAdapter,
        private readonly RevisionHistoryService $revisionHistory,
        // Optional so that a runner built by hand (tests) keeps the in-process way of running jobs.
        private readonly ?ScheduledJobProcessPool $processPool = null,
        // Optional for the same reason: a runner built by hand does not create the recurring jobs of the core.
        private readonly ?CoreRecurringJobs $coreRecurringJobs = null,
        // Optional for the same reason: the "needs attention" items of paused actions with overdue jobs (C13).
        private readonly ?ActionLifecycleService $actionLifecycle = null,
        #[Autowire('%tpfwb.scheduled_jobs.tick_seconds%')]
        private readonly int $tickSeconds = 60,
        #[Autowire('%tpfwb.scheduled_jobs.concurrency%')]
        private readonly int $concurrencyFromEnv = 4,
        #[Autowire('%tpfwb.scheduled_jobs.limit%')]
        private readonly int $limitPerRun = 50,
    ) {
    }

    /**
     * Execute due queued jobs subject to runner settings and the lock.
     *
     * @param string $trigger
     *   One of the {@see ScheduledJobRunnerRun} TRIGGER_* values.
     * @param int|null $limit
     *   Per-invocation override for the maximum number of jobs.
     * @param bool $force
     *   Bypass the enabled flag (manual run-now).
     * @param bool $dryRun
     *   Report due counts and policy state without executing any job.
     * @param int $concurrency
     *   0 runs the jobs one after the other in this process (as ever). 1 or more runs each job in
     *   its own child process, up to that many at once, with the timeout of the job type (C22).
     * @param bool $woken
     *   The tick follows a wake signal (C13): a job was created that is due at once. A tick always
     *   runs; the enabled flag and the lock still apply. `--force` and `--woken` keep meaning "run now".
     */
    public function runDueJobs(
        string $trigger,
        ?int $limit = null,
        bool $force = false,
        bool $dryRun = false,
        int $concurrency = 0,
        bool $woken = false,
    ): ScheduledJobRunResult {
        $settings = $this->getOrCreateSettings();
        $now = \DateTime::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));

        if (!$settings->isEnabled() && !$force) {
            return $this->recordSkippedRun($trigger, ScheduledJobRunnerRun::STATUS_SKIPPED_DISABLED, $settings, $now);
        }
        // `--woken` still means "run now"; a tick always runs, so the flag does not skip work.
        unset($woken);

        $lock = $this->lockFactory->createLock(self::LOCK_NAME, (float) $settings->getLockTtlSeconds());
        if (!$lock->acquire()) {
            return $this->recordSkippedRun($trigger, ScheduledJobRunnerRun::STATUS_SKIPPED_LOCKED, $settings, $now);
        }

        $run = $this->startRun($trigger, $settings, $now);

        try {
            if (!$dryRun) {
                // C18: a job that was started and never finished is `delivery_unknown` (it sends) or `failed`; the check
                // runs at every tick, so nothing stays `running` for ever.
                $this->unfinishedJobs->markStaleRunningJobs($settings->getStaleRunningAfterSeconds());
                // The recurring jobs of the core itself (the inactivity scan, time triggers) exist from the first tick on.
                $this->coreRecurringJobs?->ensureAll();
                $this->actionLifecycle?->syncPausedOverdue();
                $this->changeNotifier->flush();
            }

            $dueCount = $this->scheduledJobRepository->countDueQueuedJobs($now);
            $run->setDueCount($dueCount);

            if ($dryRun) {
                return $this->finishRun($run, ScheduledJobRunnerRun::STATUS_SUCCEEDED, true);
            }

            $effectiveLimit = $this->resolveLimit($limit);
            $jobs = $this->scheduledJobRepository->findDueQueuedJobs($now, $effectiveLimit);

            $attempted = 0;
            $done = 0;
            $failed = 0;
            $skipped = 0;

            if ($concurrency >= 1 && $this->processPool !== null && $jobs !== []) {
                // C22: every job in its own child process, up to `$concurrency` at once. Each child
                // sends its own change notices when it ends, and the pool keeps the lock alive.
                $pairs = [];
                foreach ($jobs as $job) {
                    $pairs[] = ['id' => (int) $job->getId(), 'type' => (string) $job->getJobType()->getLookupCode()];
                }
                $lastRefresh = (int) hrtime(true);
                $outcomes = $this->processPool->run(
                    $pairs,
                    $concurrency,
                    LookupService::TRANSACTION_BY_BY_CRON_JOB,
                    function () use ($lock, &$lastRefresh, $settings): void {
                        $refreshEveryNs = (int) round(max(1.0, $settings->getLockTtlSeconds() / 3) * 1_000_000_000);
                        if ((int) hrtime(true) - $lastRefresh >= $refreshEveryNs) {
                            $lock->refresh();
                            $lastRefresh = (int) hrtime(true);
                        }
                    }
                );
                foreach ($outcomes as $outcome) {
                    $attempted++;
                    if ($outcome['status'] === LookupService::SCHEDULED_JOBS_STATUS_DONE) {
                        $done++;
                    } elseif (str_starts_with($outcome['status'], 'skipped')) {
                        $skipped++;
                    } else {
                        $failed++;
                    }
                }
            } else {
                foreach ($jobs as $job) {
                    $attempted++;
                    try {
                        $executed = $this->jobExecutor->executeJob((int) $job->getId(), LookupService::TRANSACTION_BY_BY_CRON_JOB);
                    } catch (\Throwable $e) {
                        // Queued notices name committed changes only (ChangeNotifier), so they are sent although the job failed (D306), and never carried into the next job.
                        $this->changeNotifier->flush();
                        throw $e;
                    }
                    // One job, one set of change notices: sent now, never carried into the next job.
                    $this->changeNotifier->flush();

                    if ($executed === false) {
                        $failed++;
                        continue;
                    }

                    $code = $executed->getStatus()->getLookupCode();
                    if ($code === LookupService::SCHEDULED_JOBS_STATUS_DONE) {
                        $done++;
                    } elseif (str_starts_with((string) $code, 'skipped')) {
                        $skipped++;
                    } else {
                        $failed++;
                    }
                }
            }

            $run->setAttemptedCount($attempted)
                ->setDoneCount($done)
                ->setFailedCount($failed)
                ->setSkippedCount($skipped);

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_CHECK_SCHEDULEDJOBS,
                LookupService::TRANSACTION_BY_BY_CRON_JOB,
                'scheduled_job_runner_runs',
                $run->getId(),
                false,
                sprintf(
                    'Runner %s: due=%d attempted=%d done=%d failed=%d skipped=%d',
                    $trigger,
                    $dueCount,
                    $attempted,
                    $done,
                    $failed,
                    $skipped
                )
            );

            $this->cache
                ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
                ->invalidateAllListsInCategory();

            return $this->finishRun($run, ScheduledJobRunnerRun::STATUS_SUCCEEDED, true);
        } catch (\Throwable $e) {
            $this->logger->error('Scheduled-job runner failed', ['error' => $e->getMessage()]);

            return $this->finishRun($run, ScheduledJobRunnerRun::STATUS_FAILED, true, $e->getMessage());
        } finally {
            $lock->release();
            // Best-effort housekeeping: bound the audit table after every run.
            $this->pruneRunHistory($settings);
        }
    }

    /**
     * Load the singleton settings row, creating defaults when missing.
     */
    public function getOrCreateSettings(): ScheduledJobRunnerSetting
    {
        $settings = $this->settingRepository->findSettings();
        if ($settings instanceof ScheduledJobRunnerSetting) {
            return $settings;
        }

        $settings = new ScheduledJobRunnerSetting();
        $settings->setUpdatedAt(\DateTime::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $this->entityManager->persist($settings);
        $this->entityManager->flush();

        return $settings;
    }

    public function getLatestRun(): ?ScheduledJobRunnerRun
    {
        return $this->runRepository->findLatestRun();
    }

    /**
     * Build the operational status payload for the admin runner endpoint.
     *
     * @return array<string, mixed>
     */
    public function buildStatusPayload(): array
    {
        $settings = $this->getOrCreateSettings();
        $now = \DateTime::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));

        $lastRun = $this->runRepository->findLatestRun();
        $lastFinished = $this->runRepository->findLatestFinishedRun();

        $nextEligibleRunAt = null;
        $lastFinishedAt = $lastFinished?->getFinishedAt();
        if ($lastFinishedAt !== null) {
            $nextEligibleRunAt = \DateTime::createFromInterface($lastFinishedAt)
                ->modify(sprintf('+%d seconds', max(1, $this->tickSeconds)))
                ->format(\DateTimeInterface::ATOM);
        }

        // Stale if the scheduler has not produced a run within ~3 ticks.
        $staleThresholdSeconds = max($this->tickSeconds * 3, 300);
        $schedulerAppearsStale = $settings->isEnabled() && (
            $lastRun?->getStartedAt() === null
            || ($now->getTimestamp() - $lastRun->getStartedAt()->getTimestamp()) > $staleThresholdSeconds
        );

        $dueCount = $this->scheduledJobRepository->countDueQueuedJobs($now);

        return [
            'settings' => [
                'enabled' => $settings->isEnabled(),
                'lock_ttl_seconds' => $settings->getLockTtlSeconds(),
                'stale_running_after_seconds' => $settings->getStaleRunningAfterSeconds(),
                'retention_max_runs' => $settings->getRetentionMaxRuns(),
                'tick_seconds' => $this->tickSeconds,
                'concurrency' => $this->concurrencyFromEnv,
                'limit_per_run' => $this->limitPerRun,
            ],
            'last_run' => $lastRun === null ? null : [
                'id' => $lastRun->getId(),
                'trigger_type' => $lastRun->getTriggerType(),
                'status' => $lastRun->getStatus(),
                'started_at' => $lastRun->getStartedAt()->format(\DateTimeInterface::ATOM),
                'finished_at' => $lastRun->getFinishedAt()?->format(\DateTimeInterface::ATOM),
                'duration_ms' => $lastRun->getDurationMs(),
                'due_count' => $lastRun->getDueCount(),
                'attempted_count' => $lastRun->getAttemptedCount(),
                'done_count' => $lastRun->getDoneCount(),
                'failed_count' => $lastRun->getFailedCount(),
                'skipped_count' => $lastRun->getSkippedCount(),
                'error_message' => $lastRun->getErrorMessage(),
            ],
            'queue' => [
                'due_queued_count' => $dueCount,
                'running_count' => $this->countRunningJobs(),
                'stale_running_count' => $this->countStaleRunningJobs($settings),
            ],
            'health' => [
                'next_eligible_run_at' => $nextEligibleRunAt,
                'scheduler_appears_stale' => $schedulerAppearsStale,
                'last_error_message' => $lastRun?->getErrorMessage(),
            ],
        ];
    }

    /**
     * Update runner settings from a validated request payload.
     *
     * @param array<string, mixed> $data
     *   Validated settings fields (enabled, lock_ttl_seconds, ...).
     */
    public function updateSettings(array $data, ?\App\Entity\User $updatedBy): ScheduledJobRunnerSetting
    {
        $settings = $this->getOrCreateSettings();

        $this->recorder->around($this->schedulerSettingsAdapter, (int) $settings->getId(), new RevisionWrite(), function () use ($settings, $data, $updatedBy): void {
            if (array_key_exists('enabled', $data)) {
                $settings->setEnabled((bool) $data['enabled']);
            }
            if (array_key_exists('lock_ttl_seconds', $data) && is_numeric($data['lock_ttl_seconds'])) {
                $settings->setLockTtlSeconds(max(1, (int) $data['lock_ttl_seconds']));
            }
            if (array_key_exists('stale_running_after_seconds', $data) && is_numeric($data['stale_running_after_seconds'])) {
                $settings->setStaleRunningAfterSeconds(max(1, (int) $data['stale_running_after_seconds']));
            }
            if (array_key_exists('retention_max_runs', $data)) {
                $retention = $data['retention_max_runs'];
                if ($retention === null) {
                    // Explicit null disables pruning (operators archiving externally).
                    $settings->setRetentionMaxRuns(null);
                } elseif (is_numeric($retention)) {
                    $settings->setRetentionMaxRuns(max(1, (int) $retention));
                }
            }

            $settings->setUpdatedAt(\DateTime::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
            // The current user from the security context may be detached for this
            // EntityManager; associate a managed reference so flush() does not try to
            // cascade-persist it as a new entity.
            $updatedById = $updatedBy?->getId();
            $settings->setUpdatedBy(
                $updatedById !== null ? $this->entityManager->getReference(User::class, $updatedById) : null
            );
            $this->entityManager->flush();
        });

        return $settings;
    }

    /**
     * History of the runner settings row.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function getSettingsHistory(int $page = 1, int $pageSize = 20): array
    {
        $settings = $this->getOrCreateSettings();

        return $this->revisionHistory->page(SchedulerSettingsRevisionAdapter::KIND, (int) $settings->getId(), $page, $pageSize);
    }

    /**
     * Enable or disable the runner.
     */
    public function setEnabled(bool $enabled, ?\App\Entity\User $updatedBy): ScheduledJobRunnerSetting
    {
        return $this->updateSettings(['enabled' => $enabled], $updatedBy);
    }

    public function countRunningJobs(): int
    {
        return $this->scheduledJobRepository->countRunningJobs();
    }

    /**
     * Count running jobs older than the configured stale threshold.
     */
    public function countStaleRunningJobs(ScheduledJobRunnerSetting $settings): int
    {
        $threshold = \DateTime::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))
            ->modify(sprintf('-%d seconds', max(1, $settings->getStaleRunningAfterSeconds())));

        return count($this->scheduledJobRepository->findStaleRunningJobs($threshold));
    }

    private function resolveLimit(?int $limit): int
    {
        if ($limit !== null && $limit > 0) {
            return $limit;
        }

        return max(1, $this->limitPerRun);
    }

    private function startRun(string $trigger, ScheduledJobRunnerSetting $settings, \DateTimeInterface $startedAt): ScheduledJobRunnerRun
    {
        $run = new ScheduledJobRunnerRun(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $run->setTriggerType($trigger)
            ->setStatus(ScheduledJobRunnerRun::STATUS_RUNNING)
            ->setStartedAt($startedAt)
            ->setLockAcquired(true)
            ->setSettingsSnapshot($this->settingsSnapshot($settings));

        $this->entityManager->persist($run);
        $this->entityManager->flush();

        return $run;
    }

    private function finishRun(ScheduledJobRunnerRun $run, string $status, bool $lockAcquired, ?string $error = null): ScheduledJobRunResult
    {
        $finishedAt = \DateTime::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $durationMs = (int) (($finishedAt->getTimestamp() - $run->getStartedAt()->getTimestamp()) * 1000);

        $run->setStatus($status)
            ->setFinishedAt($finishedAt)
            ->setDurationMs($durationMs)
            ->setLockAcquired($lockAcquired)
            ->setErrorMessage($error);

        $this->entityManager->flush();

        return new ScheduledJobRunResult(
            status: $status,
            dueCount: $run->getDueCount(),
            attemptedCount: $run->getAttemptedCount(),
            doneCount: $run->getDoneCount(),
            failedCount: $run->getFailedCount(),
            skippedCount: $run->getSkippedCount(),
            lockAcquired: $lockAcquired,
            errorMessage: $error,
            runId: $run->getId(),
        );
    }

    private function recordSkippedRun(string $trigger, string $status, ScheduledJobRunnerSetting $settings, \DateTimeInterface $now): ScheduledJobRunResult
    {
        $run = new ScheduledJobRunnerRun(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $run->setTriggerType($trigger)
            ->setStatus($status)
            ->setStartedAt($now)
            ->setFinishedAt($now)
            ->setDurationMs(0)
            ->setLockAcquired($status !== ScheduledJobRunnerRun::STATUS_SKIPPED_LOCKED)
            ->setSettingsSnapshot($this->settingsSnapshot($settings));

        $this->entityManager->persist($run);
        $this->entityManager->flush();

        // A skipped tick still inserts a row; prune so disabled/interval/locked
        // ticks cannot grow the audit table unbounded either.
        $this->pruneRunHistory($settings);

        return new ScheduledJobRunResult(
            status: $status,
            lockAcquired: $run->isLockAcquired(),
            runId: $run->getId(),
        );
    }

    /**
     * Bound the {@see ScheduledJobRunnerRun} audit table to the configured
     * retention. Best-effort: pruning must never fail a runner tick.
     */
    private function pruneRunHistory(ScheduledJobRunnerSetting $settings): void
    {
        $maxRuns = $settings->getRetentionMaxRuns();
        if ($maxRuns === null || $maxRuns < 1) {
            return;
        }

        try {
            $deleted = $this->runRepository->pruneToMostRecent($maxRuns);
            if ($deleted > 0) {
                $this->logger->info(
                    'Pruned scheduled-job runner history',
                    ['deleted' => $deleted, 'kept' => $maxRuns]
                );
            }
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Failed to prune scheduled-job runner history',
                ['error' => $e->getMessage()]
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsSnapshot(ScheduledJobRunnerSetting $settings): array
    {
        return [
            'enabled' => $settings->isEnabled(),
            'lock_ttl_seconds' => $settings->getLockTtlSeconds(),
            'stale_running_after_seconds' => $settings->getStaleRunningAfterSeconds(),
            'retention_max_runs' => $settings->getRetentionMaxRuns(),
        ];
    }
}

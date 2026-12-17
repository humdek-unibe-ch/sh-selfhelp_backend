<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Service\Core\UserClock;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * The recurring jobs of the action runtime itself (contract C5, step 7): the daily scan for inactive participants and the
 * frequent check for time triggers.
 *
 * They are ordinary `scheduled_jobs` rows (rule 6.1: the table is the one queue) whose config is `{"recurring": "<name>"}`,
 * exactly like the recurring jobs of a plugin (C25): one queued row per type, queued again when a run has ended, whatever its
 * outcome. A type of an action trigger is queued only while an action of that trigger exists that is live and not paused.
 * The retention cleanup is always queued (D317). The runner asks {@see ensureAll()} at every tick, which also starts the
 * first run of an action created later.
 */
final class CoreRecurringJobs
{
    /** The scan for inactive participants runs once a day, at this hour (UTC). */
    private const INACTIVE_SCAN_HOUR_UTC = 3;

    /** Time triggers are looked for this often (minutes); a participant is triggered at their local time within this slack. */
    private const TIME_TRIGGER_MINUTES = 5;

    /** Request-log (and later activity) cleanup runs once a day, at this hour and minute (UTC). */
    private const RETENTION_HOUR_UTC = 2;
    private const RETENTION_MINUTE_UTC = 30;

    /** @var array<string, string> job type => trigger type whose live actions need it */
    private const ENTRIES = [
        LookupService::JOB_TYPES_USER_INACTIVE_SCAN => LookupService::ACTION_TRIGGER_TYPES_USER_INACTIVE,
        LookupService::JOB_TYPES_TIME_TRIGGER => LookupService::ACTION_TRIGGER_TYPES_TIME,
    ];

    private const LOCK_NAME = 'tpfwb_core_recurring_jobs';

    public function __construct(
        private readonly Connection $connection,
        private readonly JobSchedulerService $jobs,
        private readonly UserClock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Whether the job type is one of the recurring core jobs. */
    public static function handles(string $jobType): bool
    {
        return array_key_exists($jobType, self::ENTRIES) || $jobType === LookupService::JOB_TYPES_RETENTION_CLEANUP;
    }

    /** Make sure every needed recurring core job has a queued run (the first run of a type is due at once). */
    public function ensureAll(): void
    {
        foreach (array_keys(self::ENTRIES) as $type) {
            $this->ensure($type, false);
        }
        $this->ensure(LookupService::JOB_TYPES_RETENTION_CLEANUP, false);
    }

    /** A run of a core recurring job has ended: queue the next one. A failure here never changes the outcome of the run. */
    public function requeueAfterRun(string $type): void
    {
        if (self::handles($type)) {
            $this->ensure($type, true);
        }
    }

    private function ensure(string $type, bool $afterRun): void
    {
        try {
            if (!$this->needed($type)) {
                return;
            }
            $this->locked(function () use ($type, $afterRun): void {
                if ($this->queuedOrRunning($type)) {
                    return;
                }
                $this->jobs->scheduleJobStrict([
                    'type' => $type,
                    'description' => $this->description($type),
                    'date_to_be_executed' => $this->nextDue($type, $afterRun),
                    'job_config' => ['recurring' => $type],
                ], LookupService::TRANSACTION_BY_BY_SYSTEM);
            });
        } catch (\Throwable $e) {
            $this->logger->error('Could not queue the next run of a recurring core job', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    private function needed(string $type): bool
    {
        if ($type === LookupService::JOB_TYPES_RETENTION_CLEANUP) {
            return true;
        }

        return $this->connection->fetchOne(
            "SELECT 1
               FROM actions a
         INNER JOIN lookups t ON t.id = a.id_action_trigger_types AND t.type_code = 'actionTriggerTypes' AND t.lookup_code = :trigger
              WHERE a.deleted_at IS NULL AND a.paused_at IS NULL
              LIMIT 1",
            ['trigger' => self::ENTRIES[$type]],
        ) !== false;
    }

    private function queuedOrRunning(string $type): bool
    {
        return $this->connection->fetchOne(
            "SELECT 1
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = 'jobTypes' AND jt.lookup_code = :type
         INNER JOIN lookups st ON st.id = sj.id_job_status AND st.type_code = 'scheduledJobsStatus' AND st.lookup_code IN ('queued', 'running')
              LIMIT 1",
            ['type' => $type],
        ) !== false;
    }

    private function nextDue(string $type, bool $afterRun): \DateTimeImmutable
    {
        $now = $this->clock->realNow();
        if (!$afterRun) {
            return $now;
        }
        if ($type === LookupService::JOB_TYPES_TIME_TRIGGER) {
            return $now->modify('+' . self::TIME_TRIGGER_MINUTES . ' minutes');
        }
        if ($type === LookupService::JOB_TYPES_RETENTION_CLEANUP) {
            $next = $now->setTime(self::RETENTION_HOUR_UTC, self::RETENTION_MINUTE_UTC);

            return $next > $now ? $next : $next->modify('+1 day');
        }

        $next = $now->setTime(self::INACTIVE_SCAN_HOUR_UTC, 0);

        return $next > $now ? $next : $next->modify('+1 day');
    }

    private function description(string $type): string
    {
        return match ($type) {
            LookupService::JOB_TYPES_USER_INACTIVE_SCAN => 'Scan for inactive participants',
            LookupService::JOB_TYPES_RETENTION_CLEANUP => 'Clean logs past their retention',
            default => 'Check for time triggers',
        };
    }

    /** One writer at a time, so two runners that tick together queue one run, not two. */
    private function locked(\Closure $work): void
    {
        $got = $this->connection->fetchOne('SELECT GET_LOCK(:name, 5)', ['name' => self::LOCK_NAME]);
        $locked = is_numeric($got) && (int) $got === 1;
        try {
            $work();
        } finally {
            if ($locked) {
                $this->connection->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => self::LOCK_NAME]);
            }
        }
    }
}

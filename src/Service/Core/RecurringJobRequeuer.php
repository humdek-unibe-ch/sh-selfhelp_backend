<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Plugin\ScheduledJob\PluginRecurringJobs;
use App\Service\Action\ActionJobExecutor;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Queues the next run of a recurring job after a run of it ended (C25): a recurring plugin job through
 * {@see PluginRecurringJobs}, a recurring job of the action runtime (the inactivity scan, time triggers) through
 * {@see ActionJobExecutor}.
 */
class RecurringJobRequeuer
{
    /**
     * @param \Closure(): PluginRecurringJobs $recurringJobs gives the recurring-job service (C25) when it is first needed
     * @param \Closure(): ActionJobExecutor $actionJobs gives the executor of the action runtime's own job types when it is first needed
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        // Closures, not the services: they are needed only when a recurring run has ended, and the action runtime creates
        // its jobs through the scheduler.
        #[AutowireServiceClosure(PluginRecurringJobs::class)]
        private readonly \Closure $recurringJobs,
        #[AutowireServiceClosure(ActionJobExecutor::class)]
        private readonly \Closure $actionJobs,
    ) {
    }

    /**
     * Queue the next run of a recurring plugin job after a run of it ended (C25).
     * Nothing for any other job; a failure here never changes the outcome of the run.
     */
    public function queueNextRecurringRun(int $jobId): void
    {
        try {
            // Read through the connection, not the entity manager: a handler that failed on a
            // database error may have closed the manager, and the next run is still due.
            $row = $this->em->getConnection()->fetchAssociative(
                "SELECT jt.lookup_code AS job_type, sj.config AS config
                   FROM scheduled_jobs sj
             INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = 'jobTypes'
                  WHERE sj.id = :id",
                ['id' => $jobId]
            );
            if ($row === false || !is_string($row['job_type'] ?? null) || !is_string($row['config'] ?? null)) {
                return;
            }

            $config = json_decode($row['config'], true);
            $name = is_array($config) ? ($config['recurring'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                if (ActionJobExecutor::handles($row['job_type'])) {
                    // A recurring job of the core itself (the inactivity scan, time triggers).
                    ($this->actionJobs)()->requeueAfterRun($row['job_type']);
                } else {
                    ($this->recurringJobs)()->requeueAfterRun($row['job_type'], $name);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Failed to queue the next run of a recurring job', ['jobId' => $jobId, 'error' => $e->getMessage()]);
        }
    }
}

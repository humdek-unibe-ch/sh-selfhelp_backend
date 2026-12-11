<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\ScheduledJob;
use App\Repository\LookupCodeSql;
use App\Repository\ScheduledJobRepository;
use App\Service\Action\ActionJobExecutor;
use App\Service\Action\ActionPlanner;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Core\UnfinishedJobService;
use App\Tests\Support\FailingPersistListener;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\Common\EventManager;

/**
 * The planning job is the one place where a trigger becomes jobs (contract C5, C16): one transaction that claims the
 * planning job, writes every job and the trigger log, and ends the planning job. All of it happens or none of it does.
 *
 * Pinned behaviour (P3-A2, P3-A2b, P3-A3, P3-A21):
 *  - a failure in the second job of a plan leaves no job, one error trigger log and one retry with a longer wait;
 *    the retry plans exactly once and rewrites that same log (F291);
 *  - a process that dies before its commit leaves the planning job queued and nothing else, so the next tick plans once;
 *  - a planning job that is `done` is never planned again, and the stale-job check never fails a planning job;
 *  - an action that deletes a record still plans its own jobs for it (F335);
 *  - the plan uses the actions and versions the event pinned, not what exists when the job runs.
 */
final class ActionPlanningJobTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private function events(): EventManager
    {
        return $this->em->getEventManager();
    }

    /** The newest version number the journal holds for an action. */
    private function currentVersion(int $actionId): int
    {
        return self::coerceInt($this->db()->fetchOne('SELECT MAX(version) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :id', ['kind' => 'action', 'id' => $actionId]));
    }

    private function makeDue(int $jobId): void
    {
        $this->db()->executeStatement(
            'UPDATE scheduled_jobs SET date_to_be_executed = :due WHERE id = :id',
            ['due' => gmdate('Y-m-d H:i:s', time() - 5), 'id' => $jobId],
        );
    }

    /** An action with two jobs in one block, so a plan has a second job to fail on. */
    private function twoJobAction(string $name): int
    {
        $action = $this->action($name, $this->config([
            $this->block('qaplanblocktwo01', [$this->emailJob('qaplanjobfirst01'), $this->emailJob('qaplanjobsecond1')]),
        ]));

        return (int) $action->getId();
    }

    public function testAFailureInTheSecondJobLeavesNoJobAnErrorLogAndARetryThatPlansOnce(): void
    {
        $user = $this->qaUser();
        $actionId = $this->twoJobAction('qa_plan_fail_second');

        $listener = new FailingPersistListener(LookupService::JOB_TYPES_EMAIL, 2);
        $listener->register($this->events());
        try {
            $recordId = $this->saveRecord($user);
        } finally {
            $listener->remove($this->events());
        }

        self::assertSame(2, $listener->seen(), 'The first job was written, the second was refused.');
        self::assertSame(1, self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM data_rows WHERE id = :id AND deleted_at IS NULL', ['id' => $recordId])), 'The record itself is saved.');
        self::assertSame([], $this->jobRows($actionId), 'A plan is all or nothing: the first job is rolled back with the second.');

        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs);
        $outcome = $this->json($logs[0]['outcome']);
        self::assertFalse($outcome['planned']);
        self::assertSame('error', $outcome['reason']);

        $plans = $this->planningJobRows();
        self::assertCount(1, $plans);
        self::assertSame('queued', $plans[0]['status'], 'The planning job is queued again, not failed.');
        self::assertSame('planning_retry', $plans[0]['reason']);
        self::assertSame(2, $this->json($plans[0]['config'])['attempts']);
        self::assertStringContainsString(FailingPersistListener::MESSAGE, self::asString($this->json($plans[0]['config'])['last_error']));
        self::assertGreaterThan(time(), (new \DateTimeImmutable(self::asString($plans[0]['date_to_be_executed']), new \DateTimeZone('UTC')))->getTimestamp(), 'The retry waits.');

        // The next attempt (the wait is over) plans the record once and rewrites the log of the same trigger.
        $planId = self::coerceInt($plans[0]['id']);
        $this->makeDue($planId);
        $this->runJob($planId);

        self::assertCount(2, $this->jobRows($actionId), 'Both jobs are planned, each once.');
        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs, 'A retry rewrites the log of its trigger; it does not add one (F291).');
        self::assertTrue($this->json($logs[0]['outcome'])['planned']);
        $plans = $this->planningJobRows();
        self::assertCount(1, $plans);
        self::assertSame('done', $plans[0]['status']);
        self::assertSame([], $this->attentionRows($actionId), 'A plan that worked on the second try needs nobody.');
    }

    public function testAFifthFailureEndsThePlanningJobAndRaisesAnAttentionItem(): void
    {
        $user = $this->qaUser();
        $actionId = $this->twoJobAction('qa_plan_fail_always');

        $this->planInProcess(false);
        $this->saveRecord($user);
        $plans = $this->planningJobRows();
        self::assertCount(1, $plans);
        $planId = self::coerceInt($plans[0]['id']);

        $listener = new FailingPersistListener(LookupService::JOB_TYPES_EMAIL, 1, everyTime: true);
        $listener->register($this->events());
        try {
            $previousWait = null;
            for ($attempt = 1; $attempt <= ActionJobExecutor::MAX_ATTEMPTS; ++$attempt) {
                $this->makeDue($planId);
                $this->runJob($planId);
                $plan = $this->planningJobRows()[0];
                if ($attempt < ActionJobExecutor::MAX_ATTEMPTS) {
                    self::assertSame('queued', $plan['status'], 'Attempt ' . $attempt . ' leaves the planning job queued.');
                    $wait = (new \DateTimeImmutable(self::asString($plan['date_to_be_executed']), new \DateTimeZone('UTC')))->getTimestamp() - time();
                    if ($previousWait !== null) {
                        self::assertGreaterThan($previousWait, $wait, 'The wait grows with every failure.');
                    }
                    $previousWait = $wait;
                }
            }
        } finally {
            $listener->remove($this->events());
        }

        $plan = $this->planningJobRows()[0];
        self::assertSame('failed', $plan['status'], 'After the last attempt the planning job is failed.');
        self::assertSame([], $this->jobRows($actionId));

        $items = $this->attentionRows($actionId);
        self::assertCount(1, $items);
        self::assertSame('planning_failed', $items[0]['kind']);
        self::assertNull($items[0]['resolved_at'], 'The item stays open until somebody resolves it.');
    }

    public function testARunThatDiesBeforeItsCommitLeavesTheQueuedJobAndNothingElse(): void
    {
        $user = $this->qaUser();
        $actionId = $this->twoJobAction('qa_plan_dies');

        $this->planInProcess(false);
        $this->saveRecord($user);
        $plans = $this->planningJobRows();
        self::assertCount(1, $plans);
        self::assertSame('queued', $plans[0]['status']);
        $planId = self::coerceInt($plans[0]['id']);

        // What the runner does in one transaction: claim, plan, end. The process is stopped before the commit.
        $connection = $this->db();
        $connection->beginTransaction();
        try {
            self::assertTrue($this->service(ScheduledJobRepository::class)->claimQueuedJobForExecution($planId, new \DateTimeImmutable()));
            $planJob = $this->em->find(ScheduledJob::class, $planId);
            self::assertInstanceOf(ScheduledJob::class, $planJob);
            $this->em->refresh($planJob);
            $this->service(ActionPlanner::class)->planJob($planJob);
            self::assertCount(2, $this->jobRows($actionId), 'Inside the transaction the plan is there.');
            self::assertCount(1, $this->triggerLogRows($actionId));
        } finally {
            $connection->rollBack();
            $this->em->clear();
        }

        self::assertSame([], $this->jobRows($actionId), 'A death before the commit leaves no job.');
        self::assertSame([], $this->triggerLogRows($actionId), 'It leaves no trigger log.');
        $plans = $this->planningJobRows();
        self::assertSame('queued', $plans[0]['status'], 'The planning job is queued again (the claim was rolled back too).');

        // The next tick plans it, once.
        $this->runJob($planId);
        self::assertCount(2, $this->jobRows($actionId));
        self::assertCount(1, $this->triggerLogRows($actionId));
        self::assertSame('done', $this->planningJobRows()[0]['status']);
    }

    public function testAPlanningJobThatIsDoneIsNeverPlannedAgain(): void
    {
        $user = $this->qaUser();
        $actionId = $this->twoJobAction('qa_plan_once');

        $this->planInProcess(false);
        $this->saveRecord($user);
        $planId = self::coerceInt($this->planningJobRows()[0]['id']);
        $this->runJob($planId);
        self::assertSame('done', $this->planningJobRows()[0]['status']);
        self::assertCount(2, $this->jobRows($actionId));

        // A second runner that still has the id finds nothing to claim.
        $this->runJob($planId);

        self::assertCount(2, $this->jobRows($actionId), 'The jobs are not planned a second time.');
        self::assertCount(1, $this->triggerLogRows($actionId));
        self::assertSame('done', $this->planningJobRows()[0]['status']);
    }

    public function testTheStaleCheckNeverFailsAPlanningJob(): void
    {
        $user = $this->qaUser();
        $actionId = $this->twoJobAction('qa_plan_stale');

        $this->planInProcess(false);
        $this->saveRecord($user);
        $planId = self::coerceInt($this->planningJobRows()[0]['id']);

        // A planning job that looks abandoned: running since an hour.
        $this->db()->executeStatement(
            "UPDATE scheduled_jobs SET id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'running'), date_started = :started WHERE id = :id",
            ['started' => gmdate('Y-m-d H:i:s', time() - 3600), 'id' => $planId],
        );
        // A sending job in the same state is a delivery that nobody knows the end of; the planning job is not one.
        $marked = $this->service(UnfinishedJobService::class)->markStaleRunningJobs(60);
        $this->em->clear();

        self::assertSame(0, $marked, 'The stale check does not touch a planning job.');
        self::assertSame('running', $this->planningJobRows()[0]['status']);
        self::assertSame([], $this->attentionRows($actionId));
        self::assertSame([], $this->jobRows($actionId));
    }

    public function testADeletedTriggerActionKeepsItsOwnQueuedJobsWhenTheRecordIsDeleted(): void
    {
        $user = $this->qaUser();
        $finishedId = (int) $this->action('qa_plan_f335_finished', $this->config([
            $this->block('qaf335blockfin01', [$this->emailJob('qaf335jobfinish1')]),
        ]))->getId();
        $deletedId = (int) $this->action('qa_plan_f335_deleted', $this->config([
            $this->block('qaf335blockdel01', [$this->emailJob('qaf335jobdelete1')]),
        ]), 'deleted')->getId();

        $recordId = $this->saveRecord($user);
        self::assertCount(1, $this->jobRows($finishedId, 'queued'), 'The save of the record queued the job of the finished action.');

        $this->service(DataService::class)->deleteData($this->tableId(), $recordId, false);
        $this->em->clear();

        self::assertCount(1, $this->jobRows($deletedId, 'queued'), 'F335: the delete of the record plans the job of the deleted action and does not cancel it.');
        self::assertCount(0, $this->jobRows($finishedId, 'queued'), 'The job an earlier trigger of the record planned is cancelled by the delete.');
        self::assertCount(1, $this->jobRows($finishedId, 'deleted'));
    }

    public function testThePlanUsesTheVersionAndTheActionsOfTheEventNotOfTheRun(): void
    {
        $user = $this->qaUser();
        $actionId = (int) $this->action('qa_plan_pinned', $this->config([
            $this->block('qapinblockaaaa01', [$this->emailJob('qapinjobaaaaaa01')]),
        ]))->getId();

        // The versions an editor made before the event.
        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_plan_pinned_b']);
        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_plan_pinned_c']);
        $pinned = $this->currentVersion($actionId);
        self::assertGreaterThanOrEqual(3, $pinned);

        $this->planInProcess(false);
        $this->saveRecord($user);
        $plans = $this->planningJobRows();
        self::assertCount(1, $plans);
        $planId = self::coerceInt($plans[0]['id']);

        // Between the event and the run: a new version, a new action, and a pause of the pinned one.
        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_plan_pinned_d']);
        self::assertSame($pinned + 1, $this->currentVersion($actionId));
        $lateId = (int) $this->action('qa_plan_pinned_late', $this->config([
            $this->block('qapinblocklate001', [$this->emailJob('qapinjoblate00001')]),
        ]))->getId();
        $this->asAdmin()->pauseAction($actionId);

        $this->runJob($planId);

        $jobs = $this->jobRows($actionId);
        self::assertCount(1, $jobs, 'A pause after the event does not stop the plan of that event.');
        self::assertSame(sprintf('action:%d@v%d', $actionId, $pinned), $jobs[0]['action_ref'], 'The job carries the version of the event, not the newest one.');
        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs);
        self::assertSame(sprintf('action:%d@v%d', $actionId, $pinned), $logs[0]['action_ref']);
        self::assertTrue($this->json($logs[0]['outcome'])['planned']);

        self::assertSame([], $this->jobRows($lateId), 'An action that did not exist at the event plans nothing for it.');
        self::assertSame([], $this->triggerLogRows($lateId));
    }

    public function testARetryPlansTheVersionTheFirstAttemptPinned(): void
    {
        $user = $this->qaUser();
        $actionId = (int) $this->action('qa_plan_pinned_retry', $this->config([
            $this->block('qaretryblockaa01', [$this->emailJob('qaretryjobfirst01'), $this->emailJob('qaretryjobsecond1')]),
        ]))->getId();
        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_plan_pinned_retry_b']);
        $pinned = $this->currentVersion($actionId);

        $listener = new FailingPersistListener(LookupService::JOB_TYPES_EMAIL, 2);
        $listener->register($this->events());
        try {
            $this->saveRecord($user);
        } finally {
            $listener->remove($this->events());
        }
        self::assertSame([], $this->jobRows($actionId));

        // The action is edited again before the retry runs.
        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_plan_pinned_retry_c']);
        self::assertSame($pinned + 1, $this->currentVersion($actionId));

        $planId = self::coerceInt($this->planningJobRows()[0]['id']);
        $this->makeDue($planId);
        $this->runJob($planId);

        $jobs = $this->jobRows($actionId);
        self::assertCount(2, $jobs);
        foreach ($jobs as $job) {
            self::assertSame(sprintf('action:%d@v%d', $actionId, $pinned), $job['action_ref'], 'The retry plans the version of the event.');
        }
    }
}

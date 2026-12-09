<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\ScheduledJobRunnerRun;
use App\Exception\ServiceException;
use App\Util\ActionConfig;
use App\Service\Action\ActionRevisionService;
use App\Service\CMS\Admin\AdminUserMembershipService;
use App\Service\Core\ScheduledJobRunnerService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stop rules, pause and resume (contract C5, steps 8 and 9, P3-A7).
 *
 * Pinned behaviour: each stop rule ends the queued jobs of the participant with its reason (`stopped`; a cancelled job is
 * marked deleted, a skipped one has status `skipped`); a paused action plans nothing (its trigger log says `paused`) and its
 * queued jobs are not claimed by the runner; resuming an action that has overdue jobs answers 409 until `send` or `skip` is
 * chosen, and each acts as named.
 */
final class ActionStopRulesPauseTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private function makeDueNow(int $jobId): void
    {
        $this->db()->executeStatement('UPDATE scheduled_jobs SET date_to_be_executed = :due WHERE id = :id', ['due' => gmdate('Y-m-d H:i:s', time() - 60), 'id' => $jobId]);
    }

    private function tick(): void
    {
        $result = $this->service(ScheduledJobRunnerService::class)->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);
        self::assertSame(ScheduledJobRunnerRun::STATUS_SUCCEEDED, $result->status);
        $this->em->clear();
    }

    /** @param list<array<string, mixed>> $rules */
    private function stoppableAction(string $name, array $rules, string $tableName = 'qa_plan_table'): int
    {
        return (int) $this->action($name, $this->config(
            [$this->block('qastopblock' . substr(md5($name), 0, 8), [$this->emailJob('qastopjob' . substr(md5($name), 0, 10))])],
            [ActionConfig::STOP_RULES => $rules],
        ), 'finished', $tableName)->getId();
    }

    public function testAFinishedSaveOfTheNamedTableCancelsTheQueuedJobsOfThatParticipant(): void
    {
        $user = $this->participant('stop.form');
        $bystander = $this->participant('stop.form.other');
        $stopTable = $this->tableId('qa_stop_table');
        $actionId = $this->stoppableAction('qa_stop_form', [['kind' => ActionConfig::STOP_RULE_FORM_FINISHED, 'data_table_id' => $stopTable]]);

        $this->saveRecord($user);
        $this->saveRecord($bystander);
        self::assertCount(2, $this->jobRows($actionId, 'queued'));

        // The participant finishes the named form.
        $this->saveRecord($user, ['qa_answer' => 'done'], 'qa_stop_table');

        $mine = array_values(array_filter($this->jobRows($actionId), fn (array $job): bool => self::coerceInt($job['id_subject_users']) === (int) $user->getId() || self::coerceInt($job['id_users']) === (int) $user->getId()));
        self::assertCount(1, $mine);
        self::assertSame('deleted', $mine[0]['status'], 'A cancelled job is marked deleted.');
        self::assertSame('stopped', $mine[0]['reason']);
        self::assertCount(1, $this->jobRows($actionId, 'queued'), 'The jobs of other participants are not touched.');
    }

    public function testLeavingTheNamedGroupCancelsTheQueuedJobsOfThatParticipant(): void
    {
        $group = (new GroupFactory($this->em))->createGroup('qa_stop_group');
        $user = $this->participant('stop.group', [$group]);
        $actionId = $this->stoppableAction('qa_stop_group_left', [['kind' => ActionConfig::STOP_RULE_GROUP_LEFT, 'group_id' => (int) $group->getId()]]);
        $this->saveRecord($user);
        self::assertCount(1, $this->jobRows($actionId, 'queued'));

        $this->service(AdminUserMembershipService::class)->removeGroupsFromUser((int) $this->admin()->getId(), (int) $user->getId(), [(int) $group->getId()]);
        $this->em->clear();

        $jobs = $this->jobRows($actionId);
        self::assertCount(1, $jobs);
        self::assertSame('deleted', $jobs[0]['status']);
        self::assertSame('stopped', $jobs[0]['reason']);
    }

    public function testTheDateRuleSkipsAJobThatIsAfterTheDateWhenItIsReached(): void
    {
        $user = $this->participant('stop.date');
        $actionId = $this->stoppableAction('qa_stop_date', [['kind' => ActionConfig::STOP_RULE_DATE, 'at' => '2020-01-01 00:00:00']]);
        $this->saveRecord($user);
        $jobs = $this->jobRows($actionId, 'queued');
        self::assertCount(1, $jobs, 'The job is planned: the date rule acts when the job is reached.');

        $this->runJob(self::coerceInt($jobs[0]['id']));

        $jobs = $this->jobRows($actionId);
        self::assertSame('skipped', $jobs[0]['status'], 'A job after the stop date ends skipped.');
        self::assertSame('stopped', $jobs[0]['reason']);
    }

    public function testADateAfterTheJobDoesNotStopIt(): void
    {
        $user = $this->participant('stop.date.later');
        $actionId = $this->stoppableAction('qa_stop_date_later', [['kind' => ActionConfig::STOP_RULE_DATE, 'at' => '2099-01-01 00:00:00']]);
        $this->saveRecord($user);
        $job = $this->jobRows($actionId, 'queued')[0];

        $this->runJob(self::coerceInt($job['id']));

        self::assertSame('done', $this->jobRows($actionId)[0]['status'], 'A job before the stop date runs.');
    }

    public function testAPausedActionPlansNothingAndSaysSo(): void
    {
        $user = $this->participant('pause.plans');
        $actionId = $this->stoppableAction('qa_pause_plans', []);
        $paused = $this->asAdmin()->pauseAction($actionId);
        self::assertNotNull($paused['paused_at']);

        $this->saveRecord($user);

        self::assertSame([], $this->jobRows($actionId), 'A paused action plans nothing.');
        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs);
        $outcome = $this->json($logs[0]['outcome']);
        self::assertFalse($outcome['planned']);
        self::assertSame('paused', $outcome['reason'], 'The trigger log says why.');
    }

    public function testThePausedJobsAreNotClaimedByTheRunner(): void
    {
        $user = $this->participant('pause.runner');
        $actionId = $this->stoppableAction('qa_pause_runner', []);
        $this->saveRecord($user);
        $job = $this->jobRows($actionId, 'queued')[0];
        $jobId = self::coerceInt($job['id']);
        $this->makeDueNow($jobId);

        $this->asAdmin()->pauseAction($actionId);
        $this->tick();
        self::assertSame('queued', $this->jobRows($actionId)[0]['status'], 'The runner leaves the job of a paused action queued.');

        $this->asAdmin()->resumeAction($actionId, 'send');
        $this->tick();
        self::assertSame('done', $this->jobRows($actionId)[0]['status'], 'After the resume the next tick runs it.');
    }

    public function testResumingWithOverdueJobsAsksAndSendActsAsNamed(): void
    {
        $user = $this->participant('pause.resume.send');
        $actionId = $this->stoppableAction('qa_pause_resume_send', []);
        $this->saveRecord($user);
        $this->makeDueNow(self::coerceInt($this->jobRows($actionId, 'queued')[0]['id']));
        $version = $this->service(ActionRevisionService::class)->currentVersion($actionId);
        $this->asAdmin()->pauseAction($actionId);

        try {
            $this->asAdmin()->resumeAction($actionId, null);
            self::fail('Expected 409 overdue_decision_required');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_CONFLICT, $e->getCode());
            self::assertSame('overdue_decision_required', $e->getMessage());
            self::assertSame(1, $e->getData()['overdue_count'] ?? null);
        }
        $this->em->clear();
        self::assertNotNull($this->db()->fetchOne('SELECT paused_at FROM actions WHERE id = :id', ['id' => $actionId]), 'The refused resume left the action paused.');

        $resumed = $this->asAdmin()->resumeAction($actionId, 'send');
        self::assertNull($resumed['paused_at']);
        self::assertGreaterThan($version, $resumed['version'], 'Pausing and resuming are versions of the action.');
        self::assertSame('queued', $this->jobRows($actionId)[0]['status'], '`send` leaves the overdue job for the next tick.');
        $this->tick();
        self::assertSame('done', $this->jobRows($actionId)[0]['status']);
    }

    public function testResumingWithSkipEndsTheOverdueJobsAsSkipped(): void
    {
        $user = $this->participant('pause.resume.skip');
        $actionId = $this->stoppableAction('qa_pause_resume_skip', []);
        $this->saveRecord($user);
        $this->makeDueNow(self::coerceInt($this->jobRows($actionId, 'queued')[0]['id']));
        $this->asAdmin()->pauseAction($actionId);

        $this->asAdmin()->resumeAction($actionId, 'skip');
        $this->em->clear();

        $jobs = $this->jobRows($actionId);
        self::assertSame('skipped', $jobs[0]['status']);
        self::assertSame('paused_skipped', $jobs[0]['reason']);
        $this->tick();
        self::assertSame('skipped', $this->jobRows($actionId)[0]['status'], 'A skipped job is never run later.');
    }

    public function testResumingWithoutOverdueJobsNeedsNoAnswer(): void
    {
        $actionId = $this->stoppableAction('qa_pause_resume_plain', []);
        $this->asAdmin()->pauseAction($actionId);

        $resumed = $this->asAdmin()->resumeAction($actionId, null);

        self::assertNull($resumed['paused_at']);
    }
}

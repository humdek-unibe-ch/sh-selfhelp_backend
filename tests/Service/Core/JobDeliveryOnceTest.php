<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\Entity\ScheduledJob;
use App\Entity\ScheduledJobRunnerRun;
use App\Service\Core\JobSchedulerService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobRunnerService;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use App\Tests\Support\RefuseJobRecordingListener;
use Doctrine\ORM\Events;
use Symfony\Component\Mime\Email;

/**
 * A message is sent once (contract C18, steps 12, 13, 20; P3-A10): the job is claimed in a transaction of its own, sent
 * outside any transaction and its result recorded in a second one. A commit that fails after the send leaves the job
 * `running` and nothing sends it again. A false execution condition ends `skipped` with its reason, and a condition that
 * raised an error ends `failed` with `condition_error`: that is not "the condition is false" (F330, F342).
 */
final class JobDeliveryOnceTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private JobSchedulerService $scheduler;
    private ScheduledJobFactory $jobs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scheduler = $this->service(JobSchedulerService::class);
        $this->jobs = new ScheduledJobFactory($this->em);
    }

    /**
     * Refuses the audit row that the recording step of a sent job writes, so the commit of that step cannot happen: the
     * database that refuses the commit of the result.
     */
    private function refuseTheRecordingStep(): RefuseJobRecordingListener
    {
        $listener = new RefuseJobRecordingListener();
        $this->em->getEventManager()->addEventListener([Events::prePersist], $listener);

        return $listener;
    }

    /** How many messages of the job really left (queued copies of the same message are not counted). */
    private function sendsOf(int $jobId): int
    {
        $count = 0;
        foreach (self::getMailerEvents() as $event) {
            $message = $event->getMessage();
            if ($event->isQueued() || !$message instanceof Email) {
                continue;
            }
            $header = $message->getHeaders()->get('X-SelfHelp-Job');
            if ($header !== null && str_starts_with($header->getBodyAsString(), $jobId . '/')) {
                ++$count;
            }
        }

        return $count;
    }

    private function statusOf(int $jobId): string
    {
        return self::asString($this->db()->fetchOne(
            "SELECT lookup_code FROM lookups WHERE id = (SELECT id_job_status FROM scheduled_jobs WHERE id = :id)",
            ['id' => $jobId],
        ));
    }

    private function reasonOf(int $jobId): ?string
    {
        $reason = $this->db()->fetchOne('SELECT reason FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]);

        return is_string($reason) ? $reason : null;
    }

    /**
     * A due email job to qa.user with an execution condition: the text of the condition builder, as an action stores it.
     */
    private function emailJobWith(string $condition, string $description): int
    {
        $user = $this->qaUser();
        $job = $this->jobs->create(
            LookupService::JOB_TYPES_EMAIL,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $user,
            new \DateTime('now', new \DateTimeZone('UTC')),
            $description,
            [
                'email' => [
                    'recipient_emails' => (string) $user->getEmail(),
                    'subject' => 'QA conditional email',
                    'body' => 'QA conditional body',
                    'from_email' => 'qa-noreply@selfhelp.test',
                    'from_name' => 'QA',
                    'is_html' => false,
                ],
                'condition' => $condition,
            ],
        );

        return (int) $job->getId();
    }

    /** @return list<string> the text of the audit lines written for a job */
    private function auditLines(int $jobId): array
    {
        $lines = [];
        foreach ($this->db()->fetchFirstColumn("SELECT transaction_log FROM transactions WHERE table_name = 'scheduled_jobs' AND id_table_name = :id ORDER BY id", ['id' => $jobId]) as $log) {
            $decoded = json_decode(self::asString($log), true);
            $lines[] = is_array($decoded) ? self::asString($decoded['verbal_log'] ?? '') : '';
        }

        return $lines;
    }

    public function testACommitThatFailsAfterTheSendNeverSendsTheMessageAgain(): void
    {
        $job = $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_send_once_job');
        $jobId = (int) $job->getId();
        $listener = $this->refuseTheRecordingStep();

        $result = $this->scheduler->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        $this->em->clear();

        self::assertFalse($result, 'The run reports that its result could not be recorded.');
        self::assertGreaterThan(0, $listener->refused, 'The record step was refused, as the test intends.');
        self::assertSame(1, $this->sendsOf($jobId), 'The message left once.');
        self::assertSame('running', $this->statusOf($jobId), 'The job is not queued again: it stays running for a person to look at.');

        // Nothing sends it again: not another call, not a second tick of the runner.
        $listener->armed = false;
        self::assertFalse($this->scheduler->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB), 'A job that is running cannot be claimed.');
        $this->service(ScheduledJobRunnerService::class)->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);
        $this->em->clear();

        self::assertSame(1, $this->sendsOf($jobId), 'Still one message after the retries that must not happen.');
        self::assertSame('running', $this->statusOf($jobId));
    }

    public function testAJobThatSendsNormallySendsOnceAndIsDone(): void
    {
        $job = $this->jobs->createDueQueuedEmailJob($this->qaUser(), 'qa_send_normal_job');
        $jobId = (int) $job->getId();

        $result = $this->scheduler->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);

        self::assertInstanceOf(ScheduledJob::class, $result);
        self::assertSame(1, $this->sendsOf($jobId));
        self::assertSame('done', $this->statusOf($jobId));
        $this->scheduler->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        self::assertSame(1, $this->sendsOf($jobId), 'A job that is done is not run again.');
    }

    public function testAFalseExecutionConditionEndsTheJobSkippedAndSendsNothing(): void
    {
        // The shape of the condition builder: the field first, the groups to look for second.
        $jobId = $this->emailJobWith(json_encode(['in' => [['var' => 'user_group'], ['qa_never_member']]], JSON_THROW_ON_ERROR), 'qa_condition_false_job');

        $this->scheduler->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);

        self::assertSame('skipped', $this->statusOf($jobId));
        self::assertSame('condition_false', $this->reasonOf($jobId));
        self::assertSame(0, $this->sendsOf($jobId), 'A job whose condition is false is not sent.');
        self::assertSame([], $this->attentionRows(null, $jobId), 'A false condition is a decision, not a problem: nothing needs attention.');
        $audit = implode("\n", $this->auditLines($jobId));
        self::assertStringContainsString('Job skipped: its condition is false', $audit);
        self::assertStringContainsString('"inputs":{"user_group":', $audit, 'The audit line names the values the condition was judged on.');
    }

    public function testAConditionThatRaisesAnErrorEndsTheJobFailedAsAConditionError(): void
    {
        foreach (['an operation that does not exist' => json_encode(['qa_no_such_operation' => [1, 2]], JSON_THROW_ON_ERROR), 'text that is not JSON' => '{not json'] as $label => $condition) {
            $jobId = $this->emailJobWith($condition, 'qa_condition_error_job_' . md5($label));

            $this->scheduler->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);

            self::assertSame('failed', $this->statusOf($jobId), $label);
            self::assertSame('condition_error', $this->reasonOf($jobId), $label . ': an error is not "the condition is false".');
            self::assertSame(0, $this->sendsOf($jobId), $label);
            $items = $this->attentionRows(null, $jobId);
            self::assertCount(1, $items, $label);
            self::assertSame('condition_error', $items[0]['kind']);
            self::assertNull($items[0]['resolved_at']);
        }
    }

    public function testAJobWhoseConditionHoldsIsSent(): void
    {
        $jobId = $this->emailJobWith(json_encode(['==' => [1, 1]], JSON_THROW_ON_ERROR), 'qa_condition_true_job');

        $this->scheduler->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);

        self::assertSame('done', $this->statusOf($jobId));
        self::assertSame(1, $this->sendsOf($jobId));
    }
}

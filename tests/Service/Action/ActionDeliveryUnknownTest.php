<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\ScheduledJobRunnerRun;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\ScheduledJob\PluginJobQueueInterface;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminAttentionService;
use App\Service\CMS\Admin\AdminScheduledJobService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Service\Core\ScheduledJobRunnerService;
use App\Service\Core\ScheduledJobStatusService;
use App\Service\Core\UnfinishedJobService;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\Plugin\QaPlatformPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * A message whose delivery nobody knows (contract C18, steps 12, 13 and 22; P3-A23, rev. 6 F359 and F360).
 *
 * A job that sends and was left `running` past the limit may or may not have gone out. It becomes `delivery_unknown`, opens one
 * "needs attention" item and nothing sends it again by itself. A person who checked says `sent` (the job is `done`) or
 * `resend` (the job queues as the next attempt and goes out once, with the job and the attempt in a header of the message).
 * A plugin job that sends is no different, and having no action it is listed and decided with the route permissions alone.
 */
#[Group('security')]
final class ActionDeliveryUnknownTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    protected function tearDown(): void
    {
        QaPlatformPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        parent::tearDown();
    }

    private function dueEmailJob(string $description, ?User $user = null): int
    {
        return (int) (new ScheduledJobFactory($this->em))->createDueQueuedEmailJob($user ?? $this->qaUser(), $description)->getId();
    }

    /** The send started a long time ago and the process never finished it. */
    private function leaveRunning(int $jobId): void
    {
        $this->db()->executeStatement(
            "UPDATE scheduled_jobs SET id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'running'),
                    date_started = :started WHERE id = :id",
            ['started' => gmdate('Y-m-d H:i:s', time() - 7200), 'id' => $jobId],
        );
    }

    private function staleTick(): int
    {
        $marked = $this->service(UnfinishedJobService::class)->markStaleRunningJobs(600);
        $this->em->clear();

        return $marked;
    }

    private function statusOf(int $jobId): string
    {
        return self::asString($this->db()->fetchOne(
            'SELECT lookup_code FROM lookups WHERE id = (SELECT id_job_status FROM scheduled_jobs WHERE id = :id)',
            ['id' => $jobId],
        ));
    }

    /** @return list<Email> the messages of the job that really left (a queued copy of the same message is not counted) */
    private function sentOf(int $jobId): array
    {
        $sent = [];
        foreach (self::getMailerEvents() as $event) {
            $message = $event->getMessage();
            if ($event->isQueued() || !$message instanceof Email) {
                continue;
            }
            $header = $message->getHeaders()->get('X-TPF Workbench-Job');
            if ($header !== null && str_starts_with($header->getBodyAsString(), $jobId . '/')) {
                $sent[] = $message;
            }
        }

        return $sent;
    }

    /** @return list<array<string, mixed>> the open items of the job */
    private function openItemsOf(int $jobId): array
    {
        return array_values(array_filter($this->attentionRows(null, $jobId), static fn (array $row): bool => $row['resolved_at'] === null));
    }

    public function testASendJobLeftRunningBecomesDeliveryUnknownWithOneItemAndNothingSendsItAgain(): void
    {
        $jobId = $this->dueEmailJob('qa_unknown_one');
        $this->leaveRunning($jobId);

        self::assertSame(1, $this->staleTick());
        self::assertSame('delivery_unknown', $this->statusOf($jobId));
        $items = $this->attentionRows(null, $jobId);
        self::assertCount(1, $items);
        self::assertSame('delivery_unknown', $items[0]['kind']);
        self::assertNull($items[0]['resolved_at']);

        self::assertSame(0, $this->staleTick(), 'A second tick finds nothing left running: the job is already marked.');
        self::assertCount(1, $this->attentionRows(null, $jobId), 'A second stale tick on the same job opens no new item.');

        $result = $this->service(ScheduledJobRunnerService::class)->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);
        self::assertSame(ScheduledJobRunnerRun::STATUS_SUCCEEDED, $result->status);
        $this->service(ScheduledJobExecutor::class)->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        self::assertSame('delivery_unknown', $this->statusOf($jobId), 'Neither the tick nor a direct run takes it up again.');
        self::assertSame([], $this->sentOf($jobId), 'Nothing sends it again by itself.');
    }

    public function testAJobThatSendsNothingOutsideLeftRunningJustFails(): void
    {
        $job = (new ScheduledJobFactory($this->em))->create(LookupService::JOB_TYPES_TASK, LookupService::SCHEDULED_JOBS_STATUS_QUEUED, $this->qaUser(), new \DateTime('now', new \DateTimeZone('UTC')), 'qa_stale_task', []);
        $jobId = (int) $job->getId();
        $this->leaveRunning($jobId);

        self::assertSame(1, $this->staleTick());

        self::assertSame('failed', $this->statusOf($jobId), 'Nothing left the system, so running it again would be safe: it simply failed.');
        self::assertSame('stale', $this->db()->fetchOne('SELECT reason FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]));
        self::assertSame([], $this->openItemsOf($jobId), 'No delivery doubt, no item.');
    }

    public function testAStoppedChildOfASendingJobIsDeliveryUnknownNotFailed(): void
    {
        $jobId = $this->dueEmailJob('qa_timeout_send');
        $this->leaveRunning($jobId);
        $unfinished = $this->service(UnfinishedJobService::class);

        // The runner stopped the process of a job that was claimed and may have been sending.
        self::assertTrue($unfinished->endTimedOutJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB));
        $this->em->clear();

        self::assertSame('delivery_unknown', $this->statusOf($jobId), 'It may have gone out, so it is not simply failed (a failed job invites a second send).');
        self::assertSame('timeout', $this->db()->fetchOne('SELECT reason FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]));
        $items = $this->openItemsOf($jobId);
        self::assertCount(1, $items);
        self::assertSame('delivery_unknown', $items[0]['kind']);
        self::assertSame([], $this->sentOf($jobId), 'Nothing sends it again by itself.');
        self::assertFalse($unfinished->endTimedOutJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB), 'A job that ended is left as it is.');
        self::assertCount(1, $this->attentionRows(null, $jobId), 'And no second item opens.');
    }

    public function testAStoppedChildOfAJobThatNeverSentOrNeverStartedJustFails(): void
    {
        $unfinished = $this->service(UnfinishedJobService::class);

        $task = (int) (new ScheduledJobFactory($this->em))->create(LookupService::JOB_TYPES_TASK, LookupService::SCHEDULED_JOBS_STATUS_QUEUED, $this->qaUser(), new \DateTime('now', new \DateTimeZone('UTC')), 'qa_timeout_task', [])->getId();
        $this->leaveRunning($task);
        self::assertTrue($unfinished->endTimedOutJob($task, LookupService::TRANSACTION_BY_BY_CRON_JOB));

        // An email that never got past the queue (the child was stopped before it claimed) sent nothing.
        $unclaimed = $this->dueEmailJob('qa_timeout_unclaimed');
        self::assertTrue($unfinished->endTimedOutJob($unclaimed, LookupService::TRANSACTION_BY_BY_CRON_JOB));
        $this->em->clear();

        self::assertSame('failed', $this->statusOf($task));
        self::assertSame('failed', $this->statusOf($unclaimed), 'Nothing was sent, so running it again is safe.');
        self::assertSame([], $this->openItemsOf($task));
        self::assertSame([], $this->openItemsOf($unclaimed));
    }

    public function testTwoJobsOfOneParticipantOpenTwoItemsAndResolvingOneLeavesTheOther(): void
    {
        $first = $this->dueEmailJob('qa_unknown_first');
        $second = $this->dueEmailJob('qa_unknown_second');
        $this->leaveRunning($first);
        $this->leaveRunning($second);

        self::assertSame(2, $this->staleTick());

        self::assertCount(1, $this->openItemsOf($first));
        self::assertCount(1, $this->openItemsOf($second));
        $adminId = (int) $this->admin()->getId();
        $this->service(ScheduledJobStatusService::class)->resolveDelivery($first, 'sent', 'The mailbox shows it arrived.', $adminId, LookupService::TRANSACTION_BY_BY_USER);

        self::assertSame('done', $this->statusOf($first));
        self::assertSame([], $this->openItemsOf($first), 'The item of the resolved job closed.');
        $closed = $this->attentionRows(null, $first)[0];
        self::assertSame('handled', $closed['resolution']);
        self::assertSame('The mailbox shows it arrived.', $closed['note']);
        self::assertSame($adminId, self::coerceInt($closed['id_resolved_by_users']));
        self::assertCount(1, $this->openItemsOf($second), 'The other job of the same person still waits for its decision.');
        self::assertSame('delivery_unknown', $this->statusOf($second));
        $audit = array_filter($this->auditLines($first), static fn (string $line): bool => str_contains($line, 'Delivery resolved: sent') && str_contains($line, 'The mailbox shows it arrived.'));
        self::assertNotSame([], $audit, 'The audit row names the outcome and the note.');
    }

    public function testResendQueuesTheNextAttemptAndSendsOnceWithTheTraceHeader(): void
    {
        $jobId = $this->dueEmailJob('qa_unknown_resend');
        $this->leaveRunning($jobId);
        $this->staleTick();
        $statuses = $this->service(ScheduledJobStatusService::class);
        $executor = $this->service(ScheduledJobExecutor::class);
        $adminId = (int) $this->admin()->getId();

        $statuses->resolveDelivery($jobId, 'resend', 'The participant never got it.', $adminId, LookupService::TRANSACTION_BY_BY_USER);

        self::assertSame('queued', $this->statusOf($jobId));
        self::assertSame(2, self::coerceInt($this->db()->fetchOne('SELECT attempt FROM scheduled_jobs WHERE id = :id', ['id' => $jobId])), 'The next attempt.');
        self::assertSame([], $this->openItemsOf($jobId), 'The item closed with the decision.');
        self::assertSame([], $this->sentOf($jobId), 'Deciding to resend does not send.');

        $executor->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        $executor->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);

        self::assertSame('done', $this->statusOf($jobId));
        $sent = $this->sentOf($jobId);
        self::assertCount(1, $sent, 'The message goes out once.');
        self::assertSame($jobId . '/2', $sent[0]->getHeaders()->get('X-TPF Workbench-Job')?->getBodyAsString(), 'The job and the attempt are in a header of the message.');
        self::assertStringContainsString('job-' . $jobId . '-2@', $sent[0]->getHeaders()->get('Message-ID')?->getBodyAsString() ?? '', 'The message id carries them too.');

        try {
            $statuses->resolveDelivery($jobId, 'resend', 'again', $adminId, LookupService::TRANSACTION_BY_BY_USER);
            self::fail('Only a job that waits for a decision can be resolved.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_CONFLICT, $e->getCode());
            self::assertSame('not_delivery_unknown', $e->getData()['reason'] ?? null);
        }
    }

    public function testSentConfirmsTheDeliveryWithoutSendingAnything(): void
    {
        $jobId = $this->dueEmailJob('qa_unknown_sent');
        $this->leaveRunning($jobId);
        $this->staleTick();

        $this->service(ScheduledJobStatusService::class)->resolveDelivery($jobId, 'sent', 'Delivered.', (int) $this->admin()->getId(), LookupService::TRANSACTION_BY_BY_USER);

        self::assertSame('done', $this->statusOf($jobId));
        self::assertSame('delivery_confirmed', $this->db()->fetchOne('SELECT reason FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]));
        self::assertSame([], $this->sentOf($jobId), 'Nothing is sent: the message went out the first time.');
        self::assertSame([], $this->openItemsOf($jobId));
    }

    public function testAnUnknownOutcomeIsRefusedAndChangesNothing(): void
    {
        $jobId = $this->dueEmailJob('qa_unknown_invalid');
        $this->leaveRunning($jobId);
        $this->staleTick();

        try {
            $this->service(ScheduledJobStatusService::class)->resolveDelivery($jobId, 'maybe', 'x', (int) $this->admin()->getId(), LookupService::TRANSACTION_BY_BY_USER);
            self::fail('Expected 400');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
            self::assertSame('invalid_outcome', $e->getData()['reason'] ?? null);
        }
        self::assertSame('delivery_unknown', $this->statusOf($jobId));
        self::assertCount(1, $this->openItemsOf($jobId));
    }

    public function testAPluginQueuedSendJobWithoutAnActionIsListedAndResolvedWithTheRoutePermissionsAlone(): void
    {
        QaPlatformPluginFixture::install($this->em, $this->service(PluginCatalogueSynchronizer::class), $this->service(PluginCacheInvalidator::class));
        $queue = self::getContainer()->get('test.plugin_job_queue');
        self::assertInstanceOf(PluginJobQueueInterface::class, $queue);
        $jobId = $queue->queueNow(QaItemPluginFixture::PLUGIN_ID, QaPlatformPluginFixture::DELIVERY_JOB, [], (int) $this->qaUser()->getId());
        self::assertNull($this->db()->fetchOne('SELECT id_actions FROM scheduled_jobs WHERE id = :id', ['id' => $jobId]) ?: null, 'A job a plugin queues belongs to no action.');
        $this->leaveRunning($jobId);

        self::assertSame(1, $this->staleTick());

        self::assertSame('delivery_unknown', $this->statusOf($jobId), 'A plugin type whose handler declares that it delivers is treated like an email.');
        $items = $this->openItemsOf($jobId);
        self::assertCount(1, $items);
        self::assertNull($items[0]['id_actions']);

        $reader = $this->persona('delivery.plugin.reader', ['admin.scheduled_job.read']);
        $manager = $this->persona('delivery.plugin.manager', ['admin.scheduled_job.manage']);
        $readerId = (int) $reader['user']->getId();
        $managerId = (int) $manager['user']->getId();
        $this->em->clear();

        $this->actAs($readerId);
        $list = $this->service(AdminAttentionService::class)->list('open', 'delivery_unknown', true, 1, 50);
        $listed = array_map(static fn (array $item): mixed => $item['job_id'], $list['items']);
        self::assertContains($jobId, $listed, 'A holder of admin.scheduled_job.read sees the item with no action grants at all.');

        $this->actAs($managerId);
        $this->service(AdminScheduledJobService::class)->resolveDelivery($jobId, 'sent', 'Checked with the plugin vendor.');
        self::assertSame('done', $this->statusOf($jobId), 'admin.scheduled_job.manage alone decides a job that has no action.');
        $audit = $this->db()->fetchAssociative(
            "SELECT id_users, transaction_log FROM transactions WHERE table_name = 'scheduled_jobs' AND id_table_name = :id AND transaction_log LIKE :log ORDER BY id DESC LIMIT 1",
            ['id' => $jobId, 'log' => '%Delivery resolved: sent%'],
        );
        self::assertIsArray($audit, 'The audit row is written.');
        self::assertSame($managerId, self::coerceInt($audit['id_users']), 'It names the person who decided.');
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
}

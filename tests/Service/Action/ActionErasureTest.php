<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\AttentionItem;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Util\ActionConfig;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminScheduledJobListService;
use App\Service\CMS\Admin\AdminScheduledJobService;
use App\Service\CMS\Admin\AdminScheduledJobTransactionService;
use App\Service\CMS\Admin\AdminUserMembershipService;
use App\Service\CMS\DataTableService;
use App\Service\Core\AttentionService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobStatusService;
use App\Service\Core\UnfinishedJobService;
use App\Service\Core\UserDataCleanerService;
use App\Tests\Support\ClearsCacheServiceCategories;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * What planning recorded about a person or a table is erased with them, and the fact that a message existed stays
 * (contracts C4 and C20; steps 18 and 19; P3-A25, P3-A27, rev. 6 F357, rev. 7 F366).
 *
 * Erasing a user deletes the trigger logs, the assignments and the attention items about them and keeps the counts and the
 * position of every sequence. A job that quotes them but belongs to somebody else, or to nobody (an external mailbox), keeps
 * recipient, status, dates and action version, loses its texts, values and record reference and gets `redacted_at`; one that
 * is still queued is cancelled (`subject_erased`, `table_erased`). A job whose delivery nobody has decided yet stays waiting
 * for the decision, and a redacted job can no longer be sent again.
 */
#[Group('security')]
final class ActionErasureTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use ClearsCacheServiceCategories;

    private const SECRET = 'qa-secret-score-4711';
    private const MAILBOX = 'qa.external.mailbox@tpfwb.test';

    protected function tearDown(): void
    {
        $this->clearTouchedCacheCategories();
        parent::tearDown();
    }

    /**
     * One email job of the coordinator action: it quotes the participant's score, to the given mailbox.
     *
     * @param array<string, mixed>|null $schedule
     *
     * @return array<string, mixed>
     */
    private function quoteJob(string $key, string $to, ?array $schedule): array
    {
        return $this->emailJob($key, 'Score {{qa_score}}', 'The score is {{qa_score}}', $schedule, [], $to);
    }

    /**
     * An action whose jobs quote the score of the participant: one to a coordinator and one to an external mailbox, each
     * once to send now and once for later, and one to the participant themself.
     *
     * @return array{action: int, coordinator: User}
     */
    private function coordinatorAction(string $name): array
    {
        $coordinator = $this->participant($name . '.coordinator');
        $mail = (string) $coordinator->getEmail();
        $action = $this->action($name, $this->config([
            $this->block('qaerasecoordblock', [
                $this->quoteJob('qaerasecsent00001', $mail, self::immediately()),
                $this->quoteJob('qaerasecqueue0001', $mail, self::afterDays(3)),
                $this->quoteJob('qaeraseesent00001', self::MAILBOX, self::immediately()),
                $this->quoteJob('qaeraseequeue0001', self::MAILBOX, self::afterDays(3)),
                $this->emailJob('qaeraseself000001', 'Thanks', 'Thanks for your answer', self::afterDays(3)),
            ]),
        ]));

        return ['action' => (int) $action->getId(), 'coordinator' => $coordinator];
    }

    /** @return array<string, mixed> the job row of one job key of the action */
    private function jobOf(int $actionId, string $jobKey): array
    {
        foreach ($this->jobRows($actionId) as $row) {
            if (str_contains(self::asString($row['description'] ?? ''), $jobKey) || str_contains(self::asString($row['config'] ?? ''), $jobKey)) {
                return $row;
            }
        }
        self::fail('No job of the key ' . $jobKey);
    }

    /** Send the jobs that are due now (the tick does this) and return the ids of the jobs of the action by key. */
    private function sendDueJobs(int $actionId, string ...$jobKeys): void
    {
        foreach ($jobKeys as $key) {
            $this->runJob(self::coerceInt($this->jobOf($actionId, $key)['id']));
        }
    }

    private function withinTransaction(callable $erase): void
    {
        $this->em->beginTransaction();
        try {
            $erase();
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        }
        $this->em->clear();
    }

    private function eraseUser(User $user): void
    {
        $id = (int) $user->getId();
        $this->em->clear();
        $this->withinTransaction(fn () => $this->service(UserDataCleanerService::class)->removeData($id));
    }

    private function statusOf(int $jobId): string
    {
        return self::asString($this->db()->fetchOne(
            'SELECT lookup_code FROM lookups WHERE id = (SELECT id_job_status FROM scheduled_jobs WHERE id = :id)',
            ['id' => $jobId],
        ));
    }

    /** @return array<string, mixed> */
    private function rowOf(int $jobId): array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT sj.*, js.lookup_code AS status FROM scheduled_jobs sj JOIN lookups js ON js.id = sj.id_job_status WHERE sj.id = :id',
            ['id' => $jobId],
        );
        self::assertIsArray($row, 'The job is still there.');
        $result = [];
        foreach ($row as $column => $value) {
            $result[(string) $column] = $value;
        }

        return $result;
    }

    private function assertRedactedFact(int $jobId, string $status, ?string $reason, string $message): void
    {
        $row = $this->rowOf($jobId);
        self::assertSame($status, $row['status'], $message . ': the status');
        self::assertSame($reason, $row['reason'], $message . ': the reason');
        self::assertNotNull($row['redacted_at'], $message . ': redacted_at is set');
        self::assertNull($row['record_ref'], $message . ': no record reference');
        self::assertNull($row['id_data_rows'], $message . ': no record');
        self::assertNull($row['description'], $message . ': no description');
        self::assertStringNotContainsString(self::SECRET, self::asString($row['config']), $message . ': the quoted value is gone');
        self::assertSame(true, $this->json($row['config'])['redacted'] ?? null, $message . ': the config says it was redacted');
        self::assertNotNull($row['action_ref'], $message . ': the version of the action that planned it stays');
        self::assertNotNull($row['date_to_be_executed'], $message . ': the dates stay');

        // Its audit rows stay, without the snapshot of the content (user, 2026-11-29: "Scrub the snapshot").
        $logs = $this->db()->fetchFirstColumn(
            "SELECT transaction_log FROM transactions WHERE table_name = 'scheduled_jobs' AND id_table_name = :id",
            ['id' => $jobId],
        );
        self::assertNotEmpty($logs, $message . ': the audit rows of the job stay');
        $snapshots = 0;
        foreach ($logs as $log) {
            self::assertStringNotContainsString(self::SECRET, self::asString($log), $message . ': no audit row quotes the value');
            $entry = $this->json($log)['table_row_entry'] ?? null;
            if (is_array($entry)) {
                ++$snapshots;
                self::assertTrue($entry['redacted'] ?? false, $message . ': the snapshot says it was redacted');
                self::assertNull($entry['config'] ?? null, $message . ': the snapshot has no config');
                self::assertNull($entry['recordRef'] ?? null, $message . ': the snapshot names no record');
            }
        }
        self::assertGreaterThan(0, $snapshots, $message . ': the planning audit row with its snapshot is there');
    }

    public function testCleaningAUserRemovesWhatPlanningRecordedAboutThemAndKeepsTheCounts(): void
    {
        $actionId = $this->randomizedAction('qa_erase_counts', ['qaeraseblocka0001', 'qaeraseblockb0001', 'qaeraseblockc0001']);
        $erased = $this->participant('erase.counts.target');
        $kept = $this->participant('erase.counts.control');
        $this->saveRecord($erased);
        $this->saveRecord($kept);
        $this->service(AttentionService::class)->open(AttentionItem::KIND_MISSING_RECORD_DATE, ['action_id' => $actionId, 'user_id' => (int) $erased->getId()], ['reason' => 'missing_record_date']);
        $this->service(AttentionService::class)->open(AttentionItem::KIND_MISSING_RECORD_DATE, ['action_id' => $actionId, 'user_id' => (int) $kept->getId()], ['reason' => 'missing_record_date']);
        $erasedId = (int) $erased->getId();
        $keptId = (int) $kept->getId();

        $countBefore = self::coerceInt($this->db()->fetchOne('SELECT SUM(picked_count) FROM action_randomization_counts WHERE id_actions = :id', ['id' => $actionId]));
        $positionBefore = self::coerceInt($this->db()->fetchOne("SELECT position FROM action_random_sequences WHERE id_actions = :id AND sequence = 'real'", ['id' => $actionId]));
        self::assertSame(2, $countBefore);
        self::assertSame(2, $positionBefore);
        foreach ([$erasedId, $keptId] as $userId) {
            self::assertSame(1, self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM action_assignments WHERE id_users = :u', ['u' => $userId])));
            self::assertGreaterThanOrEqual(1, self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM action_trigger_logs WHERE id_users = :u', ['u' => $userId])));
        }

        $this->eraseUser($erased);

        foreach (['action_assignments', 'action_trigger_logs', 'attention_items'] as $table) {
            self::assertSame(0, self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE id_users = :u', ['u' => $erasedId])), $table . ' of the erased user are gone');
            self::assertGreaterThanOrEqual(1, self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE id_users = :u', ['u' => $keptId])), $table . ' of the other user stay');
        }
        self::assertSame(
            $countBefore,
            self::coerceInt($this->db()->fetchOne('SELECT SUM(picked_count) FROM action_randomization_counts WHERE id_actions = :id', ['id' => $actionId])),
            'The counts are statistics of the action: they keep what the draws added up to.',
        );
        self::assertSame(
            $positionBefore,
            self::coerceInt($this->db()->fetchOne("SELECT position FROM action_random_sequences WHERE id_actions = :id AND sequence = 'real'", ['id' => $actionId])),
            'The sequence keeps its position: nobody after the erased user gets their place.',
        );
    }

    public function testAJobQuotingTheUserForSomebodyElseKeepsItsFactsAndLosesItsText(): void
    {
        ['action' => $actionId, 'coordinator' => $coordinator] = $this->coordinatorAction('qa_erase_user');
        $participant = $this->participant('erase.user.participant');
        $this->saveRecord($participant, ['qa_score' => self::SECRET]);
        $this->sendDueJobs($actionId, 'qaerasecsent00001', 'qaeraseesent00001');
        $coordinatorId = (int) $coordinator->getId();

        $jobs = [];
        foreach (['qaerasecsent00001', 'qaerasecqueue0001', 'qaeraseesent00001', 'qaeraseequeue0001'] as $key) {
            $row = $this->jobOf($actionId, $key);
            $jobs[$key] = self::coerceInt($row['id']);
            self::assertStringContainsString(self::SECRET, self::asString($row['config']), $key . ' quotes the score before the erasure');
            self::assertNotNull($row['record_ref']);
        }
        self::assertSame('done', $this->statusOf($jobs['qaerasecsent00001']), 'The coordinator mail was sent.');
        self::assertSame('done', $this->statusOf($jobs['qaeraseesent00001']), 'The external mail was sent.');
        self::assertSame('queued', $this->statusOf($jobs['qaerasecqueue0001']));
        self::assertNull($this->jobOf($actionId, 'qaeraseesent00001')['id_users'], 'An external mailbox has no user.');
        $own = self::coerceInt($this->jobOf($actionId, 'qaeraseself000001')['id']);
        $before = [];
        foreach ($jobs as $key => $id) {
            $row = $this->rowOf($id);
            $before[$key] = ['due' => $row['date_to_be_executed'], 'executed' => $row['date_executed'], 'version' => $row['action_ref'], 'reason' => self::nullableString($row['reason'])];
        }

        $this->eraseUser($participant);

        // The job the participant owned goes with them (it is theirs).
        self::assertSame(0, self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM scheduled_jobs WHERE id = :id', ['id' => $own])));

        $this->assertRedactedFact($jobs['qaerasecsent00001'], 'done', $before['qaerasecsent00001']['reason'], 'coordinator, sent');
        $this->assertRedactedFact($jobs['qaeraseesent00001'], 'done', $before['qaeraseesent00001']['reason'], 'external mailbox, sent');
        $this->assertRedactedFact($jobs['qaerasecqueue0001'], 'deleted', 'subject_erased', 'coordinator, queued');
        $this->assertRedactedFact($jobs['qaeraseequeue0001'], 'deleted', 'subject_erased', 'external mailbox, queued');

        self::assertSame($coordinatorId, self::coerceInt($this->rowOf($jobs['qaerasecsent00001'])['id_users']), 'The coordinator is still the recipient of the sent job.');
        self::assertNull($this->rowOf($jobs['qaeraseesent00001'])['id_users']);
        foreach ($jobs as $key => $id) {
            self::assertEquals($before[$key]['due'], $this->rowOf($id)['date_to_be_executed'], $key . ': the due date stays');
            self::assertSame($before[$key]['version'], $this->rowOf($id)['action_ref'], $key . ': the action version stays');
        }
        self::assertEquals($before['qaerasecsent00001']['executed'], $this->rowOf($jobs['qaerasecsent00001'])['date_executed'], 'The date a sent job was executed stays.');
        self::assertSame(
            2,
            self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM scheduled_job_recipients WHERE recipient_email = :mail', ['mail' => self::MAILBOX])),
            'The mailbox the messages went to stays on the jobs: it is the fact, not the content.',
        );
    }

    public function testAJobFoundThroughTheSubjectOfAGroupJoinIsRedactedToo(): void
    {
        $group = (new GroupFactory($this->em))->createGroup('qa_erase_joined');
        $participant = $this->participant('erase.joined');
        $actionId = (int) $this->actionWithoutTable(
            'qa_erase_group_join',
            $this->config([$this->block('qaerasejoinblock', [$this->emailJob('qaerasejoinjob001', 'Joined', 'A participant joined', self::afterDays(2), [], self::MAILBOX)])]),
            'group_joined',
            ['group_ids' => [(int) $group->getId()]],
        )->getId();
        $this->service(AdminUserMembershipService::class)->addGroupsToUser((int) $this->admin()->getId(), (int) $participant->getId(), [(int) $group->getId()]);
        $this->em->clear();
        $job = $this->jobOf($actionId, 'qaerasejoinjob001');
        self::assertSame((int) $participant->getId(), self::coerceInt($job['id_subject_users']), 'The job is about the person who joined.');
        self::assertNull($job['record_ref'], 'A group trigger has no record: only the subject links the job to the person.');
        $jobId = self::coerceInt($job['id']);

        $this->eraseUser($participant);

        $row = $this->rowOf($jobId);
        self::assertSame('deleted', $row['status']);
        self::assertSame('subject_erased', $row['reason']);
        self::assertNotNull($row['redacted_at']);
        self::assertNull($row['id_subject_users']);
        self::assertNull($row['id_users']);
    }

    public function testErasingATableRedactsTheJobsAndStripsTheTriggerLogsOfItsRecords(): void
    {
        ['action' => $actionId, 'coordinator' => $coordinator] = $this->coordinatorAction('qa_erase_table');
        $judged = (int) $this->action('qa_erase_table_judged', $this->config(
            [$this->block('qaerasejudgedblk1', [$this->emailJob('qaerasejudgedjob1')])],
            [ActionConfig::CONDITION => '{"==":[{"var":"language"},99999]}'],
        ))->getId();
        $participant = $this->participant('erase.table.participant');
        $this->saveRecord($participant, ['qa_score' => self::SECRET]);
        $this->sendDueJobs($actionId, 'qaerasecsent00001', 'qaeraseesent00001');

        $jobs = [];
        $reasons = [];
        foreach (['qaerasecsent00001', 'qaerasecqueue0001', 'qaeraseesent00001', 'qaeraseequeue0001'] as $key) {
            $row = $this->jobOf($actionId, $key);
            $jobs[$key] = self::coerceInt($row['id']);
            $reasons[$key] = self::nullableString($this->rowOf($jobs[$key])['reason']);
            self::assertNotNull($row['id_data_rows']);
        }
        $judgedLog = $this->triggerLogRows($judged);
        self::assertCount(1, $judgedLog);
        self::assertNotNull($judgedLog[0]['record_ref']);
        self::assertArrayHasKey('inputs', $this->json($judgedLog[0]['outcome']), 'The condition was judged on values.');
        $plannedLog = $this->triggerLogRows($actionId);
        self::assertCount(1, $plannedLog);

        $this->actAs($this->admin());
        $tableId = $this->tableId();
        $shown = self::asString($this->db()->fetchOne("SELECT COALESCE(NULLIF(display_name, ''), name) FROM data_tables WHERE id = :id", ['id' => $tableId]));
        $answer = $this->service(DataTableService::class)->eraseDataTable($tableId, $shown);
        $this->em->clear();

        self::assertSame(6, $answer['jobs'], 'Every job made for a record is redacted whoever it goes to: the five of the action and the planning job of the trigger.');
        foreach ($this->planningJobRows() as $planning) {
            self::assertNotNull($this->rowOf(self::coerceInt($planning['id']))['redacted_at'], 'The planning job quoted the record too.');
        }
        $this->assertRedactedFact($jobs['qaerasecsent00001'], 'done', $reasons['qaerasecsent00001'], 'coordinator, sent');
        $this->assertRedactedFact($jobs['qaeraseesent00001'], 'done', $reasons['qaeraseesent00001'], 'external mailbox, sent');
        $this->assertRedactedFact($jobs['qaerasecqueue0001'], 'deleted', 'table_erased', 'coordinator, queued');
        $this->assertRedactedFact($jobs['qaeraseequeue0001'], 'deleted', 'table_erased', 'external mailbox, queued');
        self::assertSame((int) $coordinator->getId(), self::coerceInt($this->rowOf($jobs['qaerasecsent00001'])['id_users']), 'The recipient stays.');

        $after = $this->triggerLogRows($judged);
        self::assertCount(1, $after, 'The log of the trigger stays.');
        self::assertNull($after[0]['record_ref'], 'It no longer names the record.');
        $outcome = $this->json($after[0]['outcome']);
        self::assertFalse($outcome['planned'], 'It still says that nothing was planned,');
        self::assertSame('condition_false', $outcome['reason'], 'and why,');
        self::assertArrayNotHasKey('inputs', $outcome, 'but not the values the condition was judged on.');
        $afterPlanned = $this->triggerLogRows($actionId);
        self::assertNull($afterPlanned[0]['record_ref']);
        self::assertTrue($this->json($afterPlanned[0]['outcome'])['planned']);
    }

    /**
     * F387: the admin reads job lists, details and transactions through the cache; after a table erase they must not
     * keep showing what the erase removed.
     */
    public function testAfterATableEraseTheCachedJobViewsNoLongerShowTheErasedValues(): void
    {
        ['action' => $actionId] = $this->coordinatorAction('qa_erase_table_cached');
        $participant = $this->participant('erase.table.cached.participant');
        $this->saveRecord($participant, ['qa_score' => self::SECRET]);
        $this->sendDueJobs($actionId, 'qaerasecsent00001');
        $sent = self::coerceInt($this->jobOf($actionId, 'qaerasecsent00001')['id']);
        $queued = self::coerceInt($this->jobOf($actionId, 'qaerasecqueue0001')['id']);

        $this->actAs($this->admin());
        $this->touchCacheCategory(CacheService::CATEGORY_SCHEDULED_JOBS, CacheService::CATEGORY_DATA_TABLES, CacheService::CATEGORY_ACTIONS);
        $jobs = $this->service(AdminScheduledJobService::class);
        $jobTransactions = $this->service(AdminScheduledJobTransactionService::class);
        $jobList = $this->service(AdminScheduledJobListService::class);
        $views = static fn (int $id): string => (string) json_encode([
            $jobs->getScheduledJobById($id),
            $jobTransactions->getJobTransactions($id),
        ]);
        $list = static fn (): string => (string) json_encode($jobList->getScheduledJobs(['actionId' => $actionId], 1, 50));
        foreach ([$sent, $queued] as $id) {
            self::assertStringContainsString(self::SECRET, $views($id), 'The cached view of job ' . $id . ' quotes the score before the erase.');
        }
        $list();

        $tableId = $this->tableId();
        $shown = self::asString($this->db()->fetchOne("SELECT COALESCE(NULLIF(display_name, ''), name) FROM data_tables WHERE id = :id", ['id' => $tableId]));
        $this->service(DataTableService::class)->eraseDataTable($tableId, $shown);
        $this->em->clear();

        foreach ([$sent, $queued] as $id) {
            $view = $views($id);
            self::assertStringNotContainsString(self::SECRET, $view, 'Job ' . $id . ': detail and transactions no longer quote the erased value.');
            self::assertNotNull($jobs->getScheduledJobById($id)['redacted_at'] ?? null, 'Job ' . $id . ': the detail says it was redacted.');
        }
        self::assertStringNotContainsString(self::SECRET, $list(), 'The cached job list no longer quotes the erased value.');
    }

    public function testAJobWaitingForADeliveryDecisionIsRedactedButKeepsWaitingAndCannotBeSentAgain(): void
    {
        ['action' => $actionId] = $this->coordinatorAction('qa_erase_unknown');
        $participant = $this->participant('erase.unknown.participant');
        $this->saveRecord($participant, ['qa_score' => self::SECRET]);
        $jobId = self::coerceInt($this->jobOf($actionId, 'qaeraseesent00001')['id']);
        // The send started and the process died: the job stays "running" past the limit and the tick marks it.
        $this->db()->executeStatement(
            "UPDATE scheduled_jobs SET id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'running'), date_started = :started WHERE id = :id",
            ['started' => gmdate('Y-m-d H:i:s', time() - 7200), 'id' => $jobId],
        );
        self::assertSame(1, $this->service(UnfinishedJobService::class)->markStaleRunningJobs(600));
        self::assertSame('delivery_unknown', $this->statusOf($jobId));

        $this->eraseUser($participant);
        $sentBefore = $this->sentMessages();

        self::assertSame('delivery_unknown', $this->statusOf($jobId), 'Nobody decided yet: the job keeps waiting for the decision.');
        self::assertNotNull($this->rowOf($jobId)['redacted_at']);
        $statuses = $this->service(ScheduledJobStatusService::class);

        try {
            $statuses->resolveDelivery($jobId, 'resend', 'try again', (int) $this->admin()->getId(), LookupService::TRANSACTION_BY_BY_USER);
            self::fail('A redacted job cannot be sent again.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_CONFLICT, $e->getCode());
            self::assertSame('job_redacted', $e->getData()['reason'] ?? null);
        }
        self::assertSame('delivery_unknown', $this->statusOf($jobId), 'The refusal changed nothing.');
        self::assertSame($sentBefore, $this->sentMessages(), 'Nothing was sent.');

        $statuses->resolveDelivery($jobId, 'sent', 'The coordinator confirmed it arrived.', (int) $this->admin()->getId(), LookupService::TRANSACTION_BY_BY_USER);
        self::assertSame('done', $this->statusOf($jobId), 'Somebody who knows it was delivered can still say so.');
    }

    /** How many messages of jobs really left so far (a queued copy of the same message is not counted). */
    private function sentMessages(): int
    {
        $count = 0;
        foreach (self::getMailerEvents() as $event) {
            if (!$event->isQueued() && $event->getMessage() instanceof Email && $event->getMessage()->getHeaders()->has('X-TPF Workbench-Job')) {
                ++$count;
            }
        }

        return $count;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}

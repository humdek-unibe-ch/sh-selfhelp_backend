<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\Action\ActionKeyService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an edit of an action does to the jobs that are already planned (contract C5, P3-A1).
 *
 * Pinned behaviour: an edit or a delete with queued jobs and no decision answers 409 and writes nothing; `keep` leaves the
 * jobs on the version they were planned from; `cancel` marks them deleted with a reason; `apply_text` renders the new texts
 * into the jobs, changes nothing else, and keeps the old `action_ref` while noting the version of the texts; `apply_text`
 * is refused with 400 when the edit changed more than texts (a table change, a schedule change).
 */
final class ActionVersionQueuedJobsTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private const BLOCK = 'qaversionblock001';
    private const JOB = 'qaversionjob00001';

    /** An action made through the admin service (so it has its first version and its texts), and one queued job. */
    private function actionWithOneQueuedJob(string $name): int
    {
        $created = $this->asAdmin()->createAction([
            'name' => $name,
            'id_action_trigger_types' => $this->triggerTypeId('finished'),
            'id_data_tables' => $this->tableId(),
            'config' => $this->config([$this->block(self::BLOCK, [$this->keyedEmailJob(self::BLOCK, self::JOB)])]),
            'translations' => $this->texts(self::BLOCK, self::JOB, 'Subject v1', 'Body v1'),
        ]);
        $actionId = self::coerceInt($created['id']);

        $this->saveRecord($this->qaUser());
        self::assertCount(1, $this->jobRows($actionId, 'queued'), 'The save queued the job.');

        return $actionId;
    }

    private function currentVersion(int $actionId): int
    {
        return self::coerceInt($this->db()->fetchOne('SELECT MAX(version) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :id', ['kind' => 'action', 'id' => $actionId]));
    }

    private function storedSubject(int $actionId): string
    {
        return self::coerceString($this->db()->fetchOne(
            "SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'action'") . " AND owner_id = :id AND text_key = :key",
            ['id' => $actionId, 'key' => ActionKeyService::textKey(self::BLOCK, self::JOB, null, 'subject')],
        ));
    }

    /** @return array<string, mixed> */
    private function onlyJob(int $actionId): array
    {
        $jobs = $this->jobRows($actionId);
        self::assertCount(1, $jobs);

        return $jobs[0];
    }

    /** @param array<string, mixed> $job a row of {@see self::jobRows()} */
    private function jobSubject(array $job): string
    {
        $email = $this->json($job['config'])['email'] ?? null;
        self::assertIsArray($email);

        return self::asString($email['subject'] ?? null);
    }

    private function expectRefusal(callable $call, int $status, string $message): ServiceException
    {
        try {
            $call();
        } catch (ServiceException $e) {
            self::assertSame($status, $e->getCode());
            self::assertSame($message, $e->getMessage());

            return $e;
        }
        self::fail('Expected ServiceException "' . $message . '"');
    }

    public function testAnEditWithQueuedJobsAndNoDecisionAnswers409AndWritesNothing(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_decision');
        $version = $this->currentVersion($actionId);

        $error = $this->expectRefusal(
            fn () => $this->asAdmin()->updateAction($actionId, ['translations' => $this->texts(self::BLOCK, self::JOB, 'Subject v2', 'Body v2')]),
            Response::HTTP_CONFLICT,
            'queued_jobs_decision_required',
        );

        self::assertSame(1, $error->getData()['queued_count'] ?? null);
        self::assertTrue($error->getData()['apply_text_possible'] ?? null, 'A change of texts only can be applied to the queued jobs.');
        self::assertSame($version, $this->currentVersion($actionId), 'Nothing is written without an answer: no version.');
        self::assertSame('Subject v1', $this->storedSubject($actionId), 'The text of the action is unchanged.');
        self::assertSame('queued', $this->onlyJob($actionId)['status']);
    }

    public function testKeepLeavesTheQueuedJobsOnTheVersionTheyWerePlannedFrom(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_keep');
        $planned = $this->currentVersion($actionId);

        $this->asAdmin()->updateAction($actionId, ['queued_jobs' => 'keep', 'translations' => $this->texts(self::BLOCK, self::JOB, 'Subject v2', 'Body v2')]);

        self::assertSame($planned + 1, $this->currentVersion($actionId), 'The edit is a version.');
        self::assertSame('Subject v2', $this->storedSubject($actionId));
        $job = $this->onlyJob($actionId);
        self::assertSame('queued', $job['status']);
        self::assertSame(sprintf('action:%d@v%d', $actionId, $planned), $job['action_ref'], 'The job stays on the version it was planned from.');
        self::assertSame('Subject v1', $this->jobSubject($job), 'It keeps the text it was planned with.');
    }

    public function testCancelMarksTheQueuedJobsDeletedWithAReason(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_cancel');

        $this->asAdmin()->updateAction($actionId, ['queued_jobs' => 'cancel', 'translations' => $this->texts(self::BLOCK, self::JOB, 'Subject v2', 'Body v2')]);

        $job = $this->onlyJob($actionId);
        self::assertSame('deleted', $job['status'], 'A cancelled job is marked deleted, not removed (rule 5.6c).');
        self::assertSame('action_changed', $job['reason']);
        self::assertSame([], $this->jobRows($actionId, 'queued'));
    }

    public function testApplyTextRendersTheNewTextsAndChangesNothingElse(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_apply');
        $planned = $this->currentVersion($actionId);
        $before = $this->onlyJob($actionId);

        $this->asAdmin()->updateAction($actionId, ['queued_jobs' => 'apply_text', 'translations' => $this->texts(self::BLOCK, self::JOB, 'Subject v2', 'Body v2')]);

        $after = $this->onlyJob($actionId);
        self::assertSame('queued', $after['status']);
        self::assertSame('Subject v2', $this->jobSubject($after), 'The new text is in the job.');
        self::assertSame($before['date_to_be_executed'], $after['date_to_be_executed'], 'The date stays.');
        self::assertSame($before['id_users'], $after['id_users'], 'The recipient stays.');
        self::assertSame($before['position'], $after['position']);
        self::assertSame($before['arm'], $after['arm']);
        self::assertSame(sprintf('action:%d@v%d', $actionId, $planned), $after['action_ref'], 'The old version is still recorded as the one the job was planned from.');
        self::assertSame(sprintf('action:%d@v%d', $actionId, $planned + 1), $this->json($after['config'])['text_ref'] ?? null, 'The version of the texts is recorded too.');

        $audit = $this->db()->fetchFirstColumn(
            "SELECT t.transaction_log FROM transactions t WHERE t.table_name = 'scheduled_jobs' AND t.id_table_name = :job ORDER BY t.id",
            ['job' => $after['id']],
        );
        $applied = array_values(array_filter($audit, static fn ($line): bool => is_string($line) && str_contains($line, 'Texts applied')));
        self::assertCount(1, $applied, 'The job audit records the change.');
        self::assertStringContainsString(sprintf('action:%d@v%d', $actionId, $planned + 1), $applied[0]);
        self::assertStringContainsString(sprintf('action:%d@v%d', $actionId, $planned), $applied[0]);
    }

    public function testApplyTextAfterAScheduleChangeAnswers400AndWritesNothing(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_apply_schedule');
        $version = $this->currentVersion($actionId);

        $this->expectRefusal(
            fn () => $this->asAdmin()->updateAction($actionId, [
                'queued_jobs' => 'apply_text',
                'config' => $this->config([$this->block(self::BLOCK, [$this->keyedEmailJob(self::BLOCK, self::JOB, self::afterDays(3))])]),
            ]),
            Response::HTTP_BAD_REQUEST,
            'apply_text_not_possible',
        );

        self::assertSame($version, $this->currentVersion($actionId), 'The refused edit wrote no version.');
        self::assertSame('queued', $this->onlyJob($actionId)['status']);
    }

    public function testApplyTextAfterATableChangeAnswers400AndWritesNothing(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_apply_table');
        $version = $this->currentVersion($actionId);
        $otherTable = $this->tableId('qa_plan_table_other');

        $this->expectRefusal(
            fn () => $this->asAdmin()->updateAction($actionId, [
                'queued_jobs' => 'apply_text',
                'id_data_tables' => $otherTable,
                'translations' => $this->texts(self::BLOCK, self::JOB, 'Subject v2', 'Body v2'),
            ]),
            Response::HTTP_BAD_REQUEST,
            'apply_text_not_possible',
        );

        self::assertSame($version, $this->currentVersion($actionId));
        self::assertSame('Subject v1', $this->storedSubject($actionId));
    }

    public function testTheSameEditAsksAgainWhenTheTableChangeMakesApplyTextImpossible(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_table_ask');
        $otherTable = $this->tableId('qa_plan_table_other');

        $error = $this->expectRefusal(
            fn () => $this->asAdmin()->updateAction($actionId, ['id_data_tables' => $otherTable]),
            Response::HTTP_CONFLICT,
            'queued_jobs_decision_required',
        );
        self::assertFalse($error->getData()['apply_text_possible'] ?? null, 'After a table change the answer offers no apply_text.');
    }

    public function testADeleteWithQueuedJobsAsksAndAppliesTheAnswer(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_delete_keep');

        $error = $this->expectRefusal(fn () => $this->asAdmin()->deleteAction($actionId), Response::HTTP_CONFLICT, 'queued_jobs_decision_required');
        self::assertSame(1, $error->getData()['queued_count'] ?? null);
        self::assertFalse($error->getData()['apply_text_possible'] ?? null, 'A delete has no new text to apply.');
        $this->expectRefusal(fn () => $this->asAdmin()->deleteAction($actionId, 'apply_text'), Response::HTTP_BAD_REQUEST, 'apply_text_not_possible');
        self::assertNull($this->db()->fetchOne('SELECT deleted_at FROM actions WHERE id = :id', ['id' => $actionId]) ?: null, 'Nothing was marked deleted.');

        self::assertTrue($this->asAdmin()->deleteAction($actionId, 'keep'));
        self::assertNotNull($this->db()->fetchOne('SELECT deleted_at FROM actions WHERE id = :id', ['id' => $actionId]), 'The action is marked deleted.');
        self::assertSame('queued', $this->onlyJob($actionId)['status'], '`keep` leaves the jobs queued.');
    }

    public function testADeleteWithCancelCancelsTheQueuedJobs(): void
    {
        $actionId = $this->actionWithOneQueuedJob('qa_queued_delete_cancel');

        self::assertTrue($this->asAdmin()->deleteAction($actionId, 'cancel'));

        $job = $this->onlyJob($actionId);
        self::assertSame('deleted', $job['status']);
        self::assertSame('action_changed', $job['reason']);
    }

    public function testAnActionWithoutQueuedJobsNeedsNoDecision(): void
    {
        $actionId = (int) $this->action('qa_queued_none', $this->config([$this->block(self::BLOCK, [$this->emailJob(self::JOB)])]))->getId();

        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_queued_none_renamed']);
        self::assertTrue($this->asAdmin()->deleteAction($actionId));
    }
}

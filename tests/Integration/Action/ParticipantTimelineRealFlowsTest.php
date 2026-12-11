<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Action;

use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Util\ActionConfig;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobEraser;
use App\Service\Core\ScheduledJobStatusService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use App\Tests\Support\ReadsTimelinePages;

/**
 * The participant timeline over what the real planner, runner and editors write (contract C7, P4-A3): a timeline that
 * only reads rows a test inserted would not notice a writer that changes a sentence of its journal or a column it fills.
 *
 * Pinned behaviour, each through the code that does it in production: a save plans a job and its reminder and the chain
 * record → job → reminder is linked; a run ends a job as sent or skipped; a job that a person cancelled, that a stop rule
 * ended, or that an erasure cancelled is a `job_cancelled` line (the writers of these paths each leave a journal line
 * the timeline recognises: a changed sentence fails here); texts applied to a queued job are a `job_converted` line; an
 * action whose condition was not met is a `trigger_skipped` line with its reason.
 */
final class ParticipantTimelineRealFlowsTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use ReadsTimelinePages;

    private const BLOCK = 'qatlflowblock001';
    private const JOB = 'qatlflowjob00001';

    // -- a plan ---------------------------------------------------------------------------------------------------------

    public function testARealPlanIsLinkedFromTheRecordToItsJobAndItsReminder(): void
    {
        $job = $this->emailJob(self::JOB, 'Parent subject', 'Parent body', self::afterDays(2), [ActionConfig::REMINDERS => [$this->reminder()]]);
        $action = $this->action('qa_tl_flow_plan', $this->config([$this->block(self::BLOCK, [$job])]));
        $actionId = (int) $action->getId();
        $user = $this->participant('tl.flow.plan');

        $recordId = $this->saveRecord($user);

        [$parent, $reminder] = $this->parentAndReminder($actionId);
        $page = $this->timeline($user);
        $record = sprintf('record:%d@v1', $recordId);
        $parentPlanned = sprintf('job:%d:planned', $parent);
        $reminderPlanned = sprintf('job:%d:planned', $reminder);

        self::assertEqualsCanonicalizing([$reminderPlanned, $parentPlanned, $record], $this->ids($page), 'The record, the job and its reminder: the planning step is no line.');
        $this->assertNewestFirst($page);
        self::assertSame(['causes' => [$parentPlanned]], $this->linksOf($this->event($page, $record)), 'The record names the job it planned; the reminder belongs to its job.');
        self::assertSame(['caused_by' => $record, 'causes' => [$reminderPlanned]], $this->linksOf($this->event($page, $parentPlanned)));
        self::assertSame(['caused_by' => $parentPlanned], $this->linksOf($this->event($page, $reminderPlanned)), 'A reminder is caused by its parent job.');

        $planned = $this->event($page, $parentPlanned);
        $refs = self::asArray($planned['refs'] ?? null);
        self::assertSame($record, $refs['record_ref'] ?? null, 'The job keeps the record version that planned it.');
        self::assertSame(sprintf('action:%d@v1', $actionId), $refs['action_ref'] ?? null);
        self::assertIsInt($refs['trigger_log_id'] ?? null, 'The job names the trigger log that planned it.');
        self::assertSame($actionId, $refs['action_id'] ?? null);
        self::assertFalse(self::asArray(self::asArray($planned['detail'] ?? null)['job'] ?? null)['reminder'] ?? null);
        self::assertTrue(self::asArray(self::asArray($this->event($page, $reminderPlanned)['detail'] ?? null)['job'] ?? null)['reminder'] ?? null);
        self::assertSame('Planned the email "qa_job_' . self::JOB . '"', $planned['title'] ?? null, 'The job is named by its description, the name of the job in the action.');
    }

    public function testARunEndsAJobAsSentOrSkippedAndTheEndPointsAtThePlanning(): void
    {
        $sentAction = $this->action('qa_tl_flow_sent', $this->config([$this->block(self::BLOCK, [$this->emailJob(self::JOB)])]));
        $skipAction = $this->action('qa_tl_flow_skipped', $this->config(
            [$this->block('qatlflowblock002', [$this->emailJob('qatlflowjob00002')])],
            [ActionConfig::STOP_RULES => [['kind' => ActionConfig::STOP_RULE_DATE, 'at' => '2020-01-01 00:00:00']]],
        ));
        $user = $this->participant('tl.flow.run');
        $this->saveRecord($user);

        $sentJob = self::coerceInt($this->jobRows((int) $sentAction->getId())[0]['id']);
        $skippedJob = self::coerceInt($this->jobRows((int) $skipAction->getId())[0]['id']);
        $this->runJob($sentJob);
        $this->runJob($skippedJob);

        $page = $this->timeline($user);
        $sent = $this->event($page, sprintf('job:%d:sent', $sentJob));
        self::assertSame('job_sent', $sent['kind'] ?? null);
        self::assertSame(['caused_by' => sprintf('job:%d:planned', $sentJob)], $this->linksOf($sent));
        self::assertSame('job', self::asArray($sent['actor'] ?? null)['kind'] ?? null);
        self::assertStringStartsWith('Sent the email', self::asString($sent['title'] ?? null));

        $skipped = $this->event($page, sprintf('job:%d:skipped', $skippedJob));
        self::assertSame('job_skipped', $skipped['kind'] ?? null);
        self::assertStringEndsWith('(stopped)', self::asString($skipped['title'] ?? null), 'A job a stop rule ended says so.');
        self::assertSame(['caused_by' => sprintf('job:%d:planned', $skippedJob)], $this->linksOf($skipped));
        $this->assertNoEvent($page, sprintf('job:%d:cancelled', $skippedJob));
    }

    // -- jobs that were cancelled ---------------------------------------------------------------------------------------

    public function testACancelThroughEachPathThatEndsAJobIsACancelEvent(): void
    {
        $stopTable = $this->tableId('qa_tl_flow_stop_table');
        $action = $this->action('qa_tl_flow_cancel', $this->config(
            [$this->block(self::BLOCK, [$this->emailJob(self::JOB)])],
            [ActionConfig::STOP_RULES => [['kind' => ActionConfig::STOP_RULE_FORM_FINISHED, 'data_table_id' => $stopTable]]],
        ));
        $actionId = (int) $action->getId();
        $user = $this->participant('tl.flow.cancel');
        foreach (range(1, 3) as $ignored) {
            $this->saveRecord($user);
        }
        $jobs = array_map(static fn (array $row): int => self::coerceInt($row['id']), $this->jobRows($actionId, 'queued'));
        self::assertCount(3, $jobs);
        [$byCancel, $byDelete, $byStopRule] = $jobs;

        // A person cancels one job and removes another; the stop rule ends the third (the participant finishes the named form).
        $this->actAs($this->admin());
        $statuses = $this->service(ScheduledJobStatusService::class);
        self::assertTrue($statuses->cancelJob($byCancel, LookupService::TRANSACTION_BY_BY_USER));
        self::assertTrue($statuses->deleteJob($byDelete, LookupService::TRANSACTION_BY_BY_USER));
        $this->em->clear();
        $this->saveRecord($user, ['qa_answer' => 'done'], 'qa_tl_flow_stop_table');
        self::assertSame('deleted', $this->statusOf($byStopRule), 'The stop rule ended the one job that was still queued.');

        $page = $this->timeline($user);
        $adminId = (int) $this->admin()->getId();

        $cancelled = $this->event($page, sprintf('job:%d:cancelled', $byCancel));
        self::assertSame('job_cancelled', $cancelled['kind'] ?? null);
        self::assertStringStartsWith('Cancelled the email', self::asString($cancelled['title'] ?? null));
        self::assertSame($adminId, self::asArray($cancelled['actor'] ?? null)['user_id'] ?? null, 'The line names the person who cancelled the job.');
        self::assertSame('user', self::asArray($cancelled['actor'] ?? null)['kind'] ?? null);
        self::assertSame(['caused_by' => sprintf('job:%d:planned', $byCancel)], $this->linksOf($cancelled));

        $removed = $this->event($page, sprintf('job:%d:cancelled', $byDelete));
        self::assertStringStartsWith('Removed the email', self::asString($removed['title'] ?? null));
        self::assertSame($adminId, self::asArray($removed['actor'] ?? null)['user_id'] ?? null);

        $stopped = $this->event($page, sprintf('job:%d:cancelled', $byStopRule));
        self::assertStringStartsWith('Removed the email', self::asString($stopped['title'] ?? null));
        self::assertSame('stopped', self::asArray(self::asArray($stopped['detail'] ?? null)['job'] ?? null)['reason'] ?? null, 'The line says why: a stop rule.');

        self::assertCount(3, $this->ofKind($page, 'job_cancelled'), 'One cancel line per cancelled job, none for the jobs that were not cancelled.');
    }

    public function testAJobMarkedDeletedWithoutAJournalLineHasNoMomentAndIsNoCancelEvent(): void
    {
        $action = $this->action('qa_tl_flow_silent', $this->config([$this->block(self::BLOCK, [$this->emailJob(self::JOB)])]));
        $user = $this->participant('tl.flow.silent');
        $this->saveRecord($user);
        $jobId = self::coerceInt($this->jobRows((int) $action->getId())[0]['id']);

        $this->db()->executeStatement(
            'UPDATE scheduled_jobs SET id_job_status = (SELECT id FROM lookups WHERE type_code = :type AND lookup_code = :code) WHERE id = :id',
            ['type' => LookupService::SCHEDULED_JOBS_STATUS, 'code' => LookupService::SCHEDULED_JOBS_STATUS_DELETED, 'id' => $jobId],
        );

        $page = $this->timeline($user);
        $this->assertNoEvent($page, sprintf('job:%d:cancelled', $jobId));
        self::assertSame('job_planned', $this->event($page, sprintf('job:%d:planned', $jobId))['kind'] ?? null, 'The planning is still on the timeline.');
    }

    public function testAnErasureThatCancelsAQueuedJobIsACancelEventAtTheTimeOfTheErasure(): void
    {
        $action = $this->action('qa_tl_flow_erase', $this->config([$this->block(self::BLOCK, [$this->emailJob(self::JOB)])]));
        $actionId = (int) $action->getId();
        $user = $this->participant('tl.flow.erase');
        $this->saveRecord($user);
        $jobId = self::coerceInt($this->jobRows($actionId)[0]['id']);

        $outcome = $this->service(ScheduledJobEraser::class)->redactForRecordsOfTable($this->tableId(), new \DateTimeImmutable('2026-03-05 12:00:00', new \DateTimeZone('UTC')));
        self::assertGreaterThanOrEqual(1, $outcome['redacted'], 'The job made for the record is redacted.');
        self::assertGreaterThanOrEqual(1, $outcome['cancelled'], 'It was queued: the erasure cancelled it.');
        $this->em->clear();

        $page = $this->timeline($user);
        $cancelled = $this->event($page, sprintf('job:%d:cancelled', $jobId));
        self::assertSame('2026-03-05T12:00:00+00:00', $cancelled['at'] ?? null, 'An erasure writes no journal line: the time of the redaction places the line.');
        self::assertSame('system', self::asArray($cancelled['actor'] ?? null)['kind'] ?? null, 'Nobody is named: the erasure did it.');
        $job = self::asArray(self::asArray($cancelled['detail'] ?? null)['job'] ?? null);
        self::assertTrue($job['redacted'] ?? null);
        self::assertSame(ScheduledJobEraser::REASON_TABLE_ERASED, $job['reason'] ?? null);
        self::assertSame('Removed the email', $cancelled['title'] ?? null, 'The description was erased with the content, the title carries none.');
        self::assertSame('Planned the email', $this->event($page, sprintf('job:%d:planned', $jobId))['title'] ?? null);
    }

    // -- texts applied to a queued job ----------------------------------------------------------------------------------

    public function testApplyingTheTextsOfANewerVersionIsAConvertEvent(): void
    {
        $created = $this->asAdmin()->createAction([
            'name' => 'qa_tl_flow_convert',
            'id_action_trigger_types' => $this->triggerTypeId('finished'),
            'id_data_tables' => $this->tableId(),
            'config' => $this->config([$this->block(self::BLOCK, [$this->keyedEmailJob(self::BLOCK, self::JOB)])]),
            'translations' => $this->texts(self::BLOCK, self::JOB, 'Subject v1', 'Body v1'),
        ]);
        $actionId = self::coerceInt($created['id']);
        $user = $this->participant('tl.flow.convert');
        $this->saveRecord($user);
        $jobId = self::coerceInt($this->jobRows($actionId, 'queued')[0]['id']);
        $planned = self::coerceInt($this->db()->fetchOne('SELECT MAX(version) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :id', ['kind' => 'action', 'id' => $actionId]));

        $this->asAdmin()->updateAction($actionId, ['queued_jobs' => 'apply_text', 'translations' => $this->texts(self::BLOCK, self::JOB, 'Subject v2', 'Body v2')]);

        $page = $this->timeline($user);
        $converted = $this->ofKind($page, 'job_converted');
        self::assertCount(1, $converted, 'The job had its texts brought to the new version once.');
        $event = $converted[0];
        self::assertMatchesRegularExpression(sprintf('/^job:%d:converted:\d+$/', $jobId), self::asString($event['id'] ?? null));
        self::assertSame(['caused_by' => sprintf('job:%d:planned', $jobId)], $this->linksOf($event));
        self::assertSame((int) $this->admin()->getId(), self::asArray($event['actor'] ?? null)['user_id'] ?? null, 'The editor who chose it.');
        self::assertSame(
            ['applied_from' => sprintf('action:%d@v%d', $actionId, $planned + 1), 'job_planned_from' => sprintf('action:%d@v%d', $actionId, $planned)],
            self::asArray($event['detail'] ?? null)['texts'] ?? null,
            'The line names the version the texts came from and the version the job was planned from.',
        );
        self::assertSame('queued', self::asArray(self::asArray($event['detail'] ?? null)['job'] ?? null)['status'] ?? null, 'The job is still queued: only its texts changed.');
    }

    // -- a plan that planned nothing ------------------------------------------------------------------------------------

    public function testAnActionWhoseConditionWasNotMetIsASkipWithItsReasonAndItsRecord(): void
    {
        $action = $this->action('qa_tl_flow_condition', $this->config(
            [$this->block(self::BLOCK, [$this->emailJob(self::JOB)])],
            [ActionConfig::CONDITION => '{"==":[{"var":"language"},99999]}'],
        ));
        $actionId = (int) $action->getId();
        $user = $this->participant('tl.flow.condition');

        $recordId = $this->saveRecord($user);

        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs);
        $skip = sprintf('trigger_log:%d:skipped', self::coerceInt($logs[0]['id']));
        $record = sprintf('record:%d@v1', $recordId);

        $page = $this->timeline($user);
        self::assertEqualsCanonicalizing([$skip, $record], $this->ids($page));
        $this->assertNewestFirst($page);
        $event = $this->event($page, $skip);
        self::assertSame('trigger_skipped', $event['kind'] ?? null);
        self::assertSame('The action "qa_tl_flow_condition" planned nothing: its condition was not met', $event['title'] ?? null);
        self::assertSame(['caused_by' => $record], $this->linksOf($event), 'The skip is caused by the record version that fired the action.');
        self::assertSame(['causes' => [$skip]], $this->linksOf($this->event($page, $record)));
        $detail = self::asArray($event['detail'] ?? null);
        self::assertSame('condition_false', $detail['reason'] ?? null);
        self::assertSame('finished', $detail['trigger'] ?? null);
        self::assertStringNotContainsString('99999', (string) json_encode($page), 'The values a condition was judged on stay in the trigger log of the action.');
    }

    public function testAPausedActionLeavesASkipThatSaysItWasPaused(): void
    {
        $action = $this->action('qa_tl_flow_paused', $this->config([$this->block(self::BLOCK, [$this->emailJob(self::JOB)])]));
        $actionId = (int) $action->getId();
        $this->asAdmin()->pauseAction($actionId);
        $user = $this->participant('tl.flow.paused');

        $this->saveRecord($user);

        $page = $this->timeline($user);
        $skips = $this->ofKind($page, 'trigger_skipped');
        self::assertCount(1, $skips);
        self::assertSame('The action "qa_tl_flow_paused" planned nothing: the action was paused', $skips[0]['title'] ?? null);
    }

    // -- helpers --------------------------------------------------------------------------------------------------------

    /**
     * The timeline of a participant as the superuser reads it, in the shape a client receives.
     *
     * @return array<string, mixed>
     */
    private function timeline(User $participant): array
    {
        return $this->timelinePage($this->admin(), $participant);
    }

    /**
     * The id of the parent job and the id of its reminder, from the link rows the planner wrote.
     *
     * @return array{0: int, 1: int}
     */
    private function parentAndReminder(int $actionId): array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT r.id_parent_scheduled_jobs AS parent_id, r.id_scheduled_jobs AS reminder_id FROM scheduled_job_reminders r'
            . ' JOIN scheduled_jobs j ON j.id = r.id_scheduled_jobs WHERE j.id_actions = :action',
            ['action' => $actionId],
        );
        self::assertIsArray($row, 'The planner linked the reminder to its parent job.');

        return [self::coerceInt($row['parent_id']), self::coerceInt($row['reminder_id'])];
    }

    private function statusOf(int $jobId): string
    {
        return self::coerceString($this->db()->fetchOne(
            'SELECT js.lookup_code FROM scheduled_jobs j JOIN lookups js ON js.id = j.id_job_status WHERE j.id = :id',
            ['id' => $jobId],
        ));
    }

    /** @return array<string, mixed> */
    private function reminder(): array
    {
        return [
            ActionConfig::SCHEDULE_TIME => [
                ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_AFTER_PERIOD,
                ActionConfig::SEND_AFTER => 1,
                ActionConfig::SEND_AFTER_TYPE => LookupService::TIME_PERIOD_DAYS,
            ],
            ActionConfig::NOTIFICATION => [
                ActionConfig::NOTIFICATION_TYPES => LookupService::NOTIFICATION_TYPES_EMAIL,
                ActionConfig::RECIPIENT => '{{recipient.email}}',
                ActionConfig::SUBJECT => 'Reminder',
                ActionConfig::BODY => 'Remind',
                ActionConfig::FROM_EMAIL => 'qa-noreply@selfhelp.test',
                ActionConfig::FROM_NAME => 'QA',
            ],
        ];
    }
}

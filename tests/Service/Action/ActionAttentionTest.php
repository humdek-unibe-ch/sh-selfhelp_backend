<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\AttentionItem;
use App\Entity\ScheduledJobRunnerRun;
use App\Exception\ServiceException;
use App\Util\ActionConfig;
use App\Service\CMS\Admin\AdminAttentionService;
use App\Service\Core\AttentionService;
use App\Service\Core\LookupService;
use App\Service\Core\ScheduledJobExecutor;
use App\Service\Core\ScheduledJobRunnerService;
use App\Service\Core\ScheduledJobStatusService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNotifier;
use App\Service\Sync\SyncTag;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "needs attention" list (contract C13, step 22, P3-A19): each cause opens its item once, the item closes by itself when
 * the cause is gone, a person can close it by hand with a note, and the list shows each caller only the items of the
 * actions they may view, without the details of a randomized action for a caller who may not see arms.
 *
 * The kinds that come from the planner, the recipient timezone and the planning retries are asserted where their causes are
 * made: `ActionScheduleFromRecordFieldTest` (missing_record_date), `ActionPlanningJobTest` (planning_failed),
 * `JobDeliveryOnceTest` (condition_error). Here: delivery_failed, paused_overdue, the manual close and the list.
 */
#[Group('security')]
final class ActionAttentionTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private function tick(): void
    {
        $result = $this->service(ScheduledJobRunnerService::class)->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);
        self::assertSame(ScheduledJobRunnerRun::STATUS_SUCCEEDED, $result->status);
        $this->em->clear();
    }

    private function plainAction(string $name): int
    {
        return (int) $this->action($name, $this->config([
            $this->block('qaattentionblock', [$this->emailJob('qaattentionjob01')]),
        ]))->getId();
    }

    /** @return array<string, mixed> */
    private function itemOf(string $kind, int $jobId): array
    {
        $items = array_values(array_filter($this->attentionRows(null, $jobId), static fn (array $row): bool => $row['kind'] === $kind));
        self::assertCount(1, $items, 'Exactly one ' . $kind . ' item for the job.');

        return $items[0];
    }

    public function testAFailedDeliveryOpensOneItemAndMarkingTheJobDeletedClosesIt(): void
    {
        $job = (new ScheduledJobFactory($this->em))->createFailingEmailJob($this->qaUser(), 'qa_attention_failed_delivery');
        $jobId = (int) $job->getId();
        $executor = $this->service(ScheduledJobExecutor::class);
        $statuses = $this->service(ScheduledJobStatusService::class);

        $executor->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        $executor->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        $this->tick();

        $item = $this->itemOf('delivery_failed', $jobId);
        self::assertNull($item['resolved_at'], 'The item is open.');
        self::assertCount(1, $this->attentionRows(null, $jobId), 'A failed job is not retried: one cause, one item.');

        self::assertTrue($statuses->deleteJob($jobId, LookupService::TRANSACTION_BY_BY_USER));

        $item = $this->itemOf('delivery_failed', $jobId);
        self::assertNotNull($item['resolved_at'], 'The cause is gone with the job: the item closes by itself.');
        self::assertSame('auto', $item['resolution']);
    }

    public function testEveryKindThatNamesAJobClosesWhenTheJobIsMarkedDeleted(): void
    {
        $job = (new ScheduledJobFactory($this->em))->createFailingEmailJob($this->qaUser(), 'qa_attention_job_bound');
        $jobId = (int) $job->getId();
        $attention = $this->service(AttentionService::class);
        $kinds = [AttentionItem::KIND_PLANNING_FAILED, AttentionItem::KIND_CONDITION_ERROR, AttentionItem::KIND_DELIVERY_UNKNOWN];
        foreach ($kinds as $kind) {
            $attention->open($kind, ['job_id' => $jobId], ['code' => 'qa_cause']);
            $attention->open($kind, ['job_id' => $jobId], ['code' => 'qa_cause_again']);
        }
        self::assertCount(3, $this->attentionRows(null, $jobId), 'Each kind opened one item, however often the cause was seen.');

        self::assertTrue($this->service(ScheduledJobStatusService::class)->deleteJob($jobId, LookupService::TRANSACTION_BY_BY_USER));

        foreach ($kinds as $kind) {
            $item = $this->itemOf($kind, $jobId);
            self::assertNotNull($item['resolved_at'], $kind . ': the cause is gone with the job, so the item closes by itself.');
            self::assertSame('auto', $item['resolution'], $kind);
        }
    }

    public function testAPausedActionWithOverdueJobsOpensOneItemAndResumingClosesIt(): void
    {
        $user = $this->participant('attention.paused');
        $actionId = $this->plainAction('qa_attention_paused');
        $this->saveRecord($user);
        $this->db()->executeStatement('UPDATE scheduled_jobs SET date_to_be_executed = :due WHERE id_actions = :id', ['due' => gmdate('Y-m-d H:i:s', time() - 120), 'id' => $actionId]);
        $this->asAdmin()->pauseAction($actionId);

        $this->tick();
        $this->tick();

        $items = $this->attentionRows($actionId);
        self::assertCount(1, $items, 'Two ticks, one item: a repeated observation of the same cause updates the open item.');
        self::assertSame('paused_overdue', $items[0]['kind']);
        self::assertNull($items[0]['resolved_at']);
        self::assertSame(1, $this->json($items[0]['detail'])['overdue_count'] ?? null);

        $this->asAdmin()->resumeAction($actionId, 'skip');

        $items = $this->attentionRows($actionId);
        self::assertCount(1, $items);
        self::assertNotNull($items[0]['resolved_at'], 'With the action resumed nothing waits any more.');
        self::assertSame('auto', $items[0]['resolution']);
    }

    public function testAPersonClosesAnItemByHandWithANote(): void
    {
        $job = (new ScheduledJobFactory($this->em))->createFailingEmailJob($this->qaUser(), 'qa_attention_manual');
        $jobId = (int) $job->getId();
        $this->service(ScheduledJobExecutor::class)->executeJob($jobId, LookupService::TRANSACTION_BY_BY_CRON_JOB);
        $itemId = self::coerceInt($this->itemOf('delivery_failed', $jobId)['id']);
        $admin = $this->admin();
        $this->actAs($admin);
        $service = $this->service(AdminAttentionService::class);

        $resolved = $service->resolve($itemId, 'Phoned the participant; the mailbox was full.');

        self::assertSame('handled', $resolved['resolution']);
        self::assertSame('Phoned the participant; the mailbox was full.', $resolved['note']);
        self::assertSame((int) $admin->getId(), $resolved['resolved_by_user_id']);
        self::assertNotNull($resolved['resolved_at']);

        try {
            $service->resolve($itemId, 'again');
            self::fail('Expected 409');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_CONFLICT, $e->getCode());
            self::assertSame('already_resolved', $e->getMessage());
        }
        try {
            $service->resolve($itemId + 100000, 'nothing');
            self::fail('Expected 404');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_NOT_FOUND, $e->getCode());
        }
    }

    public function testEveryChangeOfTheListSendsTheAttentionNoticeToTheEditorsOfTheAction(): void
    {
        $actionId = $this->plainAction('qa_attention_notice');
        $notifier = $this->service(ChangeNotifier::class);
        $attention = $this->service(AttentionService::class);
        $notifier->reset();

        $attention->open(AttentionItem::KIND_PAUSED_OVERDUE, ['action_id' => $actionId], ['overdue_count' => 1]);

        $pending = $notifier->pending();
        self::assertNotSame([], $pending, 'The people who edit the action (and the superuser roles) hear that the list changed.');
        foreach ($pending as $topic => $tags) {
            self::assertSame([SyncTag::ATTENTION], $tags, 'A notice names what changed, never its content (' . $topic . ').');
        }

        $notifier->reset();
        self::assertTrue($attention->closeCause(AttentionItem::KIND_PAUSED_OVERDUE, ['action_id' => $actionId]));
        self::assertNotSame([], $notifier->pending(), 'Closing an item changes the list too.');

        $notifier->reset();
        self::assertFalse($attention->closeCause(AttentionItem::KIND_PAUSED_OVERDUE, ['action_id' => $actionId]));
        self::assertSame([], $notifier->pending(), 'Nothing changed, so nothing is sent.');
        $notifier->reset();
    }

    public function testTheListShowsOnlyTheItemsOfViewableActionsAndLeavesOutTestParticipants(): void
    {
        $viewable = $this->plainAction('qa_attention_viewable');
        $hidden = $this->plainAction('qa_attention_hidden');
        $real = $this->participant('attention.list.real');
        $test = $this->participant('attention.list.test', [], true);
        $attention = $this->service(AttentionService::class);
        $attention->open(AttentionItem::KIND_PAUSED_OVERDUE, ['action_id' => $viewable], ['overdue_count' => 1]);
        $attention->open(AttentionItem::KIND_PAUSED_OVERDUE, ['action_id' => $hidden], ['overdue_count' => 2]);
        $attention->open(AttentionItem::KIND_MISSING_RECORD_DATE, ['action_id' => $viewable, 'user_id' => (int) $real->getId()], ['reason' => 'missing_record_date']);
        $attention->open(AttentionItem::KIND_MISSING_RECORD_DATE, ['action_id' => $viewable, 'user_id' => (int) $test->getId()], ['reason' => 'missing_record_date']);
        $pluginJob = (new ScheduledJobFactory($this->em))->createDueQueuedEmailJob($this->qaUser(), 'qa_attention_no_action');
        $attention->open(AttentionItem::KIND_DELIVERY_UNKNOWN, ['job_id' => (int) $pluginJob->getId()], ['reason' => 'stale']);
        $persona = $this->persona('attention.list.staff', ['admin.scheduled_job.read']);
        $this->grants()->grantActionAccess($persona['role'], $viewable, DataAccessSecurityService::PERMISSION_READ);
        $personaId = (int) $persona['user']->getId();
        $this->em->clear();

        $this->actAs($personaId);
        $list = $this->service(AdminAttentionService::class)->list('open', null, false, 1, 50);

        $actions = array_map(static fn (array $item): mixed => $item['action_id'], $list['items']);
        self::assertNotContains($hidden, $actions, 'The item of an action the caller may not view is not listed.');
        self::assertCount(3, $list['items'], 'The viewable action (paused, one real participant) and the item of no action.');
        self::assertSame(3, $list['open_count'], 'The badge counts what the caller can see.');
        foreach ($list['items'] as $item) {
            self::assertNotSame((int) $test->getId(), $item['user_id'], 'A test participant\'s item is left out by default.');
        }

        $withTest = $this->service(AdminAttentionService::class)->list('open', null, true, 1, 50);
        self::assertCount(4, $withTest['items'], 'Asked for, the test participant\'s item is listed too.');

        $this->actAs($this->admin());
        $all = $this->service(AdminAttentionService::class)->list('open', 'paused_overdue', false, 1, 50);
        self::assertGreaterThanOrEqual(2, $all['total'], 'The admin sees the items of every action; the kind filter narrows the list.');
        foreach ($all['items'] as $item) {
            self::assertSame('paused_overdue', $item['kind']);
        }
    }

    public function testTheListHidesTheDetailOfARandomizedActionFromACallerWhoMayNotSeeArms(): void
    {
        $randomized = (int) $this->action('qa_attention_randomized', $this->config([
            $this->block('qaattentionblka', [$this->emailJob('qaattentionjoba1')]),
            $this->block('qaattentionblkb', [$this->emailJob('qaattentionjobb1')]),
        ], [ActionConfig::RANDOMIZE => true, ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1]]))->getId();
        $this->service(AttentionService::class)->open(AttentionItem::KIND_PAUSED_OVERDUE, ['action_id' => $randomized], ['overdue_count' => 7, 'blocks' => ['qaattentionblka']]);
        $blind = $this->persona('attention.blind', ['admin.scheduled_job.read']);
        $sighted = $this->persona('attention.sighted', ['admin.scheduled_job.read', 'admin.action.arms.read']);
        foreach ([$blind, $sighted] as $persona) {
            $this->grants()->grantActionAccess($persona['role'], $randomized, DataAccessSecurityService::PERMISSION_READ);
        }
        $blindId = (int) $blind['user']->getId();
        $sightedId = (int) $sighted['user']->getId();
        $this->em->clear();

        $this->actAs($blindId);
        $blindList = $this->service(AdminAttentionService::class)->list('open', null, false, 1, 50);
        self::assertCount(1, $blindList['items']);
        self::assertTrue($blindList['items'][0]['detail_hidden']);
        self::assertEquals(new \stdClass(), $blindList['items'][0]['detail'], 'No details of a randomized action without the right to see arms.');

        $this->actAs($sightedId);
        $sightedList = $this->service(AdminAttentionService::class)->list('open', null, false, 1, 50);
        self::assertFalse($sightedList['items'][0]['detail_hidden']);
        self::assertSame(7, self::asArray($sightedList['items'][0]['detail'])['overdue_count'] ?? null, 'With the right everything shows.');
    }
}

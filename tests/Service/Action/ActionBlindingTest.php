<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Exception\ServiceException;
use App\Service\Action\ActionBlinding;
use App\Util\ActionConfig;
use App\Service\CMS\Admin\AdminActionReader;
use App\Service\CMS\Admin\AdminScheduledJobListService;
use App\Service\CMS\Admin\AdminScheduledJobService;
use App\Service\CMS\Admin\AdminScheduledJobTransactionService;
use App\Service\CMS\Admin\AdminUserReader;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blinding of randomized actions (contracts C10 and C19; steps 16 and 17; P3-A16, P3-A24, P3-A28): a role without
 * `admin.action.arms.read` cannot find out which arm a participant is in, from any surface - the detail, the version history
 * and the comparison of the action, its trigger log, the jobs list and detail with their transactions, and the history of
 * the participant's groups. With the right everything shows.
 *
 * One randomized action with two blocks, each of which adds the participant to the group `qa_arm_zebra` and sends an email
 * whose subject is `qa-arm-secret-subject`. The participant submits the QA table once, so one block was drawn and its jobs ran.
 */
#[Group('security')]
final class ActionBlindingTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private const GROUP = 'qa_arm_zebra';
    private const SECRET_SUBJECT = 'qa-arm-secret-subject';

    /**
     * @return array{action: int, participant: int, group: int}
     */
    private function world(): array
    {
        $group = (new GroupFactory($this->em))->createGroup(self::GROUP);
        $groupId = (int) $group->getId();
        $blocks = [];
        foreach (['a', 'b'] as $letter) {
            $blocks[] = $this->block('qablindblock' . $letter . '0001', [
                $this->addGroupJob('qablindgroupjob' . $letter . '1', [$groupId]),
                $this->emailJob('qablindemailjob' . $letter . '1', self::SECRET_SUBJECT, 'qa-arm-secret-body'),
            ]);
        }
        $action = $this->action('qa_blind_world', $this->config($blocks, [
            ActionConfig::RANDOMIZE => true,
            ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1],
        ]));
        $action->setRandomSeed('00112233445566778899aabbccddeeff');
        $this->em->flush();
        $actionId = (int) $action->getId();

        $participant = $this->participant('blind.participant');
        $this->saveRecord($participant);
        foreach ($this->jobRows($actionId) as $job) {
            if ($job['type'] === 'task') {
                $this->runJob(self::coerceInt($job['id']));
            }
        }
        self::assertCount(2, $this->jobRows($actionId), 'The drawn block planned its two jobs.');

        return ['action' => $actionId, 'participant' => (int) $participant->getId(), 'group' => $groupId];
    }

    /**
     * Two staff people who may read the action, the jobs and the users: the first may not see arms, the second may.
     *
     * @return array{blind: int, sighted: int}
     */
    private function readers(int $actionId): array
    {
        $permissions = ['admin.action.read', 'admin.scheduled_job.read', 'admin.user.read'];
        $blind = $this->persona('blind.reader', $permissions);
        $sighted = $this->persona('blind.sighted', [...$permissions, 'admin.action.arms.read']);
        foreach ([$blind, $sighted] as $persona) {
            $this->grants()->grantActionAccess($persona['role'], $actionId, DataAccessSecurityService::PERMISSION_READ);
        }

        return ['blind' => (int) $blind['user']->getId(), 'sighted' => (int) $sighted['user']->getId()];
    }

    private function assertArmsHidden(callable $read, string $surface): void
    {
        try {
            $read();
            self::fail($surface . ' must answer 403 arms_hidden');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_FORBIDDEN, $e->getCode(), $surface);
            self::assertSame(ActionBlinding::ERROR_ARMS_HIDDEN, $e->getMessage(), $surface);
            self::assertSame(ActionBlinding::ERROR_ARMS_HIDDEN, $e->getData()['code'] ?? null, $surface);
        }
    }

    private function encoded(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function testTheDetailHistoryAndComparisonAreRefusedToACallerWhoMayNotSeeArms(): void
    {
        ['action' => $actionId] = $this->world();
        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_blind_world_renamed', 'queued_jobs' => 'keep']);
        $readers = $this->readers($actionId);
        $this->em->clear();

        $this->actAs($readers['blind']);
        $service = $this->service(AdminActionReader::class);
        $this->assertArmsHidden(fn () => $service->getActionById($actionId), 'The detail');
        $this->assertArmsHidden(fn () => $service->getActionHistory($actionId), 'The version history');
        $this->assertArmsHidden(fn () => $service->compareActionVersions($actionId, 1, 2), 'The comparison');
        $listed = array_map(static fn (mixed $row): int => self::coerceInt(self::asArray($row)['id']), self::asList($service->getActions(1, 100)['actions']));
        self::assertContains($actionId, $listed, 'The action is still in the list: only what reveals its arms is hidden.');

        $this->actAs($readers['sighted']);
        $detail = $service->getActionById($actionId);
        self::assertTrue($detail['randomized']);
        self::assertArrayHasKey('randomization_summary', $detail, 'With the right the account of the randomization shows.');
        self::assertArrayHasKey('random_seed', $detail);
        self::assertGreaterThanOrEqual(2, $service->getActionHistory($actionId)['total']);
        self::assertNotSame([], $service->compareActionVersions($actionId, 1, 2)['changes']);
    }

    public function testTheTriggerLogKeepsOnlyWhetherItPlannedForACallerWhoMayNotSeeArms(): void
    {
        ['action' => $actionId] = $this->world();
        $readers = $this->readers($actionId);
        $this->em->clear();

        $this->actAs($readers['blind']);
        $blindLog = $this->service(AdminActionReader::class)->getActionTriggerLogs($actionId);
        self::assertCount(1, $blindLog['items']);
        $blindOutcome = self::asArray($blindLog['items'][0]['outcome']);
        self::assertTrue($blindOutcome['planned']);
        self::assertSame([], $blindOutcome['blocks'], 'No block, no arm, no picks.');
        self::assertArrayNotHasKey('arm', $blindOutcome);

        $this->actAs($readers['sighted']);
        $log = $this->service(AdminActionReader::class)->getActionTriggerLogs($actionId);
        $outcome = self::asArray($log['items'][0]['outcome']);
        self::assertNotSame([], $outcome['blocks'], 'With the right the blocks show.');
        self::assertArrayHasKey('arm', $outcome);
    }

    public function testTheJobsShowNoArmNoTextAndNoGroupToACallerWhoMayNotSeeArmsEvenWhenTheCacheIsWarm(): void
    {
        ['action' => $actionId] = $this->world();
        $readers = $this->readers($actionId);
        $jobIds = array_map(static fn (array $row): int => self::coerceInt($row['id']), $this->jobRows($actionId));
        $this->em->clear();

        // Somebody with the right reads everything first: what they read must not warm anything for a blinded caller.
        $this->actAs($readers['sighted']);
        $jobs = $this->service(AdminScheduledJobService::class);
        $jobList = $this->service(AdminScheduledJobListService::class);
        $jobTransactions = $this->service(AdminScheduledJobTransactionService::class);
        $seenList = $this->encoded($jobList->getScheduledJobs([], 1, 100, 'adjusted_execution_time', 'asc', true));
        $seenAll = $this->encoded($jobList->getAllScheduledJobs());
        $seen = '';
        foreach ($jobIds as $jobId) {
            $seen .= $this->encoded($jobs->getScheduledJobById($jobId)) . $this->encoded($jobTransactions->getJobTransactions($jobId));
        }
        self::assertStringContainsString(self::GROUP, $seenList . $seenAll . $seen, 'With the right the group name shows.');
        self::assertStringContainsString(self::SECRET_SUBJECT, $seenList . $seenAll . $seen, 'And the text of the drawn block.');

        $this->actAs($readers['blind']);
        $jobs = $this->service(AdminScheduledJobService::class);
        $jobList = $this->service(AdminScheduledJobListService::class);
        $jobTransactions = $this->service(AdminScheduledJobTransactionService::class);
        $list = $jobList->getScheduledJobs([], 1, 100, 'adjusted_execution_time', 'asc', true);
        $all = $jobList->getAllScheduledJobs();
        $details = [];
        $transactions = [];
        foreach ($jobIds as $jobId) {
            $details[] = $jobs->getScheduledJobById($jobId);
            $transactions[] = $jobTransactions->getJobTransactions($jobId);
        }
        $everything = $this->encoded([$list, $all, $details, $transactions]);
        self::assertStringNotContainsString(self::GROUP, $everything, 'The name of the group a randomized block adds nobody to appears nowhere.');
        self::assertStringNotContainsString(self::SECRET_SUBJECT, $everything, 'Nor the text of a block.');
        self::assertStringNotContainsString('qa-arm-secret-body', $everything);
        self::assertStringContainsString(ActionBlinding::HIDDEN_TEXT, $everything, 'The text is replaced, not dropped.');

        foreach ($details as $detail) {
            self::assertNull($detail['arm'], 'No arm.');
            self::assertTrue($detail['arm_hidden']);
            $config = self::asArray($detail['config']);
            $task = $config['task'] ?? null;
            if (is_array($task)) {
                self::assertSame([], $task['groups'] ?? [], 'The job config shows no group ids.');
            }
        }
        foreach (self::asList($list['scheduledJobs']) as $row) {
            self::assertNull(self::asArray($row)['arm'] ?? null);
        }
    }

    public function testTheHistoryOfAParticipantsGroupsShowsNoGroupNameForAChangeByARandomizedBlock(): void
    {
        ['action' => $actionId, 'participant' => $participantId] = $this->world();
        $readers = $this->readers($actionId);
        $this->em->clear();

        $this->actAs($readers['sighted']);
        $open = $this->service(ActionBlinding::class)->blindMembershipHistory($this->service(AdminUserReader::class)->getMembershipHistory($participantId));
        $jobIds = array_map(static fn (array $item): mixed => $item['job_id'] ?? null, $open['items']);
        self::assertNotSame([], array_filter($jobIds), 'With the right the change points at the job that made it (and so at its block).');
        self::assertStringNotContainsString(self::GROUP, $this->encoded($open), 'A header of the history carries no group name at all.');

        $this->actAs($readers['blind']);
        $blind = $this->service(ActionBlinding::class)->blindMembershipHistory($this->service(AdminUserReader::class)->getMembershipHistory($participantId));
        self::assertStringNotContainsString(self::GROUP, $this->encoded($blind), 'No group name for a change that a randomized block made.');
        $labels = array_map(static fn (array $item): mixed => $item['label'] ?? null, $blind['items']);
        self::assertContains(ActionBlinding::NEUTRAL_GROUP_CHANGE, $labels, 'The change is there, with a neutral text.');
        foreach ($blind['items'] as $item) {
            self::assertNull($item['job_id'] ?? null, 'No job to follow to the block.');
        }
    }
}

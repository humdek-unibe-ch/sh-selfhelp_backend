<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Service\Action\ActionBlinding;
use App\Service\Action\ActionConfig;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use App\Tests\Support\ReadsTimelinePages;
use PHPUnit\Framework\Attributes\Group;

/**
 * Blinding on the participant timeline (contracts C7, C10, C19; P4-A3, P3-A16): the timeline must not give back what the
 * jobs list, the trigger log and the history of the groups keep from a role without `admin.action.arms.read`: the arm a
 * participant was drawn into, the block, the texts of the block and the group it adds.
 *
 * One randomized action with two blocks, each of which adds the participant to the group `qa_tl_arm_zebra` and sends an
 * email named for its block. The participant submits the QA table once, so one block was drawn, its jobs ran, and the
 * participant joined the group by a job. Two trigger logs of that action that planned nothing are added, one that names the
 * arm and one that names only the blocks. The people who read the timeline both may read the participant, the table and the
 * scheduled jobs; only one of them may see arms.
 */
#[Group('security')]
final class ParticipantTimelineBlindingTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use ReadsTimelinePages;

    private const GROUP = 'qa_tl_arm_zebra';
    private const BLOCK_A = 'qatlarmblocka0001';
    private const BLOCK_B = 'qatlarmblockb0001';
    private const SECRET_SUBJECT = 'qa-tl-arm-secret-subject';

    /**
     * @return array{action: int, participant: int, people: int, table: int, drawn: string}
     */
    private function world(): array
    {
        $arm = (new GroupFactory($this->em))->createGroup(self::GROUP);
        $people = (new GroupFactory($this->em))->createGroup('qa_tl_arm_people');
        $armId = (int) $arm->getId();
        $peopleId = (int) $people->getId();

        $blocks = [];
        foreach ([self::BLOCK_A => 'a', self::BLOCK_B => 'b'] as $key => $letter) {
            $blocks[] = $this->block($key, [
                $this->addGroupJob('qatlarmgroupjob' . $letter . '1', [$armId]),
                $this->emailJob('qatlarmemailjob' . $letter . '1', self::SECRET_SUBJECT, 'qa-tl-arm-secret-body'),
            ]);
        }
        $action = $this->action('qa_tl_arm_world', $this->config($blocks, [
            ActionConfig::RANDOMIZE => true,
            ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1],
        ]));
        $action->setRandomSeed('00112233445566778899aabbccddeeff');
        $this->em->flush();
        $actionId = (int) $action->getId();

        $participant = $this->participant('tl.arm.participant', [$people]);
        $participantId = (int) $participant->getId();
        $this->saveRecord($participant);
        foreach ($this->jobRows($actionId) as $job) {
            if ($job['type'] === 'task') {
                $this->runJob(self::coerceInt($job['id']));
            }
        }
        self::assertCount(2, $this->jobRows($actionId), 'The drawn block planned its two jobs.');

        $drawn = array_values(array_unique($this->blockKeysOf($this->jobRows($actionId))));
        self::assertCount(1, $drawn, 'One block was drawn.');

        return ['action' => $actionId, 'participant' => $participantId, 'people' => $peopleId, 'table' => $this->tableId(), 'drawn' => $drawn[0]];
    }

    /**
     * Two people who may read the participant, the table and the scheduled jobs: the first may not see arms, the second may.
     *
     * @param array{action: int, participant: int, people: int, table: int, drawn: string} $world
     * @param bool $viewAction whether both also hold the view grant on the action (the timeline filter on an action answers only
     *                         to a caller who may view it)
     * @param string $prefix names the two people, so a test can make two pairs
     *
     * @return array{blind: int, sighted: int}
     */
    private function readers(array $world, bool $viewAction = false, string $prefix = 'tl'): array
    {
        $permissions = ['admin.user.read', 'admin.scheduled_job.read'];
        $blind = $this->persona($prefix . '.blind', $permissions);
        $sighted = $this->persona($prefix . '.sighted', [...$permissions, 'admin.action.arms.read']);
        foreach ([$blind, $sighted] as $persona) {
            $this->grants()->grantGroupAccess($persona['role'], $world['people'], DataAccessSecurityService::PERMISSION_READ);
            $this->grants()->grantDataTableAccess($persona['role'], $world['table'], DataAccessSecurityService::PERMISSION_READ);
            if ($viewAction) {
                $this->grants()->grantActionAccess($persona['role'], $world['action'], DataAccessSecurityService::PERMISSION_READ);
            }
            $this->grants()->assignRoleToUser($persona['user'], $persona['role']);
        }

        return ['blind' => (int) $blind['user']->getId(), 'sighted' => (int) $sighted['user']->getId()];
    }

    /**
     * A trigger log of the randomized action that planned nothing.
     *
     * @param array<string, mixed> $outcome
     */
    private function skip(int $actionId, int $participantId, string $at, array $outcome): int
    {
        $this->db()->insert('action_trigger_logs', [
            'id_actions' => $actionId,
            'action_ref' => sprintf('action:%d@v1', $actionId),
            'record_ref' => null,
            'id_users' => $participantId,
            'trigger_type' => 'finished',
            'occurred_at' => $at,
            'outcome' => json_encode(array_merge(['planned' => false, 'reason' => 'condition_false'], $outcome), JSON_THROW_ON_ERROR),
        ]);

        return (int) $this->db()->lastInsertId();
    }

    /**
     * The timeline of the participant as a reader receives it, and the text of it (what a search for a secret looks in).
     *
     * @param array{action: int, participant: int, people: int, table: int, drawn: string} $world
     *
     * @return array{page: array<string, mixed>, text: string}
     */
    private function read(int $caller, array $world): array
    {
        $page = $this->timelinePage($caller, $world['participant']);

        return ['page' => $page, 'text' => json_encode($page, JSON_THROW_ON_ERROR)];
    }

    public function testABlindedReaderGetsNoArmBlockNameOrGroupFromTheTimelineEvenAfterASightedReaderReadIt(): void
    {
        $world = $this->world();
        $withArm = sprintf('trigger_log:%d:skipped', $this->skip($world['action'], $world['participant'], '2026-03-01 10:00:00', [
            'arm' => [$world['drawn']],
            'blocks' => [['index' => 0, 'picked' => true, 'reason' => null, 'jobs' => []]],
            'inputs' => ['language' => 1],
        ]));
        $withBlocks = sprintf('trigger_log:%d:skipped', $this->skip($world['action'], $world['participant'], '2026-03-01 10:00:01', [
            'blocks' => [['index' => 0, 'picked' => false, 'reason' => 'condition_false', 'jobs' => []]],
        ]));
        $readers = $this->readers($world);

        // Somebody with the right reads everything first: what they read must not warm anything for a blinded reader.
        $open = $this->read($readers['sighted'], $world);
        self::assertStringContainsString(self::GROUP, $open['text'], 'With the right the group a block adds shows.');
        self::assertStringContainsString($world['drawn'], $open['text'], 'And the block the participant was drawn into.');
        self::assertStringContainsString('qa_job_qatlarm', $open['text'], 'And the name of the jobs.');

        $blind = $this->read($readers['blind'], $world);
        foreach ([self::GROUP, self::BLOCK_A, self::BLOCK_B, 'qa_job_qatlarm', self::SECRET_SUBJECT, 'qa-tl-arm-secret-body'] as $secret) {
            self::assertStringNotContainsString($secret, $blind['text'], sprintf('"%s" appears nowhere on the timeline of a reader who may not see arms.', $secret));
        }
        self::assertStringContainsString(ActionBlinding::HIDDEN_TEXT, $blind['text'], 'The text is replaced, not dropped.');

        $open = $this->read($readers['sighted'], $world);
        self::assertStringContainsString(self::GROUP, $open['text'], 'A blinded reader in between did not take it away from the one with the right.');

        foreach ([$blind['page'], $open['page']] as $page) {
            self::assertCount(2, $this->ofKind($page, 'job_planned'), 'Both readers see that the two jobs exist.');
            self::assertCount(1, $this->ofKind($page, 'job_sent'), 'And that the task ran.');
        }

        // The skip that names the arm and the one that names only blocks.
        foreach ([$withArm, $withBlocks] as $skipId) {
            $blindSkip = $this->event($blind['page'], $skipId);
            $detail = self::asArray($blindSkip['detail'] ?? null);
            self::assertNullAt($detail, 'arm', 'No arm.');
            self::assertSame([], $detail['blocks'] ?? null, 'No block, no pick.');
            self::assertSame('condition_false', $detail['reason'] ?? null, 'The reason at the level of the action stays: it is why nothing was sent.');
            self::assertSame('The action "qa_tl_arm_world" planned nothing: its condition was not met', $blindSkip['title'] ?? null);
        }
        $armOpen = self::asArray($this->event($open['page'], $withArm)['detail'] ?? null);
        self::assertSame([$world['drawn']], $armOpen['arm'] ?? null, 'With the right the arm shows.');
        self::assertNotSame([], $armOpen['blocks'] ?? null, 'And the blocks.');
        self::assertNotSame([], self::asArray($this->event($open['page'], $withBlocks)['detail'] ?? null)['blocks'] ?? null);
    }

    public function testTheJobsOfARandomizedActionShowNoArmNoBlockAndNoDescriptionToABlindedReader(): void
    {
        $world = $this->world();
        $readers = $this->readers($world);

        $blind = $this->read($readers['blind'], $world);
        $sighted = $this->read($readers['sighted'], $world);

        $isJob = static fn (array $event): bool => str_starts_with(self::asString($event['kind'] ?? null), 'job_');
        $blindJobs = array_values(array_filter($this->events($blind['page']), $isJob));
        $sightedJobs = array_values(array_filter($this->events($sighted['page']), $isJob));
        self::assertCount(3, $blindJobs, 'The two jobs were planned and the task ran.');
        self::assertCount(3, $sightedJobs);

        foreach ($blindJobs as $event) {
            $detail = self::asArray($event['detail'] ?? null);
            self::assertNullAt($detail, 'arm', 'No arm.');
            self::assertTrue($detail['arm_hidden'] ?? null);
            self::assertSame(ActionBlinding::HIDDEN_TEXT, $detail['description'] ?? null, 'The name of the job is replaced.');
            $position = self::asArray($detail['position'] ?? null);
            self::assertNullAt($position, 'block', 'No block index.');
            self::assertNullAt($position, 'block_key', 'No block key.');
            self::assertStringNotContainsString('"', self::asString($event['title'] ?? null), 'The title names no job.');
        }
        foreach ($sightedJobs as $event) {
            $detail = self::asArray($event['detail'] ?? null);
            self::assertSame([$world['drawn']], $detail['arm'] ?? null, 'With the right the arm shows.');
            self::assertFalse($detail['arm_hidden'] ?? null);
            self::assertSame($world['drawn'], self::asArray($detail['position'] ?? null)['block_key'] ?? null);
            self::assertStringStartsWith('qa_job_qatlarm', self::asString($detail['description'] ?? null));
        }
    }

    public function testTheGroupAJobOfARandomizedActionAddedIsNeutralToABlindedReader(): void
    {
        $world = $this->world();
        $readers = $this->readers($world);

        $blind = $this->read($readers['blind'], $world);
        $sighted = $this->read($readers['sighted'], $world);

        $blindChanges = $this->ofKind($blind['page'], 'group_joined');
        self::assertCount(1, $blindChanges, 'The change is there.');
        self::assertSame(ActionBlinding::NEUTRAL_GROUP_CHANGE, $blindChanges[0]['title'] ?? null, 'With a neutral text.');
        self::assertNullAt($blindChanges[0], 'detail', 'No group.');
        $refs = self::asArray($blindChanges[0]['refs'] ?? null);
        self::assertArrayNotHasKey('group_id', $refs);
        self::assertArrayNotHasKey('job_id', $refs, 'No job to follow to the block.');

        $changes = $this->ofKind($sighted['page'], 'group_joined');
        self::assertCount(1, $changes);
        self::assertSame(sprintf('Joined the group "%s"', self::GROUP), $changes[0]['title'] ?? null);
        self::assertIsInt(self::asArray($changes[0]['refs'] ?? null)['job_id'] ?? null, 'With the right the change points at the job that made it.');
        self::assertSame('job', self::asArray($changes[0]['actor'] ?? null)['kind'] ?? null);
    }

    /**
     * The filter on an action (`action_id`, decision of 2026-11-29) asks the server for the events of one action; it must not
     * be a way round the blinding. The page holds the jobs and the skips of the action, each as blinded as on the unfiltered
     * timeline, never the group change (it names no action), and a caller who may not view the action gets nothing.
     */
    public function testTheActionFilterOnARandomizedActionKeepsTheBlindedReaderBlindAndNeedsTheViewGrant(): void
    {
        $world = $this->world();
        $withArm = sprintf('trigger_log:%d:skipped', $this->skip($world['action'], $world['participant'], '2026-03-01 10:00:00', [
            'arm' => [$world['drawn']],
            'blocks' => [['index' => 0, 'picked' => true, 'reason' => null, 'jobs' => []]],
        ]));
        $without = $this->readers($world, prefix: 'tlno');
        $readers = $this->readers($world, viewAction: true);
        $query = ['limit' => '200', 'action_id' => (string) $world['action']];

        // Without the view grant on the action the page is empty: no error, no neutral line that would name the action.
        foreach ($without as $caller) {
            self::assertSame([], $this->events($this->timelinePage($caller, $world['participant'], $query)), 'No view grant on the action, no events.');
        }

        $sighted = $this->timelinePage($readers['sighted'], $world['participant'], $query);
        $blind = $this->timelinePage($readers['blind'], $world['participant'], $query);
        self::assertSame($this->ids($sighted), $this->ids($blind), 'The same events for both: the blinding changes their words, not their number.');
        self::assertCount(4, $this->events($blind), 'The two jobs, the end of the task and the skip; no group change.');
        self::assertSame([], $this->ofKind($blind, 'group_joined'), 'A group change names no action, so the filter leaves it out.');
        self::assertContains($withArm, $this->ids($blind));

        $text = json_encode($blind, JSON_THROW_ON_ERROR);
        foreach ([self::GROUP, self::BLOCK_A, self::BLOCK_B, 'qa_job_qatlarm', self::SECRET_SUBJECT, 'qa-tl-arm-secret-body', $world['drawn']] as $secret) {
            self::assertStringNotContainsString($secret, $text, sprintf('"%s" appears nowhere on the filtered timeline of a reader who may not see arms.', $secret));
        }
        self::assertStringContainsString(ActionBlinding::HIDDEN_TEXT, $text);
        $detail = self::asArray($this->event($blind, $withArm)['detail'] ?? null);
        self::assertNullAt($detail, 'arm', 'No arm on the skip.');
        self::assertSame([], $detail['blocks'] ?? null, 'No block on the skip.');

        // With the right the same page shows the arm and the blocks: the filter did not blind anybody who may see them.
        self::assertStringContainsString($world['drawn'], json_encode($sighted, JSON_THROW_ON_ERROR));
        self::assertSame([$world['drawn']], self::asArray($this->event($sighted, $withArm)['detail'] ?? null)['arm'] ?? null);
    }
}

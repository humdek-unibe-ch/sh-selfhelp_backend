<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\Role;
use App\Entity\ScheduledJobRunnerRun;
use App\Exception\ServiceException;
use App\Service\Action\ActionConfig;
use App\Service\CMS\Admin\AdminTestClockService;
use App\Service\Core\ScheduledJobRunnerService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test participants (contract C11, step 21, P3-A18): a test user draws from the test sequence and is never counted, and a
 * jump of their test clock makes a job planned "after 1 day" due on the next tick while the same job of a real participant
 * stays queued. The clock is frozen at the real time for the run, so day-scale comparisons are exact.
 */
#[Group('time-sensitive')]
final class ActionTestUsersTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private const SEED = '00112233445566778899aabbccddeeff';

    protected function setUp(): void
    {
        parent::setUp();
        ClockMock::withClockMock(true);
    }

    protected function tearDown(): void
    {
        ClockMock::withClockMock(false);
        parent::tearDown();
    }

    private function randomAction(string $name): int
    {
        $blocks = [];
        foreach (['qatestuserblocka', 'qatestuserblockb', 'qatestuserblockc'] as $index => $key) {
            $blocks[] = $this->block($key, [$this->emailJob('qatestuserjob' . $index . 'xx')]);
        }
        $action = $this->action($name, $this->config($blocks, [
            ActionConfig::RANDOMIZE => true,
            ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1],
        ]));
        $action->setRandomSeed(self::SEED);
        $this->em->flush();

        return (int) $action->getId();
    }

    /** @return array{sequence: string, position: int}|null */
    private function assignmentOf(int $actionId, int $userId): ?array
    {
        $row = $this->db()->fetchAssociative('SELECT sequence, position FROM action_assignments WHERE id_actions = :action AND id_users = :user', ['action' => $actionId, 'user' => $userId]);

        return $row === false ? null : ['sequence' => self::asString($row['sequence']), 'position' => self::coerceInt($row['position'])];
    }

    private function totalCount(int $actionId): int
    {
        return self::coerceInt($this->db()->fetchOne('SELECT COALESCE(SUM(picked_count), 0) FROM action_randomization_counts WHERE id_actions = :id', ['id' => $actionId]));
    }

    private function tick(): void
    {
        $result = $this->service(ScheduledJobRunnerService::class)->runDueJobs(ScheduledJobRunnerRun::TRIGGER_SCHEDULER, null, true);
        self::assertSame(ScheduledJobRunnerRun::STATUS_SUCCEEDED, $result->status);
        $this->em->clear();
    }

    public function testATestParticipantDrawsFromTheTestSequenceAndIsNeverCounted(): void
    {
        $actionId = $this->randomAction('qa_test_user_draw');
        $real = $this->participant('tu.draw.real');
        $test = $this->participant('tu.draw.test', [], true);

        $this->saveRecord($real);
        self::assertSame(1, $this->totalCount($actionId));
        $realAssignment = $this->assignmentOf($actionId, (int) $real->getId());
        self::assertSame(['sequence' => 'real', 'position' => 1], $realAssignment);

        $this->saveRecord($test);

        self::assertSame(1, $this->totalCount($actionId), 'A test participant leaves the real counts as they were.');
        self::assertSame(['sequence' => 'test', 'position' => 1], $this->assignmentOf($actionId, (int) $test->getId()), 'The first test participant is position 1 of the test sequence.');

        $this->saveRecord($this->participant('tu.draw.real2'));
        self::assertSame(2, $this->totalCount($actionId));
        self::assertSame(
            ['real' => 2, 'test' => 1],
            [
                'real' => self::coerceInt($this->db()->fetchOne("SELECT position FROM action_random_sequences WHERE id_actions = :id AND sequence = 'real'", ['id' => $actionId])),
                'test' => self::coerceInt($this->db()->fetchOne("SELECT position FROM action_random_sequences WHERE id_actions = :id AND sequence = 'test'", ['id' => $actionId])),
            ],
            'The two sequences move independently: a test participant does not use up a real position.',
        );
    }

    public function testAJumpOfTheTestClockMakesTheJobDueOnTheNextTickAndARealParticipantsJobWaits(): void
    {
        $actionId = (int) $this->action('qa_test_user_clock', $this->config([
            $this->block('qatestclockblock', [$this->emailJob('qatestclockjob01', 'Tomorrow', 'See you', self::afterDays(1))]),
        ]))->getId();
        $real = $this->participant('tu.clock.real');
        $test = $this->participant('tu.clock.test', [], true);
        $this->saveRecord($real);
        $this->saveRecord($test);
        self::assertCount(2, $this->jobRows($actionId, 'queued'));

        $this->tick();
        self::assertCount(2, $this->jobRows($actionId, 'queued'), 'Nothing is due before the jump.');

        $this->actAs($this->admin());
        $answer = $this->service(AdminTestClockService::class)->set((int) $test->getId(), '1d', false);
        self::assertSame(86400, $answer['test_clock_offset_seconds']);
        $this->em->clear();

        $this->tick();

        $statusByUser = [];
        foreach ($this->jobRows($actionId) as $job) {
            $statusByUser[self::coerceInt($job['id_users'])] = $job['status'];
        }
        self::assertSame('done', $statusByUser[(int) $test->getId()], 'The test participant\'s job ran on the next tick.');
        self::assertSame('queued', $statusByUser[(int) $real->getId()], 'The real participant\'s identical job stays queued.');

        // A reset puts the clock back.
        $this->actAs($this->admin());
        $reset = $this->service(AdminTestClockService::class)->set((int) $test->getId(), null, true);
        self::assertSame(0, $reset['test_clock_offset_seconds']);
    }

    public function testThePlanOfATestParticipantReadsTheirOwnClock(): void
    {
        $actionId = (int) $this->action('qa_test_user_plan', $this->config([
            $this->block('qatestplanblock01', [$this->emailJob('qatestplanjob001', 'Tomorrow', 'See you', self::afterDays(1))]),
        ]))->getId();
        $test = $this->participant('tu.plan.test', [], true);
        $this->actAs($this->admin());
        $this->service(AdminTestClockService::class)->set((int) $test->getId(), '1w', false);
        $this->em->clear();

        $this->saveRecord($test);

        $job = $this->jobRows($actionId)[0];
        $due = new \DateTimeImmutable(self::asString($job['date_to_be_executed']), new \DateTimeZone('UTC'));
        self::assertEqualsWithDelta(time() + 86400 + 7 * 86400, $due->getTimestamp(), 5, '"After 1 day" counts from the test participant\'s own time, a week ahead.');
    }

    public function testTheClockOfARealParticipantOrAnUnknownAdvanceIsRefused(): void
    {
        $real = $this->participant('tu.refuse.real');
        $test = $this->participant('tu.refuse.test', [], true);
        $this->actAs($this->admin());
        $service = $this->service(AdminTestClockService::class);

        foreach ([[(int) $real->getId(), '1d', 'not_a_test_user'], [(int) $test->getId(), '3 parsecs', 'invalid_advance'], [(int) $test->getId(), '-1d', 'invalid_advance']] as [$userId, $advance, $message]) {
            try {
                $service->set($userId, $advance, false);
                self::fail('Expected 400 ' . $message);
            } catch (ServiceException $e) {
                self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
                self::assertSame($message, $e->getMessage());
            }
        }
        $offset = $this->db()->fetchOne('SELECT test_clock_offset_seconds FROM users WHERE id = :id', ['id' => $real->getId()]);
        self::assertSame(0, self::coerceInt($offset), 'A real participant has no offset.');
    }

    public function testTheClockOfAParticipantNeedsUpdateOnTheirGroup(): void
    {
        $group = (new GroupFactory($this->em))->createGroup('qa_test_clock_group');
        $test = $this->participant('tu.group.test', [$group], true);
        $persona = $this->persona('tu.group.staff', ['admin.user.update']);
        $personaId = (int) $persona['user']->getId();
        $roleId = (int) $persona['role']->getId();
        $groupId = (int) $group->getId();
        $testId = (int) $test->getId();
        $this->em->clear();
        $this->actAs($personaId);

        try {
            $this->service(AdminTestClockService::class)->set($testId, '1d', false);
            self::fail('Expected 403');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_FORBIDDEN, $e->getCode());
        }

        $role = $this->em->find(Role::class, $roleId);
        self::assertInstanceOf(Role::class, $role);
        $this->grants()->grantGroupAccess($role, $groupId, DataAccessSecurityService::PERMISSION_UPDATE);
        $this->em->clear();
        $this->actAs($personaId);
        $answer = $this->service(AdminTestClockService::class)->set($testId, '1d', false);
        self::assertSame(86400, $answer['test_clock_offset_seconds'], 'With update on the group the jump is allowed.');
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\Group;
use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Service\CMS\Admin\AdminUserMembershipService;
use App\Service\Core\LookupService;
use App\Service\Membership\MembershipRecorder;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A group add and a completed registration queue the planning job of their trigger inside the transaction of the change
 * (rule 6.2d, contract C16; P3-A26, F355): committed, the change leaves exactly one queued `action_plan` job that carries the
 * pinned actions, even when nothing runs in the request; rolled back, it leaves neither the membership change nor the job,
 * and nothing runs after the rollback either.
 *
 * Immediate execution is switched off in these tests, so what is queued is only queued: the scheduler tick would run it.
 */
final class ActionPlanInTransactionTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private function group(string $name): Group
    {
        return (new GroupFactory($this->em))->createGroup($name);
    }

    private function users(): UserFactory
    {
        return new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
    }

    /**
     * @param array<string, mixed> $triggerConfig
     */
    private function triggerAction(string $name, string $trigger, array $triggerConfig): int
    {
        return (int) $this->actionWithoutTable(
            $name,
            $this->config([$this->block('qaintxblock' . substr(md5($name), 0, 8), [$this->emailJob('qaintxjob' . substr(md5($name), 0, 10))])]),
            $trigger,
            $triggerConfig,
        )->getId();
    }

    /**
     * The planning jobs that wait for the scheduler tick.
     *
     * @return list<array<string, mixed>>
     */
    private function queuedPlans(): array
    {
        return array_values(array_filter($this->planningJobRows(), static fn (array $plan): bool => $plan['status'] === 'queued'));
    }

    private function currentRef(int $actionId): string
    {
        $version = self::coerceInt($this->db()->fetchOne("SELECT MAX(version) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id", ['id' => $actionId]));

        return sprintf('action:%d@v%d', $actionId, $version);
    }

    /**
     * @param array<string, mixed> $plan a row of {@see self::planningJobRows()}
     * @return list<string> the action refs the plan pinned
     */
    private function pinnedRefs(array $plan): array
    {
        $refs = [];
        foreach (self::asList($this->json($plan['config'])['actions'] ?? null) as $pin) {
            $refs[] = self::asString(self::asArray($pin)['action_ref'] ?? null);
        }
        sort($refs);

        return $refs;
    }

    private function isMember(int $userId, int $groupId): bool
    {
        return $this->db()->fetchOne('SELECT 1 FROM rel_groups_users WHERE id_users = :u AND id_groups = :g', ['u' => $userId, 'g' => $groupId]) !== false;
    }

    public function testAnAdminGroupAddLeavesOneQueuedPlanningJobWithThePinnedActions(): void
    {
        $this->planInProcess(false);
        $group = $this->group('qa_intx_admin_group');
        $user = $this->participant('intx.admin');
        $actionId = $this->triggerAction('qa_intx_joined_admin', 'group_joined', ['group_ids' => [(int) $group->getId()]]);
        $other = $this->triggerAction('qa_intx_joined_other', 'group_joined', ['group_ids' => [(int) $this->group('qa_intx_other_group')->getId()]]);

        $this->service(AdminUserMembershipService::class)->addGroupsToUser((int) $this->admin()->getId(), (int) $user->getId(), [(int) $group->getId()]);
        $this->em->clear();

        $plans = $this->queuedPlans();
        self::assertCount(1, $plans, 'The change committed with exactly one planning job.');
        self::assertSame([$this->currentRef($actionId)], $this->pinnedRefs($plans[0]), 'It pins the action that matched, at the version it had then; the action of another group is not in it.');
        self::assertSame('group_joined', $this->json($plans[0]['config'])['trigger'] ?? null);
        self::assertSame([], $this->jobRows($actionId), 'Nothing is planned before the tick runs the job.');
        self::assertSame([], $this->jobRows($other));

        $this->runJob(self::coerceInt($plans[0]['id']));
        self::assertCount(1, $this->jobRows($actionId), 'The tick plans it, once.');
    }

    public function testATaskJobGroupAddLeavesOneQueuedPlanningJobWithThePinnedActions(): void
    {
        $this->planInProcess(false);
        $group = $this->group('qa_intx_task_group');
        $user = $this->participant('intx.task');
        $joined = $this->triggerAction('qa_intx_joined_task', 'group_joined', ['group_ids' => [(int) $group->getId()]]);
        $adder = (int) $this->action('qa_intx_adder', $this->config([
            $this->block('qaintxadderblock1', [$this->addGroupJob('qaintxaddergroup01', [(int) $group->getId()])]),
        ]))->getId();

        $this->saveRecord($user);
        $first = $this->queuedPlans();
        self::assertCount(1, $first, 'The record only queued its own planning job.');
        $this->runJob(self::coerceInt($first[0]['id']));
        $tasks = $this->jobRows($adder, 'queued');
        self::assertCount(1, $tasks, 'The plan queued the add_group job; with nothing running in the request it still waits.');
        self::assertFalse($this->isMember((int) $user->getId(), (int) $group->getId()));
        self::assertSame([], $this->queuedPlans(), 'No other planning job is queued yet.');

        $this->runJob(self::coerceInt($tasks[0]['id']));

        self::assertTrue($this->isMember((int) $user->getId(), (int) $group->getId()), 'The task job added the group.');
        $plans = $this->queuedPlans();
        self::assertCount(1, $plans, 'The group add of the task job left exactly one queued planning job.');
        self::assertSame([$this->currentRef($joined)], $this->pinnedRefs($plans[0]));
        self::assertSame('group_joined', $this->json($plans[0]['config'])['trigger'] ?? null);
    }

    public function testACompletedRegistrationLeavesOneQueuedPlanningJobWithThePinnedActions(): void
    {
        $this->planInProcess(false);
        $named = $this->group('qa_intx_reg_named');
        $user = $this->participant('intx.register');
        $namedAction = $this->triggerAction('qa_intx_registered_named', 'user_registered', ['group_ids' => [(int) $named->getId()]]);
        $anyAction = $this->triggerAction('qa_intx_registered_any', 'user_registered', []);
        $otherAction = $this->triggerAction('qa_intx_registered_other', 'user_registered', ['group_ids' => [(int) $this->group('qa_intx_reg_other')->getId()]]);

        $this->register((int) $user->getId(), $named);
        $this->em->clear();

        $plans = $this->queuedPlans();
        self::assertCount(1, $plans, 'A registration leaves one planning job for all the actions it triggers.');
        $expected = [$this->currentRef($namedAction), $this->currentRef($anyAction)];
        sort($expected);
        self::assertSame($expected, $this->pinnedRefs($plans[0]), 'It pins both actions that react, not the one of another group.');
        self::assertStringNotContainsString('action:' . $otherAction . '@', implode(',', $this->pinnedRefs($plans[0])));
    }

    /** @return iterable<string, array{bool}> */
    public static function inProcessModes(): iterable
    {
        yield 'nothing runs in the request' => [false];
        yield 'the planning job would run right after the commit' => [true];
    }

    #[DataProvider('inProcessModes')]
    public function testARolledBackGroupAddLeavesNeitherTheMembershipNorAPlanningJob(bool $inProcess): void
    {
        $this->planInProcess($inProcess);
        $group = $this->group('qa_intx_rb_admin_group');
        $user = $this->participant('intx.rb.admin');
        $actionId = $this->triggerAction('qa_intx_rb_joined', 'group_joined', ['group_ids' => [(int) $group->getId()]]);
        $service = $this->service(AdminUserMembershipService::class);
        $adminId = (int) $this->admin()->getId();
        $userId = (int) $user->getId();
        $groupId = (int) $group->getId();

        $this->rollBackAfter(function () use ($service, $adminId, $userId, $groupId): void {
            $service->addGroupsToUser($adminId, $userId, [$groupId]);
            self::assertTrue($this->isMember($userId, $groupId), 'Inside the transaction the change is there.');
            self::assertCount(1, $this->planningJobRows(), 'And the planning job is queued with it.');
        });

        self::assertFalse($this->isMember($userId, $groupId), 'The rolled back change left no membership.');
        self::assertSame([], $this->planningJobRows(), 'And no planning job.');
        self::assertSame([], $this->jobRows($actionId));
        self::assertSame([], $this->triggerLogRows($actionId), 'Nothing ran after the rollback.');
    }

    #[DataProvider('inProcessModes')]
    public function testARolledBackRegistrationLeavesNeitherTheGroupNorAPlanningJob(bool $inProcess): void
    {
        $this->planInProcess($inProcess);
        $named = $this->group('qa_intx_rb_reg_group');
        $user = $this->participant('intx.rb.register');
        $actionId = $this->triggerAction('qa_intx_rb_registered', 'user_registered', ['group_ids' => [(int) $named->getId()]]);
        $userId = (int) $user->getId();
        $groupId = (int) $named->getId();

        $this->rollBackAfter(function () use ($named, $userId, $groupId): void {
            $this->register($userId, $named);
            self::assertTrue($this->isMember($userId, $groupId), 'Inside the transaction the registration is there.');
            self::assertCount(1, $this->planningJobRows(), 'And its planning job is queued with it.');
        });

        self::assertFalse($this->isMember($userId, $groupId), 'The rolled back registration left no membership.');
        self::assertSame([], $this->planningJobRows(), 'And no planning job.');
        self::assertSame([], $this->jobRows($actionId));
        self::assertSame([], $this->triggerLogRows($actionId));
    }

    /** Add the user to the group the way a registration does: one change, recorded as a registration. */
    private function register(int $userId, Group $group): void
    {
        $users = $this->users();
        $user = $this->em->getRepository(User::class)->find($userId);
        self::assertNotNull($user);
        $this->service(MembershipRecorder::class)->around(
            $userId,
            LookupService::DATA_REVISION_SOURCES_ADMIN,
            static function () use ($users, $user, $group): void {
                $users->addToGroup($user, $group);
            },
            registration: true,
        );
    }

    /** Run the change inside a transaction of the test's own, and roll that transaction back instead of committing it. */
    private function rollBackAfter(callable $change): void
    {
        $connection = $this->db();
        $connection->beginTransaction();
        try {
            $change();
        } finally {
            $connection->rollBack();
            $this->em->clear();
        }
    }
}

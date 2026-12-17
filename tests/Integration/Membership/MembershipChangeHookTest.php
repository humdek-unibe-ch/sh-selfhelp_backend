<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Membership;

use App\Entity\Group;
use App\Entity\Role;
use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Service\Core\LookupService;
use App\Service\Core\TaskJobExecutorService;
use App\Service\Membership\MembershipChanged;
use App\Service\Membership\RegistrationCompleted;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\Membership\QaMembershipChangeHook;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Every path that changes the groups or the roles of a user calls the membership hooks inside the transaction of the
 * change, after the `membership` revision was written and before the commit (contract C2, F292, F294): the admin
 * screens (one user, bulk, CSV import), task jobs, the command line, and registration with its own event. A hook that
 * throws rolls the whole change back: neither the membership nor its revision stays.
 */
#[PhpUnitGroup('integration')]
final class MembershipChangeHookTest extends QaWebTestCase
{
    private const API = '/cms-api/v1';

    private EntityManagerInterface $em;
    private Group $groupA;
    private Group $groupB;
    private Role $role;
    private User $target;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $groups = new GroupFactory($this->em);
        $this->groupA = $groups->createGroup('qa_mem_hook_a');
        $this->groupB = $groups->createGroup('qa_mem_hook_b');
        $this->role = (new RoleFactory($this->em))->createRole('qa_mem_hook_role');
        $this->target = (new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class)))
            ->createUser('qa.mem.hook@example.test', 'QA hook user');
    }

    protected function tearDown(): void
    {
        QaMembershipChangeHook::reset();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function pathProvider(): iterable
    {
        yield 'admin adds groups' => ['groups-add'];
        yield 'admin removes groups' => ['groups-remove'];
        yield 'admin adds roles' => ['roles-add'];
        yield 'admin removes roles' => ['roles-remove'];
        yield 'admin updates a user' => ['user-update'];
        yield 'admin creates a user' => ['user-create'];
        yield 'bulk add to a group' => ['bulk-add'];
        yield 'bulk remove from a group' => ['bulk-remove'];
        yield 'csv import' => ['csv-import'];
        yield 'task job' => ['task-job'];
        yield 'command line' => ['command-line'];
    }

    #[DataProvider('pathProvider')]
    public function testTheHookRunsInsideTheTransactionAfterTheRevisionOnEveryPath(string $path): void
    {
        $this->prepare($path);

        QaMembershipChangeHook::start();
        $userId = $this->runPath($path);

        $calls = QaMembershipChangeHook::calls();
        self::assertCount(1, $calls, "Path '{$path}' calls the hook once.");
        $call = $calls[0];
        self::assertSame('changed', $call['type']);
        self::assertTrue($call['in_transaction'], "Path '{$path}': the hook runs inside a transaction.");
        self::assertTrue($call['revision_visible'], "Path '{$path}': the membership revision is written before the hook is called.");
        $event = $call['event'];
        self::assertInstanceOf(MembershipChanged::class, $event);
        self::assertSame($userId, $event->userId);
        self::assertSame('membership:' . $userId . '@v' . $this->currentMembershipVersion($userId), $event->membershipRef, "Path '{$path}': the event names the revision the change wrote.");
        self::assertNotSame(
            [],
            array_merge($event->addedGroupIds, $event->removedGroupIds, $event->addedRoleIds, $event->removedRoleIds),
            "Path '{$path}': the event lists what changed: " . json_encode($event),
        );
    }

    public function testTheDoorOfTheChangeComesWithTheEvent(): void
    {
        QaMembershipChangeHook::start();
        $this->runPath('task-job');
        $this->runPath('user-update');

        $doors = array_map(static fn (array $call): string => $call['event'] instanceof MembershipChanged ? $call['event']->door : '', QaMembershipChangeHook::calls());
        self::assertSame([LookupService::DATA_REVISION_SOURCES_JOB, LookupService::DATA_REVISION_SOURCES_ADMIN], $doors);
    }

    public function testRegistrationCallsTheHookWithItsOwnEvent(): void
    {
        $this->client->disableReboot();
        $admin = $this->loginAsQaAdmin();
        $generated = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/registration-codes/generate', [
            'count' => 1,
            'group_ids' => [(int) $this->groupA->getId()],
        ], $admin), 201);
        $codes = is_array($generated['codes'] ?? null) ? $generated['codes'] : [];
        $first = is_array($codes[0] ?? null) ? $codes[0] : [];
        $code = $this->coerceString($first['code'] ?? '');
        $registerPageId = $this->coerceInt($this->em->getConnection()->fetchOne("SELECT id FROM pages WHERE keyword = 'register' LIMIT 1"));

        QaMembershipChangeHook::start();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/auth/register', [
            'page_id' => $registerPageId,
            'email' => 'qa.mem.register@example.test',
            'code' => $code,
        ]), 201);

        $calls = QaMembershipChangeHook::calls();
        self::assertCount(1, $calls);
        self::assertSame('registered', $calls[0]['type'], 'A registration is its own event.');
        self::assertTrue($calls[0]['in_transaction']);
        self::assertTrue($calls[0]['revision_visible']);
        $event = $calls[0]['event'];
        self::assertInstanceOf(RegistrationCompleted::class, $event);
        self::assertContains((int) $this->groupA->getId(), $event->groupIds);
        self::assertSame($this->userIdByEmail('qa.mem.register@example.test'), $event->userId);
    }

    public function testAHookThatThrowsRollsARegistrationBack(): void
    {
        $this->client->disableReboot();
        $admin = $this->loginAsQaAdmin();
        $generated = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/admin/registration-codes/generate', [
            'count' => 1,
            'group_ids' => [(int) $this->groupA->getId()],
        ], $admin), 201);
        $codes = is_array($generated['codes'] ?? null) ? $generated['codes'] : [];
        $first = is_array($codes[0] ?? null) ? $codes[0] : [];
        $code = $this->coerceString($first['code'] ?? '');
        $registerPageId = $this->coerceInt($this->em->getConnection()->fetchOne("SELECT id FROM pages WHERE keyword = 'register' LIMIT 1"));

        QaMembershipChangeHook::start(failing: true);
        $envelope = $this->jsonRequest('POST', self::API . '/auth/register', [
            'page_id' => $registerPageId,
            'email' => 'qa.mem.register.rollback@example.test',
            'code' => $code,
        ]);

        self::assertGreaterThanOrEqual(400, $envelope['status'] ?? 0, 'The registration failed.');
        self::assertNull($this->userIdByEmail('qa.mem.register.rollback@example.test'), 'No account stays.');
        self::assertSame(
            0,
            $this->coerceInt($this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM validation_codes WHERE code = :code AND consumed IS NOT NULL", ['code' => $code])),
            'The code is not consumed.',
        );
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rollbackPathProvider(): iterable
    {
        yield 'admin adds groups' => ['groups-add'];
        yield 'admin adds roles' => ['roles-add'];
        yield 'admin creates a user' => ['user-create'];
        yield 'task job' => ['task-job'];
    }

    #[DataProvider('rollbackPathProvider')]
    public function testAHookThatThrowsLeavesNeitherTheChangeNorTheRevision(string $path): void
    {
        $this->prepare($path);
        $before = $this->membershipState($path);

        QaMembershipChangeHook::start(failing: true);
        try {
            $this->runPath($path);
        } catch (\Throwable) {
            // A path that is not an HTTP call raises; an HTTP call answers with an error.
        }

        self::assertSame($before, $this->membershipState($path), "Path '{$path}': a hook that throws leaves the memberships and the revisions as they were.");
        self::assertCount(1, QaMembershipChangeHook::calls(), 'The hook was reached (it recorded itself before it threw).');
    }

    // -- paths ------------------------------------------------------------------

    /** Put the state a path needs before the hook starts recording. */
    private function prepare(string $path): void
    {
        $users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
        match ($path) {
            'groups-remove', 'bulk-remove' => $users->addToGroup($this->target, $this->groupA),
            'roles-remove' => $this->target->addRole($this->role),
            default => null,
        };
        if ($path === 'roles-remove') {
            $this->em->flush();
        }
        $this->em->clear();
    }

    /**
     * Run a path and return the id of the user whose membership it changed.
     */
    private function runPath(string $path): int
    {
        $admin = $this->loginAsQaAdmin();
        $userId = (int) $this->target->getId();
        $groupA = (int) $this->groupA->getId();
        $groupB = (int) $this->groupB->getId();
        $roleId = (int) $this->role->getId();

        switch ($path) {
            case 'groups-add':
                $this->jsonRequest('POST', self::API . "/admin/users/{$userId}/groups", ['group_ids' => [$groupA]], $admin);
                break;
            case 'groups-remove':
                $this->jsonRequest('DELETE', self::API . "/admin/users/{$userId}/groups", ['group_ids' => [$groupA]], $admin);
                break;
            case 'roles-add':
                $this->jsonRequest('POST', self::API . "/admin/users/{$userId}/roles", ['role_ids' => [$roleId]], $admin);
                break;
            case 'roles-remove':
                $this->jsonRequest('DELETE', self::API . "/admin/users/{$userId}/roles", ['role_ids' => [$roleId]], $admin);
                break;
            case 'user-update':
                $this->jsonRequest('PUT', self::API . "/admin/users/{$userId}", ['group_ids' => [$groupB]], $admin);
                break;
            case 'user-create':
                $this->jsonRequest('POST', self::API . '/admin/users', [
                    'email' => 'qa.mem.hook.created@example.test',
                    'name' => 'QA created',
                    'user_name' => 'qa_mem_hook_created',
                    'password' => 'QaMemHook!2026',
                    'group_ids' => [$groupA],
                ], $admin);
                $userId = $this->userIdByEmail('qa.mem.hook.created@example.test') ?? 0;
                break;
            case 'bulk-add':
                $this->jsonRequest('POST', self::API . '/admin/users/bulk-add-to-group', ['user_ids' => [$userId], 'group_ids' => [$groupA]], $admin);
                break;
            case 'bulk-remove':
                $this->jsonRequest('POST', self::API . '/admin/users/bulk-remove-from-group', ['user_ids' => [$userId], 'group_ids' => [$groupA]], $admin);
                break;
            case 'csv-import':
                $csv = tempnam(sys_get_temp_dir(), 'qa_mem_import');
                self::assertIsString($csv);
                file_put_contents($csv, "email,name,user_name,groups\nqa.mem.hook.imported@example.test,QA imported,qa_mem_hook_imported,qa_mem_hook_a\n");
                $this->client->request('POST', self::API . '/admin/users/import', [], [
                    'file' => new UploadedFile($csv, 'users.csv', 'text/csv', null, true),
                ], ['HTTP_AUTHORIZATION' => 'Bearer ' . $admin]);
                $userId = $this->userIdByEmail('qa.mem.hook.imported@example.test') ?? 0;
                break;
            case 'task-job':
                $this->service(TaskJobExecutorService::class)->execute($this->taskJob(), LookupService::TRANSACTION_BY_BY_SYSTEM);
                break;
            case 'command-line':
                $kernel = self::$kernel;
                self::assertNotNull($kernel);
                $application = new Application($kernel);
                $application->setAutoExit(false);
                $tester = new CommandTester($application->find('app:create-admin-user'));
                $tester->execute([
                    'email' => 'qa.mem.hook.cli@example.test',
                    'display-name' => 'QA cli',
                    '--password' => 'QaMemHook!2026',
                    '--group' => 'qa_mem_hook_a',
                ], ['interactive' => false]);
                $userId = $this->userIdByEmail('qa.mem.hook.cli@example.test') ?? 0;
                break;
            default:
                self::fail("Unknown path '{$path}'.");
        }

        return $userId;
    }

    private function taskJob(): ScheduledJob
    {
        $user = $this->em->getRepository(User::class)->find((int) $this->target->getId());
        self::assertInstanceOf(User::class, $user);

        return (new ScheduledJobFactory($this->em))->create(
            LookupService::JOB_TYPES_TASK,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $user,
            new \DateTime('now', new \DateTimeZone('UTC')),
            'qa_mem_hook_task_job',
            ['task' => ['task_type' => 'add_group', 'groups' => ['qa_mem_hook_a']]],
        );
    }

    // -- state ------------------------------------------------------------------

    private function userIdByEmail(string $email): ?int
    {
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => $email]);

        return is_numeric($id) ? (int) $id : null;
    }

    private function currentMembershipVersion(int $userId): int
    {
        return $this->coerceInt($this->em->getConnection()->fetchOne(
            "SELECT COALESCE(MAX(version), 0) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'membership'") . " AND item_id = :id",
            ['id' => $userId],
        ));
    }

    /**
     * What a rolled-back path must leave unchanged: the number of membership revisions, the group and role links
     * and the users that exist.
     *
     * @return array<string, int>
     */
    private function membershipState(string $path): array
    {
        $connection = $this->em->getConnection();
        $email = match ($path) {
            'user-create' => 'qa.mem.hook.created@example.test',
            default => 'qa.mem.hook@example.test',
        };

        return [
            'revisions' => $this->coerceInt($connection->fetchOne("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'membership'") . "")),
            'group_links' => $this->coerceInt($connection->fetchOne('SELECT COUNT(*) FROM rel_groups_users')),
            'role_links' => $this->coerceInt($connection->fetchOne('SELECT COUNT(*) FROM rel_roles_users')),
            'target_users' => $this->coerceInt($connection->fetchOne('SELECT COUNT(*) FROM users WHERE email = :email', ['email' => $email])),
        ];
    }
}

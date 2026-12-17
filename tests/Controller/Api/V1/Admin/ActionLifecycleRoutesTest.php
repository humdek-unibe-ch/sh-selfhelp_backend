<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataTable;
use App\Entity\Lookup;
use App\Entity\User;
use App\Service\Core\AttentionService;
use App\Service\Core\LookupService;
use App\Service\Core\UnfinishedJobService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The routes the actions rework added: pause, resume, dry run, history, compare, trigger logs, restore, the
 * needs-attention list, the decision about a delivery nobody knows, and the test clock (contracts C5, C11, C13, C18).
 *
 * Each one has an `api_routes` row with the permission it is guarded by (and the create route moved to
 * `admin.action.create`), refuses everybody who lacks it (403) and anonymous callers (401) before anything is read or
 * changed, and answers with its schema. The staff personas built here show that a neighbouring right does not stand in:
 * `admin.action.update` does not create an action, and reading the scheduled jobs does not decide a delivery.
 */
#[Group('security')]
final class ActionLifecycleRoutesTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use PermissionMatrixProvider;

    private const API = '/cms-api/v1/admin';
    private const READER_EMAIL = 'qa.alr.reader@tpfwb.test';
    private const UPDATER_EMAIL = 'qa.alr.updater@tpfwb.test';

    /** Every route of this task and the one permission that guards it. */
    private const ROUTE_PERMISSIONS = [
        'admin_actions_create' => 'admin.action.create',
        'admin_actions_pause' => 'admin.action.update',
        'admin_actions_resume' => 'admin.action.update',
        'admin_actions_dry_run' => 'admin.action.read',
        'admin_actions_restore' => 'admin.action.delete',
        'admin_actions_history' => 'admin.action.read',
        'admin_actions_compare' => 'admin.action.read',
        'admin_actions_trigger_logs' => 'admin.action.read',
        'admin_scheduled_jobs_resolve_delivery' => 'admin.scheduled_job.manage',
        'admin_attention_list' => 'admin.scheduled_job.read',
        'admin_attention_resolve' => 'admin.scheduled_job.manage',
        'admin_users_test_clock' => 'admin.user.update',
    ];

    private EntityManagerInterface $em;
    private Connection $db;
    private int $tableId;
    private int $finishedId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();

        $table = new DataTable(new \DateTimeImmutable('now'));
        $table->setName('qa_alr_table');
        $table->setDisplayName('QA action routes table');
        $table->setTimestamp(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->em->persist($table);
        $this->em->flush();
        $this->tableId = (int) $table->getId();

        $trigger = $this->em->getRepository(Lookup::class)->findOneBy([
            'typeCode' => LookupService::ACTION_TRIGGER_TYPES,
            'lookupCode' => LookupService::ACTION_TRIGGER_TYPES_FINISHED,
        ]);
        self::assertInstanceOf(Lookup::class, $trigger);
        $this->finishedId = (int) $trigger->getId();

        // Two staff users: one reads the scheduled jobs (and nothing else), one holds every action right but create.
        $roles = new RoleFactory($this->em);
        $users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
        $reader = $roles->createRole('qa_alr_reader_role');
        $roles->grantPermission($reader, 'admin.scheduled_job.read');
        $users->createUser(self::READER_EMAIL, 'QA routes reader', roles: [$reader]);
        $updater = $roles->createRole('qa_alr_updater_role');
        foreach (['admin.action.read', 'admin.action.update', 'admin.action.delete', 'admin.scheduled_job.read'] as $permission) {
            $roles->grantPermission($updater, $permission);
        }
        $users->createUser(self::UPDATER_EMAIL, 'QA routes updater', roles: [$updater]);
    }

    // -- the matrix ---------------------------------------------------------------------------------------------

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array<string, mixed>|null}>
     */
    public static function routeProvider(): iterable
    {
        yield 'actions create' => ['POST', '/cms-api/v1/admin/actions', ['name' => 'qa_alr_probe', 'id_action_trigger_types' => 1, 'config' => ['blocks' => []]]];
        yield 'actions pause' => ['POST', '/cms-api/v1/admin/actions/1/pause', null];
        yield 'actions resume' => ['POST', '/cms-api/v1/admin/actions/1/resume', null];
        yield 'actions dry run' => ['POST', '/cms-api/v1/admin/actions/1/dry-run', null];
        yield 'actions restore' => ['POST', '/cms-api/v1/admin/actions/1/restore', null];
        yield 'actions history' => ['GET', '/cms-api/v1/admin/actions/1/history', null];
        yield 'actions compare' => ['GET', '/cms-api/v1/admin/actions/1/compare?from=1&to=2', null];
        yield 'actions trigger logs' => ['GET', '/cms-api/v1/admin/actions/1/trigger-logs', null];
        yield 'jobs resolve delivery' => ['POST', '/cms-api/v1/admin/scheduled-jobs/1/resolve-delivery', ['outcome' => 'sent', 'note' => 'qa-perm-probe']];
        yield 'attention list' => ['GET', '/cms-api/v1/admin/attention', null];
        yield 'attention resolve' => ['POST', '/cms-api/v1/admin/attention/1/resolve', ['note' => 'qa-perm-probe']];
        yield 'users test clock' => ['POST', '/cms-api/v1/admin/users/1/test-clock', ['advance' => '1d']];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('routeProvider')]
    public function testForbiddenForNonAdmins(string $method, string $uri, ?array $body): void
    {
        $this->assertForbiddenForNonAdmins($method, $uri, $body);
    }

    public function testEveryRouteIsRegisteredWithItsOneExistingPermission(): void
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT ar.route_name, p.name AS permission FROM api_routes ar'
            . ' JOIN rel_api_routes_permissions rarp ON rarp.id_api_routes = ar.id'
            . ' JOIN permissions p ON p.id = rarp.id_permissions'
            . ' WHERE ar.route_name IN (:names) AND ar.version = :version ORDER BY ar.route_name, p.name',
            ['names' => array_keys(self::ROUTE_PERMISSIONS), 'version' => 'v1'],
            ['names' => ArrayParameterType::STRING],
        );

        $found = [];
        foreach ($rows as $row) {
            $found[$this->coerceString($row['route_name'])][] = $this->coerceString($row['permission']);
        }
        $expected = array_map(static fn (string $permission): array => [$permission], self::ROUTE_PERMISSIONS);
        ksort($found);
        ksort($expected);
        self::assertSame($expected, $found, 'Each route has an api_routes row and exactly one permission, an existing one.');
    }

    public function testTheNewPermissionsExistAndTheRolesThatMayUpdateActionsHoldThem(): void
    {
        $holders = fn (string $permission): array => array_map(
            $this->coerceString(...),
            $this->db->fetchFirstColumn(
                'SELECT r.name FROM roles r JOIN rel_permissions_roles rpr ON rpr.id_roles = r.id JOIN permissions p ON p.id = rpr.id_permissions'
                . ' WHERE p.name = :permission AND r.name NOT LIKE :qa ORDER BY r.name',
                ['permission' => $permission, 'qa' => 'qa\_%'],
            ),
        );

        $updaters = $holders('admin.action.update');
        self::assertNotSame([], $updaters, 'A role holds admin.action.update.');
        foreach (['admin.action.create', 'admin.action.arms.read'] as $permission) {
            self::assertSame(1, $this->coerceInt($this->db->fetchOne('SELECT COUNT(*) FROM permissions WHERE name = :name', ['name' => $permission])), $permission . ' exists.');
            self::assertSame($updaters, $holders($permission), 'The roles that may update actions hold ' . $permission . ' too.');
        }
        self::assertSame(
            0,
            $this->coerceInt($this->db->fetchOne(
                "SELECT COUNT(*) FROM api_routes ar JOIN rel_api_routes_permissions rarp ON rarp.id_api_routes = ar.id JOIN permissions p ON p.id = rarp.id_permissions WHERE p.name = 'admin.action.arms.read'",
            )),
            'The right to see the arms guards no route: it decides what the other routes show.',
        );
    }

    public function testRightsNextToTheOneNeededDoNotStandIn(): void
    {
        // admin.action.update does not create an action.
        $updater = $this->loginAs(self::UPDATER_EMAIL);
        $this->assertEnvelope403($this->jsonRequest('POST', self::API . '/actions', $this->actionBody('qa_alr_no_create'), $updater));

        // Reading the scheduled jobs lists what needs attention but decides nothing.
        $reader = $this->loginAs(self::READER_EMAIL);
        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/attention', null, $reader));
        $this->assertEnvelope403($this->jsonRequest('POST', self::API . '/attention/1/resolve', ['note' => 'qa'], $reader));
        $this->assertEnvelope403($this->jsonRequest('POST', self::API . '/scheduled-jobs/1/resolve-delivery', ['outcome' => 'sent', 'note' => 'qa'], $reader));
        // Nor does it reach the action routes.
        $this->assertEnvelope403($this->jsonRequest('GET', self::API . '/actions/1/history', null, $reader));
        $this->assertEnvelope403($this->jsonRequest('POST', self::API . '/users/1/test-clock', ['advance' => '1d'], $reader));
    }

    // -- the action routes ----------------------------------------------------------------------------------------

    public function testTheActionRoutesAnswerTheirSchemas(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/actions', $this->actionBody('qa_alr_flow'), $admin), Response::HTTP_CREATED);
        $actionId = $this->coerceInt($created['id'] ?? null);
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::API . "/actions/{$actionId}", ['name' => 'qa_alr_flow_renamed'], $admin));

        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/actions/{$actionId}/history", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');
        self::assertSame(2, $history['total'], 'The create and the rename are two versions.');

        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/actions/{$actionId}/compare?from=1&to=2", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/actions/action_compare_envelope');
        $this->assertEnvelope400($this->jsonRequest('GET', self::API . "/actions/{$actionId}/compare", null, $admin));

        $paused = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/actions/{$actionId}/pause", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/actions/action_state_envelope');
        self::assertIsString($paused['paused_at'] ?? null, 'A paused action says since when.');
        $resumed = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/actions/{$actionId}/resume", ['overdue' => 'skip'], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/actions/action_state_envelope');
        self::assertArrayHasKey('paused_at', $resumed);
        self::assertNull($resumed['paused_at'], 'A running action has no pause date.');
        self::assertGreaterThan($paused['version'] ?? 0, $resumed['version'] ?? 0, 'Pausing and resuming each write a version.');
        $this->assertEnvelope400($this->jsonRequest('POST', self::API . "/actions/{$actionId}/resume", ['overdue' => 'maybe'], $admin));

        $userId = $this->coerceInt($this->db->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => QaBaselineFixture::QA_USER_EMAIL]));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/actions/{$actionId}/dry-run", ['user_id' => $userId], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/actions/action_dry_run_envelope');
        $this->assertEnvelopeError($this->jsonRequest('POST', self::API . "/actions/{$actionId}/dry-run", ['record_ref' => 'page:1@v1'], $admin), Response::HTTP_BAD_REQUEST);

        $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/actions/{$actionId}/trigger-logs", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/actions/action_trigger_logs_envelope');

        // A live action is not restorable; a deleted one is.
        $this->assertEnvelope404($this->jsonRequest('POST', self::API . "/actions/{$actionId}/restore", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/actions/{$actionId}", null, $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/actions/{$actionId}/restore", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/restored');
    }

    public function testAnActionThatDoesNotExistAnswers404OnEveryActionRoute(): void
    {
        $admin = $this->loginAsQaAdmin();
        foreach ([
            ['POST', '/actions/999999999/pause', null],
            ['POST', '/actions/999999999/resume', null],
            ['POST', '/actions/999999999/dry-run', null],
            ['POST', '/actions/999999999/restore', null],
            ['GET', '/actions/999999999/history', null],
            ['GET', '/actions/999999999/compare?from=1&to=2', null],
            ['GET', '/actions/999999999/trigger-logs', null],
            ['POST', '/scheduled-jobs/999999999/resolve-delivery', ['outcome' => 'sent', 'note' => 'qa']],
            ['POST', '/attention/999999999/resolve', ['note' => 'qa']],
            ['POST', '/users/999999999/test-clock', ['advance' => '1d']],
        ] as [$method, $path, $body]) {
            $this->assertEnvelope404($this->jsonRequest($method, self::API . $path, $body, $admin));
        }
    }

    // -- attention, delivery and the test clock -----------------------------------------------------------------

    public function testTheAttentionListAndItsResolveRouteAnswerTheirSchemas(): void
    {
        $admin = $this->loginAsQaAdmin();
        $actionId = $this->coerceInt($this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/actions', $this->actionBody('qa_alr_attention'), $admin), Response::HTTP_CREATED)['id'] ?? null);
        $this->service(AttentionService::class)->open('paused_overdue', ['action_id' => $actionId], ['overdue_count' => 2]);

        $open = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/attention', null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/attention/attention_list');
        $item = $this->itemOf($open, $actionId);
        self::assertSame('paused_overdue', $item['kind'] ?? null);

        $resolved = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . '/attention/' . $this->coerceInt($item['id'] ?? null) . '/resolve', ['note' => 'qa looked at it'], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/attention/attention_item');
        self::assertSame('qa looked at it', $resolved['note'] ?? null);

        self::assertNull($this->itemOf($this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/attention', null, $admin)), $actionId), 'A resolved item leaves the open list.');
        $closed = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . '/attention?status=resolved', null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/attention/attention_list');
        self::assertNotNull($this->itemOf($closed, $actionId), 'It shows in the resolved list.');

        $this->assertEnvelope400($this->jsonRequest('POST', self::API . '/attention/' . $this->coerceInt($item['id'] ?? null) . '/resolve', ['note' => ''], $admin));
    }

    public function testResolveDeliveryAnswersItsSchemaForSentAndResend(): void
    {
        $admin = $this->loginAsQaAdmin();
        $sent = $this->unknownDelivery('qa_alr_unknown_sent');
        $resend = $this->unknownDelivery('qa_alr_unknown_resend');

        $done = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/scheduled-jobs/{$sent}/resolve-delivery", ['outcome' => 'sent', 'note' => 'qa: the mail arrived'], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/scheduled_jobs/delivery_resolved');
        self::assertSame('done', $this->asArray($done['status'] ?? null)['code'] ?? null);
        self::assertSame('delivery_confirmed', $done['reason'] ?? null);

        $queued = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/scheduled-jobs/{$resend}/resolve-delivery", ['outcome' => 'resend', 'note' => 'qa: it did not'], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/scheduled_jobs/delivery_resolved');
        self::assertSame('queued', $this->asArray($queued['status'] ?? null)['code'] ?? null);
        self::assertSame(2, $queued['attempt'] ?? null, 'A resend is the next attempt.');

        // A job whose delivery is known has nothing to decide.
        $this->assertEnvelopeError($this->jsonRequest('POST', self::API . "/scheduled-jobs/{$sent}/resolve-delivery", ['outcome' => 'sent', 'note' => 'qa again'], $admin), Response::HTTP_CONFLICT);
        $this->assertEnvelope400($this->jsonRequest('POST', self::API . "/scheduled-jobs/{$resend}/resolve-delivery", ['outcome' => 'maybe', 'note' => 'qa'], $admin));
    }

    public function testTheTestClockMovesATestUserOnlyAndAnswersItsSchema(): void
    {
        $admin = $this->loginAsQaAdmin();
        $users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
        $tester = $users->createUser('qa.alr.tester@tpfwb.test', 'QA clock tester');
        $tester->setIsTest(true);
        $this->em->flush();
        $testerId = (int) $tester->getId();
        $realId = $this->coerceInt($this->db->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => QaBaselineFixture::QA_USER_EMAIL]));

        $moved = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/users/{$testerId}/test-clock", ['advance' => '1d'], $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/users/test_clock');
        self::assertSame(86400, $moved['test_clock_offset_seconds'] ?? null);
        $again = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/users/{$testerId}/test-clock", ['advance' => '2h'], $admin));
        self::assertSame(86400 + 7200, $again['test_clock_offset_seconds'] ?? null, 'Advances add up.');
        $reset = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/users/{$testerId}/test-clock", ['reset' => true], $admin));
        self::assertSame(0, $reset['test_clock_offset_seconds'] ?? null);

        // A real participant keeps the real time.
        $refused = $this->jsonRequest('POST', self::API . "/users/{$realId}/test-clock", ['advance' => '1d'], $admin);
        $this->assertEnvelope400($refused);
        self::assertSame('not_a_test_user', $this->asArray($refused['data'] ?? null)['code'] ?? null);
        $this->assertEnvelope400($this->jsonRequest('POST', self::API . "/users/{$testerId}/test-clock", ['advance' => 'tomorrow'], $admin));
        $this->assertEnvelope400($this->jsonRequest('POST', self::API . "/users/{$testerId}/test-clock", ['advance' => '1d', 'reset' => true], $admin));
    }

    // -- helpers --------------------------------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function actionBody(string $name): array
    {
        return [
            'name' => $name,
            'id_action_trigger_types' => $this->finishedId,
            'id_data_tables' => $this->tableId,
            'config' => ['blocks' => []],
        ];
    }

    /**
     * The item of the action in the list the route answered, if it is there.
     *
     * @param array<string, mixed> $list
     *
     * @return array<string, mixed>|null
     */
    private function itemOf(array $list, int $actionId): ?array
    {
        foreach ($this->asList($list['items'] ?? null) as $row) {
            $item = $this->asArray($row);
            if (($item['action_id'] ?? null) === $actionId) {
                return $item;
            }
        }

        return null;
    }

    /** A send job that was left running past the limit and is marked by the stale tick. */
    private function unknownDelivery(string $description): int
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $jobId = (int) (new ScheduledJobFactory($this->em))->createDueQueuedEmailJob($user, $description)->getId();
        $this->db->executeStatement(
            "UPDATE scheduled_jobs SET id_job_status = (SELECT id FROM lookups WHERE type_code = 'scheduledJobsStatus' AND lookup_code = 'running'),
                    date_started = :started WHERE id = :id",
            ['started' => gmdate('Y-m-d H:i:s', time() - 7200), 'id' => $jobId],
        );
        self::assertGreaterThanOrEqual(1, $this->service(UnfinishedJobService::class)->markStaleRunningJobs(600));
        $this->em->clear();

        return $jobId;
    }
}

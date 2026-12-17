<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Membership;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Group;
use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Service\CMS\DataRevision\RecordRevisionAdapter;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Core\TaskJobExecutorService;
use App\Service\Revision\Kind\MembershipRevisionAdapter;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The groups and the roles of a user have a history (contract C2, F292, F294): a task job adds a group, an
 * administrator adds another one and takes the first one away, and the history of the user's memberships lists the
 * three versions with the door and the actor of each. A record the user saved in between names the version of the
 * membership that was current then, so "which groups did the author belong to" can be answered later.
 */
#[PhpUnitGroup('integration')]
final class MembershipJournalTest extends QaWebTestCase
{
    use AssertsResponseSchema;

    private const API = '/cms-api/v1';
    private const TABLE = 'qa_mem_journal_table';

    private EntityManagerInterface $em;
    private Group $groupA;
    private Group $groupB;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $groups = new GroupFactory($this->em);
        $this->groupA = $groups->createGroup('qa_mem_journal_a');
        $this->groupB = $groups->createGroup('qa_mem_journal_b');
        $this->member = (new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class)))
            ->createUser('qa.mem.journal@example.test', 'QA journal member');
    }

    public function testAJobAnAdminAndAnAdminAgainLeaveThreeVersionsWithDoorAndActor(): void
    {
        $admin = $this->loginAsQaAdmin();
        $userId = (int) $this->member->getId();
        $groupA = (int) $this->groupA->getId();
        $groupB = (int) $this->groupB->getId();
        $tables = new DataTableFactory($this->em, $this->service(DataService::class));

        // 1. A task job adds group A: version 1, through the door "job".
        $this->service(TaskJobExecutorService::class)->execute($this->groupJob(), LookupService::TRANSACTION_BY_BY_SYSTEM);

        // 2. The member saves a record: it names the membership as it is now (v1).
        $between = $tables->addRow(self::TABLE, ['qa_field' => 'between'], $userId);

        // 3. An administrator adds group B (v2), then takes group A away (v3).
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::API . "/admin/users/{$userId}/groups", ['group_ids' => [$groupB]], $admin));
        $this->assertEnvelopeSuccess($this->jsonRequest('DELETE', self::API . "/admin/users/{$userId}/groups", ['group_ids' => [$groupA]], $admin));

        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::API . "/admin/users/{$userId}/memberships/history", null, $admin));
        $this->assertLastResponseMatchesSchema('responses/admin/revision_history');

        self::assertSame(3, $history['total']);
        self::assertSame(3, $history['current_version']);
        $items = array_map(fn (mixed $item): array => $this->asArray($item), $this->asList($history['items'] ?? null));
        self::assertSame([3, 2, 1], array_map(fn (array $item): int => $this->asInt($item['version'] ?? null), $items), 'Newest first.');

        $adminId = $this->userIdByEmail(QaBaselineFixture::QA_ADMIN_EMAIL);
        [$removed, $added, $job] = $items;
        self::assertSame(LookupService::DATA_REVISION_SOURCES_JOB, $job['source'], 'Version 1 came through the door of a job.');
        self::assertSame('job', $job['actor_kind']);
        self::assertSame(LookupService::DATA_REVISION_SOURCES_ADMIN, $added['source'], 'Version 2 came through the admin screens.');
        self::assertSame('user', $added['actor_kind']);
        self::assertSame($adminId, $this->asArray($added['actor'] ?? null)['id'] ?? null, 'The administrator is the actor of version 2.');
        self::assertSame(LookupService::DATA_REVISION_SOURCES_ADMIN, $removed['source']);
        self::assertSame($adminId, $this->asArray($removed['actor'] ?? null)['id'] ?? null, 'The administrator is the actor of version 3.');

        // What the user held at each version.
        $journal = $this->service(RevisionJournal::class);
        self::assertSame([$groupA], $this->groupsAt($journal, $userId, 1));
        self::assertSame([$groupA, $groupB], $this->groupsAt($journal, $userId, 2));
        self::assertSame([$groupB], $this->groupsAt($journal, $userId, 3));

        // The record saved between the job and the administrator names version 1.
        self::assertSame(
            MembershipRevisionAdapter::refOf($userId, 1),
            $this->membershipRefOfRecord($between),
            'The record names the membership version that was current when it was written.',
        );

        // A record saved after the last change names version 3.
        $after = $tables->addRow(self::TABLE, ['qa_field' => 'after'], $userId);
        self::assertSame(MembershipRevisionAdapter::refOf($userId, 3), $this->membershipRefOfRecord($after));
    }

    public function testTheHistoryOfAnUnknownUserIsNotFound(): void
    {
        $admin = $this->loginAsQaAdmin();

        $this->assertEnvelope404($this->jsonRequest('GET', self::API . '/admin/users/999999999/memberships/history', null, $admin));
    }

    // -- helpers ----------------------------------------------------------------

    private function groupJob(): ScheduledJob
    {
        return (new ScheduledJobFactory($this->em))->create(
            LookupService::JOB_TYPES_TASK,
            LookupService::SCHEDULED_JOBS_STATUS_QUEUED,
            $this->member,
            new \DateTime('now', new \DateTimeZone('UTC')),
            'qa_mem_journal_task_job',
            ['task' => ['task_type' => 'add_group', 'groups' => ['qa_mem_journal_a']]],
        );
    }

    /**
     * @return list<int> the groups of the user at a version, sorted
     */
    private function groupsAt(RevisionJournal $journal, int $userId, int $version): array
    {
        $part = $journal->stateAt(MembershipRevisionAdapter::KIND, $userId, $version)[RevisionPart::identityOf('groups', null)] ?? null;
        self::assertInstanceOf(RevisionPart::class, $part, "Version {$version} holds groups.");
        $ids = json_decode($part->value, true);
        self::assertIsArray($ids);
        $ids = array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids);
        sort($ids);

        return $ids;
    }

    private function membershipRefOfRecord(int $recordId): ?string
    {
        $ref = $this->em->getConnection()->fetchOne(
            'SELECT membership_ref FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :id ORDER BY version DESC LIMIT 1',
            ['kind' => RecordRevisionAdapter::KIND, 'id' => $recordId],
        );

        return is_string($ref) ? $ref : null;
    }

    private function userIdByEmail(string $email): int
    {
        return $this->coerceInt($this->em->getConnection()->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => $email]));
    }
}

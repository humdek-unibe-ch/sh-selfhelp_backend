<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Action;
use App\Entity\DataTable;
use App\Entity\Group;
use App\Entity\Page;
use App\Entity\Role;
use App\Entity\Section;
use App\Entity\User;
use App\Repository\LookupCodeSql;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Fixtures and request helpers of the participant timeline tests (contract C7), for a {@see QaWebTestCase} that also uses
 * {@see InteractsWithFormLists}: a participant in a managed group, a form list that allows entries on behalf, an
 * interviewer who may make them, staff callers with more or less access to the timeline, and rows written straight into
 * the tables the timeline reads, at times a test chooses (so the order of a story never depends on the clock).
 *
 * @phpstan-type TimelineWorld array{page: Page, list: Section, tableId: int, managed: Group, elsewhere: Group, unrelated: Group, participant: User, interviewer: User}
 */
trait InteractsWithTimeline
{
    private const TIMELINE_ROUTE = '/cms-api/v1/admin/users/%d/timeline';

    /**
     * A participant in a managed group and an interviewer who may enter records for that group on its behalf, with the
     * form list (one text input, `title`) they enter them in. Nothing has happened to the participant yet.
     *
     * @return TimelineWorld
     */
    private function timelineWorld(string $prefix): array
    {
        [$page, $list, $tableId] = $this->declaredList($prefix, ['title' => []], ['allow_on_behalf' => '1']);

        $groups = new GroupFactory($this->em);
        $managed = $groups->createGroup($prefix . '_managed');
        $elsewhere = $groups->createGroup($prefix . '_elsewhere');
        $unrelated = $groups->createGroup($prefix . '_unrelated');
        $subject = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $subject);

        $roles = new RoleFactory($this->em);
        $role = $roles->createRole($prefix . '_interviewer');
        $roles->grantPermission($role, 'form.on_behalf');
        $grants = $this->timelineGrants();
        $grants->grantGroupAccess($role, (int) $managed->getId(), DataAccessSecurityService::PERMISSION_UPDATE);

        $users = $this->timelineUsers();
        $interviewer = $users->createUser('qa.tl.' . $prefix . '.interviewer@tpfwb.test', 'Ivy Interviewer', [$subject], [$role]);
        $participant = $users->createUser('qa.tl.' . $prefix . '.participant@tpfwb.test', 'Pat Participant', [$managed, $subject]);
        $grants->assignRoleToUser($interviewer, $role);

        return [
            'page' => $page,
            'list' => $list,
            'tableId' => $tableId,
            'managed' => $managed,
            'elsewhere' => $elsewhere,
            'unrelated' => $unrelated,
            'participant' => $participant,
            'interviewer' => $interviewer,
        ];
    }

    /**
     * A staff person who may open the timeline route (`admin.user.read`) and holds exactly the access the arguments name:
     * read on the participant's group (or only on a group they are not in), read on the table of the records, the permission to
     * read scheduled jobs, the permission to see arms.
     *
     * Make the person before the first request of the test: a request drops the identity map, and a user made after it
     * would meet lookups the map no longer knows. Sign in with `loginAs()` afterwards.
     *
     * @param TimelineWorld $world
     *
     * @return string the e-mail address to sign in with
     */
    private function timelineStaff(string $slug, array $world, bool $group = true, bool $table = true, bool $jobs = true, bool $arms = false): string
    {
        $roles = new RoleFactory($this->em);
        $role = $roles->createRole('qa_tl_' . $slug);
        $roles->grantPermission($role, 'admin.user.read');
        if ($jobs) {
            $roles->grantPermission($role, 'admin.scheduled_job.read');
        }
        if ($arms) {
            $roles->grantPermission($role, 'admin.action.arms.read');
        }

        $grants = $this->timelineGrants();
        $grants->grantGroupAccess($role, (int) ($group ? $world['managed'] : $world['unrelated'])->getId(), DataAccessSecurityService::PERMISSION_READ);
        if ($table) {
            $grants->grantDataTableAccess($role, $world['tableId'], DataAccessSecurityService::PERMISSION_READ);
        }

        $user = $this->timelineUsers()->createUser('qa.tl.' . $slug . '@tpfwb.test', 'QA ' . $slug, [], [$role]);
        $grants->assignRoleToUser($user, $role);

        return (string) $user->getEmail();
    }

    /**
     * Give the staff person made by {@see self::timelineStaff()} the view grant on one action. It is a separate step because
     * the action of a story is made after the first request of a test, and a staff person must be made before it.
     */
    private function timelineAllowAction(string $slug, int $actionId): void
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => 'qa_tl_' . $slug]);
        self::assertInstanceOf(Role::class, $role, 'The staff person has a role of their own');
        $this->timelineGrants()->grantActionAccess($role, $actionId, DataAccessSecurityService::PERMISSION_READ);
    }

    /**
     * Enter a record through the form list, as the signed-in person: for themselves, or on behalf of a participant.
     *
     * @param TimelineWorld $world
     *
     * @return int the id of the record
     */
    private function timelineSubmit(string $token, array $world, string $value, ?User $onBehalf = null): int
    {
        $body = [
            'page_id' => (int) $world['page']->getId(),
            'section_id' => (int) $world['list']->getId(),
            'form_data' => ['title' => $value],
        ];
        if ($onBehalf !== null) {
            $body['on_behalf_of'] = $onBehalf->getPublicId();
        }

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/forms/submit', $body, $token));

        return $this->internalRecordId($this->publicRecordId($data['record_id'] ?? null, 'The submit names the record it made'));
    }

    /**
     * An action of the form's table that mails the participant when an entry is finished. It is made after the entries
     * (a write of the form drops the identity map, so the table is read afresh) and so plans nothing for them.
     *
     * @param TimelineWorld $world
     */
    private function timelineAction(array $world, string $name): Action
    {
        $table = $this->em->find(DataTable::class, $world['tableId']);
        self::assertInstanceOf(DataTable::class, $table);

        return (new ActionFactory($this->em))->createAction(
            $table,
            LookupService::ACTION_TRIGGER_TYPES_FINISHED,
            ActionFactory::immediateEmailConfig('Thanks', 'We received your entry.'),
            $name,
        );
    }

    /** Put every revision of a record at a moment (`2026-03-01 10:00:00`, UTC). */
    private function timelineStampRecord(int $recordId, string $at): void
    {
        $this->db->executeStatement(
            "UPDATE revisions SET created_at = :at WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND item_id = :id",
            ['at' => $at, 'id' => $recordId],
        );
    }

    /**
     * Write a job of a participant straight into `scheduled_jobs`. The row is an email job that is due and was
     * planned at the same moment; `$values` replaces any column.
     *
     * @param array<string, scalar|null> $values column => value
     *
     * @return int the id of the job
     */
    private function timelineJob(User $user, string $plannedAt, array $values = []): int
    {
        $this->db->insert('scheduled_jobs', $values + [
            'public_id' => PublicId::generate(),
            'id_users' => (int) $user->getId(),
            'id_subject_users' => (int) $user->getId(),
            'id_job_types' => $this->timelineLookup(LookupService::JOB_TYPES, LookupService::JOB_TYPES_EMAIL),
            'id_job_status' => $this->timelineStatus(LookupService::SCHEDULED_JOBS_STATUS_QUEUED),
            'date_create' => $plannedAt,
            'date_to_be_executed' => $plannedAt,
            'description' => 'qa timeline job',
            'config' => '{}',
            'attempt' => 1,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** The id of a job status lookup (`done`, `failed`, `skipped`, `cancelled`, `deleted`, ...). */
    private function timelineStatus(string $code): int
    {
        return $this->timelineLookup(LookupService::SCHEDULED_JOBS_STATUS, $code);
    }

    private function timelineLookup(string $typeCode, string $code): int
    {
        $id = $this->service(LookupService::class)->getLookupIdByCode($typeCode, $code);
        self::assertNotNull($id, sprintf('The lookup %s/%s exists', $typeCode, $code));

        return $id;
    }

    /** Make a job the reminder of another job. */
    private function timelineReminder(int $reminderJobId, int $parentJobId): void
    {
        $this->db->insert('scheduled_job_reminders', ['id_scheduled_jobs' => $reminderJobId, 'id_parent_scheduled_jobs' => $parentJobId]);
    }

    /**
     * Write a trigger log of an action that planned nothing.
     *
     * @param array<string, mixed> $outcome further keys of the outcome (`arm`, `blocks`, `inputs`); they replace the plain ones
     *
     * @return int the id of the log
     */
    private function timelineSkip(int $actionId, User $user, string $at, ?string $recordRef, string $reason = 'condition_false', array $outcome = []): int
    {
        $this->db->insert('action_trigger_logs', [
            'id_actions' => $actionId,
            'action_ref' => sprintf('action:%d@v1', $actionId),
            'record_ref' => $recordRef,
            'id_users' => (int) $user->getId(),
            'trigger_type' => 'finished',
            'occurred_at' => $at,
            'outcome' => json_encode(array_merge(['planned' => false, 'reason' => $reason, 'blocks' => []], $outcome), JSON_THROW_ON_ERROR),
        ]);

        return (int) $this->db->lastInsertId();
    }

    /**
     * Ask for a page of the timeline of a user.
     *
     * @return array<string, mixed> the decoded answer
     */
    private function timelineRequest(string $token, int $userId, string $query = ''): array
    {
        return $this->jsonRequest('GET', sprintf(self::TIMELINE_ROUTE, $userId) . ($query === '' ? '' : '?' . $query), null, $token);
    }

    /**
     * The events of a successful answer, in the order the server gave them.
     *
     * @param array<string, mixed> $envelope
     *
     * @return list<array<string, mixed>>
     */
    private function timelineEvents(array $envelope): array
    {
        $events = [];
        foreach (self::asList($this->assertEnvelopeSuccess($envelope)['events'] ?? null, 'The answer carries a list of events') as $event) {
            $events[] = self::asArray($event, 'An event is an object');
        }

        return $events;
    }

    /**
     * The cursor of a successful answer: a string when more events follow, null when this page ends the timeline. The
     * answer always carries the key.
     *
     * @param array<string, mixed> $envelope
     */
    private function timelineNextCursor(array $envelope): ?string
    {
        $data = $this->assertEnvelopeSuccess($envelope);
        self::assertArrayHasKey('next_cursor', $data, 'The answer always names the next cursor, null when there is none');
        $cursor = $data['next_cursor'];
        self::assertTrue($cursor === null || is_string($cursor), 'The cursor is a string or null');

        return $cursor;
    }

    /**
     * The ids of the events of a successful answer, in order.
     *
     * @param array<string, mixed> $envelope
     *
     * @return list<string>
     */
    private function timelineIds(array $envelope): array
    {
        return array_map(static fn (array $event): string => self::asString($event['id'] ?? null, 'An event has an id'), $this->timelineEvents($envelope));
    }

    /**
     * One event of a successful answer by its id.
     *
     * @param array<string, mixed> $envelope
     *
     * @return array<string, mixed>
     */
    private function timelineEvent(array $envelope, string $id): array
    {
        foreach ($this->timelineEvents($envelope) as $event) {
            if (($event['id'] ?? null) === $id) {
                return $event;
            }
        }
        self::fail(sprintf('The timeline has no event "%s"; it has: %s', $id, implode(', ', $this->timelineIds($envelope))));
    }

    /**
     * The links of an event as the answer gives them.
     *
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private function timelineLinks(array $event): array
    {
        return self::asArray($event['links'] ?? null, 'An event has links');
    }

    private function timelineGrants(): RoleDataAccessFactory
    {
        return new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        );
    }

    private function timelineUsers(): UserFactory
    {
        return new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Service\Action\ActionBlinding;
use App\Service\Activity\ActivityTimelineSource;
use App\Service\CMS\Admin\Timeline\JobTimelineSource;
use App\Service\CMS\Admin\Timeline\MembershipTimelineSource;
use App\Service\CMS\Admin\Timeline\RecordTimelineSource;
use App\Service\CMS\Admin\Timeline\TimelineEvent;
use App\Service\CMS\Admin\Timeline\TimelineLinker;
use App\Service\CMS\Admin\Timeline\TimelineSql;
use App\Service\CMS\Admin\Timeline\TimelineViewer;
use App\Service\CMS\Admin\Timeline\TimelineWindow;
use App\Service\CMS\Admin\Timeline\TriggerTimelineSource;
use App\Service\CMS\OnBehalf\UserLabel;
use App\Service\Core\LookupService;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The timeline of one participant (contract C7): what happened to and around them, newest first, in one list.
 *
 * Five streams are merged by their place in time ({@see \App\Service\CMS\Admin\Timeline\TimelinePosition}): the revisions of
 * the records they own and those entered for them on behalf, the trigger skips and the jobs of the actions, and the
 * groups and roles they joined and left. Each stream reads one bounded page, so the cost of a page does not depend on how
 * much happened to the participant (rule 11).
 *
 * Access is decided in three steps. The caller must hold read on one of the participant's groups, otherwise the answer is
 * `404` (not `403`: whether the user exists is not told to a caller who may not see them). Each line is then clear or
 * neutral by what the caller may read: a record by the read grant on its table, an automation line by the permission to
 * read scheduled jobs. Last, a caller who may not see arms (C10) sees the job and the skip of a randomized action
 * without its arm, block and texts.
 *
 * A request narrowed to one action (`action_id`, decision of 2026-11-29) holds the events that name that action: its jobs
 * and the skips of its triggers, any version of it. The records and the memberships name no action, so they are not read.
 * A caller who may not view the action, or may not read scheduled jobs, gets an empty page: neither an error nor neutral
 * lines, which would still tell which action the participant's jobs belong to.
 */
final class AdminUserTimelineService
{
    private const PERM_JOB_READ = 'admin.scheduled_job.read';
    private const PERM_ACTIVITY_READ = 'admin.activity.read';

    public function __construct(
        private readonly Connection $connection,
        private readonly AdminUserGuard $userGuard,
        private readonly CallerHoldingsService $holdings,
        private readonly ActionBlinding $blinding,
        private readonly LookupService $lookups,
        private readonly RecordTimelineSource $records,
        private readonly MembershipTimelineSource $memberships,
        private readonly TriggerTimelineSource $triggers,
        private readonly JobTimelineSource $jobs,
        private readonly ActivityTimelineSource $activity,
        private readonly TimelineLinker $linker,
    ) {
    }

    /**
     * One page of the timeline of a participant.
     *
     * @return array{
     *     subject: array{user_id: int, label: string, is_test: bool, test_clock_offset_seconds: int},
     *     events: list<array<string, mixed>>,
     *     next_cursor: string|null
     * }
     *
     * @throws ServiceException 404 when the participant does not exist or the caller holds no read on their groups
     */
    public function timeline(int $callerId, int $userId, TimelineWindow $window): array
    {
        $subject = $this->subject($userId);
        if ($subject === null || !$this->userGuard->canAccessUser($callerId, $userId, DataAccessSecurityService::PERMISSION_READ)) {
            throw ServiceException::withText('user_not_found', 'User not found', Response::HTTP_NOT_FOUND);
        }

        $viewer = new TimelineViewer(
            $callerId,
            $this->holdings->holdsPermission($callerId, self::PERM_JOB_READ),
            $this->blinding->applies(),
            $this->holdings,
            $this->lookups->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_DATA_TABLE) ?? 0,
            $this->lookups->getLookupIdByCode(LookupService::RESOURCE_TYPES, LookupService::RESOURCE_TYPES_ACTION) ?? 0,
        );

        $events = $window->actionId === null
            ? [
                ...$this->records->collect($userId, $window, $viewer),
                ...$this->memberships->collect($userId, $window, $viewer),
                ...$this->triggers->collect($userId, $window, $viewer),
                ...$this->jobs->collect($userId, $window, $viewer),
                ...($this->holdings->holdsPermission($callerId, self::PERM_ACTIVITY_READ)
                    ? $this->activity->collect($userId, $window, $viewer)
                    : []),
            ]
            : $this->eventsOfAction($userId, $window->actionId, $window, $viewer);

        // Every source over-reads by one event, so the merged list tells whether a further page exists.
        $events = array_values(array_filter($events, static fn (TimelineEvent $event): bool => TimelineSql::inside($event->position, $window)));
        usort($events, static fn (TimelineEvent $a, TimelineEvent $b): int => $b->position->compare($a->position));

        $more = count($events) > $window->limit;
        $page = array_slice($events, 0, $window->limit);
        $last = $page === [] ? null : $page[count($page) - 1];

        return [
            'subject' => $subject,
            'events' => array_map(static fn (TimelineEvent $event): array => $event->toArray(), $this->linker->link($page, $userId, $viewer)),
            'next_cursor' => $more && $last !== null ? $last->position->encode() : null,
        ];
    }

    /**
     * The events that name one action: its jobs and the skips of its triggers (each source filters in its own query, before
     * its `LIMIT`, so the page and its cursor follow the filtered stream).
     *
     * @return list<TimelineEvent> up to `limit + 1` events per stream; none when the caller may not view the action or may not read jobs
     */
    private function eventsOfAction(int $userId, int $actionId, TimelineWindow $window, TimelineViewer $viewer): array
    {
        if (!$viewer->mayReadJobs || !$viewer->mayViewAction($actionId)) {
            return [];
        }

        return [
            ...$this->triggers->collect($userId, $window, $viewer),
            ...$this->jobs->collect($userId, $window, $viewer),
        ];
    }

    /**
     * The header of the timeline: who it is about, whether they are a test participant, and how far their clock is moved.
     *
     * @return array{user_id: int, label: string, is_test: bool, test_clock_offset_seconds: int}|null null when there is no such user
     */
    private function subject(int $userId): ?array
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT u.id, %s AS label, u.is_test, u.test_clock_offset_seconds FROM users u WHERE u.id = :id', UserLabel::sql('u')),
            ['id' => $userId],
        );
        if ($row === false) {
            return null;
        }

        $isTest = TimelineSql::int($row['is_test']) === 1;

        return [
            'user_id' => TimelineSql::int($row['id']),
            'label' => TimelineSql::text($row['label']) ?? 'User ' . $userId,
            'is_test' => $isTest,
            // A real participant lives in real time; the offset only means something for a test participant.
            'test_clock_offset_seconds' => $isTest ? TimelineSql::int($row['test_clock_offset_seconds']) : 0,
        ];
    }
}

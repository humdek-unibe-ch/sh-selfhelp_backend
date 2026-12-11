<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

use App\Repository\LookupCodeSql;
use App\Service\Action\ActionBlinding;
use App\Service\CMS\OnBehalf\UserLabel;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\MembershipRevisionAdapter;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The membership events of the participant timeline: the groups and roles the participant joined or left, one event
 * for each id that came or went, read from the `membership` revisions of the journal (contract C2, C7).
 *
 * A revision can hold several changes, so a page of revisions may hold more events than rows; the source reads
 * revisions until it has the events one page needs. A change made by a job of a randomized action shows the neutral
 * text to a blinded caller, with no group, no job and no block (contract C19).
 */
final class MembershipTimelineSource
{
    private const PATH_GROUPS = 'groups';
    private const PATH_ROLES = 'roles';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<TimelineEvent> at least `limit + 1` events when the window holds that many, newest revision first
     */
    public function collect(int $userId, TimelineWindow $window, TimelineViewer $viewer): array
    {
        $paths = $this->pathsWanted($window);
        if ($paths === []) {
            return [];
        }

        $events = [];
        $after = null;
        $batch = $window->limit + 1;
        while (count($events) < $window->limit + 1) {
            $rows = $this->rows($userId, $paths, $window, $after, $batch);
            if ($rows === []) {
                break;
            }
            array_push($events, ...$this->events($userId, $rows, $window, $viewer));
            if (count($rows) < $batch) {
                break;
            }
            $last = $rows[count($rows) - 1];
            $after = ['at' => TimelineSql::text($last['created_at']) ?? '', 'id' => TimelineSql::int($last['id'])];
        }

        return $events;
    }

    /** @return list<string> the parts of a membership the requested kinds are about */
    private function pathsWanted(TimelineWindow $window): array
    {
        $paths = [];
        if ($window->wantsAny(TimelineKind::GroupJoined, TimelineKind::GroupLeft)) {
            $paths[] = self::PATH_GROUPS;
        }
        if ($window->wantsAny(TimelineKind::RoleAdded, TimelineKind::RoleRemoved)) {
            $paths[] = self::PATH_ROLES;
        }

        return $paths;
    }

    /**
     * @param list<string> $paths
     * @param array{at: string, id: int}|null $after the last revision of the previous batch
     *
     * @return list<array<string, mixed>>
     */
    private function rows(int $userId, array $paths, TimelineWindow $window, ?array $after, int $batch): array
    {
        $parameters = ['user' => $userId, 'paths' => $paths, 'baseline' => LookupService::DATA_REVISION_OPERATIONS_BASELINE];
        $continue = '';
        if ($after !== null) {
            $continue = ' AND (r.created_at < :after_at OR (r.created_at = :after_at AND r.id < :after_id))';
            $parameters['after_at'] = $after['at'];
            $parameters['after_id'] = $after['id'];
        }

        $sql = sprintf(
            'SELECT r.id, r.version, r.created_at, r.actor_kind, r.id_users, r.id_scheduled_jobs, %s AS actor_label'
            . ' FROM revisions r'
            . ' JOIN lookups op ON op.id = r.id_operations'
            . ' LEFT JOIN users au ON au.id = r.id_users'
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId("'membership'")
            . ' AND r.item_id = :user AND r.hidden_at IS NULL AND op.lookup_code <> :baseline'
            . ' AND EXISTS (SELECT 1 FROM revision_changes ch WHERE ch.id_revisions = r.id AND ch.is_snapshot = 0 AND ch.path IN (:paths))'
            . '%s%s ORDER BY r.created_at DESC, r.id DESC LIMIT %d',
            UserLabel::sql('au'),
            TimelineSql::window('r.created_at', 'r.id', TimelinePosition::RANK_MEMBERSHIP, $window, 'mem', $parameters, true),
            $continue,
            $batch,
        );

        return array_map(
            TimelineSql::keyed(...),
            $this->connection->fetchAllAssociative($sql, $parameters, ['paths' => ArrayParameterType::STRING]),
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<TimelineEvent>
     */
    private function events(int $userId, array $rows, TimelineWindow $window, TimelineViewer $viewer): array
    {
        $changes = $this->changes($rows);
        $groupIds = [];
        $roleIds = [];
        foreach ($changes as $change) {
            array_push($groupIds, ...$change['groups_joined'], ...$change['groups_left']);
            array_push($roleIds, ...$change['roles_added'], ...$change['roles_removed']);
        }
        $groupNames = $this->names('SELECT id, name FROM `groups` WHERE id IN (:ids)', $groupIds);
        $roleNames = $this->names('SELECT id, name FROM roles WHERE id IN (:ids)', $roleIds);
        $randomized = $viewer->blinded ? $this->randomizedJobs($rows) : [];

        $events = [];
        foreach ($rows as $row) {
            $revisionId = TimelineSql::int($row['id']);
            $seconds = TimelineSql::seconds($row['created_at']);
            $change = $changes[$revisionId] ?? null;
            if ($seconds === null || $change === null) {
                continue;
            }

            $version = TimelineSql::int($row['version']);
            $membershipRef = MembershipRevisionAdapter::refOf($userId, $version);
            $jobId = TimelineSql::intOrNull($row['id_scheduled_jobs']);
            $hideJob = $jobId !== null && isset($randomized[$jobId]);
            $actor = TimelineActor::of(
                TimelineSql::text($row['actor_kind']) ?? '',
                TimelineSql::intOrNull($row['id_users']),
                TimelineSql::text($row['actor_label']),
            );

            $sub = 0;
            foreach ($this->partsOf($change, $groupNames, $roleNames) as [$kind, $noun, $ids, $names]) {
                foreach ($ids as $id) {
                    $position = new TimelinePosition($seconds, TimelinePosition::RANK_MEMBERSHIP, $revisionId, $sub++);
                    if (!$window->wants($kind) || !TimelineSql::inside($position, $window)) {
                        continue;
                    }

                    $name = $names[$id] ?? sprintf('%s %d', ucfirst($noun), $id);
                    $events[] = $hideJob && $noun === 'group'
                        ? $this->neutral($position, $kind, $membershipRef, $actor)
                        : $this->event($position, $kind, $noun, $id, $name, $membershipRef, $version, $jobId, $actor);
                }
            }
        }

        return $events;
    }

    /**
     * What one revision changed, in the order its events are numbered: the groups that came, the groups that went, the
     * roles that came, the roles that went.
     *
     * @param array{groups_joined: list<int>, groups_left: list<int>, roles_added: list<int>, roles_removed: list<int>} $change
     * @param array<int, string> $groupNames
     * @param array<int, string> $roleNames
     *
     * @return list<array{0: TimelineKind, 1: string, 2: list<int>, 3: array<int, string>}> kind, noun, ids, names of the ids
     */
    private function partsOf(array $change, array $groupNames, array $roleNames): array
    {
        return [
            [TimelineKind::GroupJoined, 'group', $change['groups_joined'], $groupNames],
            [TimelineKind::GroupLeft, 'group', $change['groups_left'], $groupNames],
            [TimelineKind::RoleAdded, 'role', $change['roles_added'], $roleNames],
            [TimelineKind::RoleRemoved, 'role', $change['roles_removed'], $roleNames],
        ];
    }

    /**
     * @param array{user_id: int|null, label: string|null, kind: string} $actor
     */
    private function event(TimelinePosition $position, TimelineKind $kind, string $noun, int $id, string $name, string $membershipRef, int $version, ?int $jobId, array $actor): TimelineEvent
    {
        $refs = ['membership_ref' => $membershipRef, $noun . '_id' => $id];
        if ($jobId !== null) {
            $refs['job_id'] = $jobId;
        }

        return new TimelineEvent(
            $position,
            sprintf('%s:%s:%d', $membershipRef, $kind->value, $id),
            $kind,
            $actor,
            $refs,
            match ($kind) {
                TimelineKind::GroupJoined => sprintf('Joined the group "%s"', $name),
                TimelineKind::GroupLeft => sprintf('Left the group "%s"', $name),
                TimelineKind::RoleAdded => sprintf('Got the role "%s"', $name),
                default => sprintf('Lost the role "%s"', $name),
            },
            [$noun => ['id' => $id, 'name' => $name], 'membership_version' => $version],
            true,
            [],
            ['job_id' => $jobId],
        );
    }

    /**
     * A group change made by a job of a randomized action, for a blinded caller: it happened, nothing says which group
     * or which job (the group would give the arm away).
     *
     * @param array{user_id: int|null, label: string|null, kind: string} $actor
     */
    private function neutral(TimelinePosition $position, TimelineKind $kind, string $membershipRef, array $actor): TimelineEvent
    {
        return new TimelineEvent(
            $position,
            sprintf('%s:%s:%d', $membershipRef, $kind->value, $position->sub),
            $kind,
            $actor,
            ['membership_ref' => $membershipRef],
            ActionBlinding::NEUTRAL_GROUP_CHANGE,
            null,
            true,
            [],
            ['job_id' => null],
        );
    }

    /**
     * What each revision of the batch changed, by revision id: the ids that came and went in the groups and in the roles.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array{groups_joined: list<int>, groups_left: list<int>, roles_added: list<int>, roles_removed: list<int>}>
     */
    private function changes(array $rows): array
    {
        $revisionIds = array_map(static fn (array $row): int => TimelineSql::int($row['id']), $rows);

        $groupsJoined = [];
        $groupsLeft = [];
        $rolesAdded = [];
        $rolesRemoved = [];

        if ($revisionIds !== []) {
            $stored = $this->connection->fetchAllAssociative(
                'SELECT ch.id_revisions, ch.path, bv.content AS before_content, av.content AS after_content'
                . ' FROM revision_changes ch'
                . ' LEFT JOIN revision_values bv ON bv.id = ch.id_before_values'
                . ' LEFT JOIN revision_values av ON av.id = ch.id_after_values'
                . ' WHERE ch.id_revisions IN (:ids) AND ch.is_snapshot = 0 AND ch.path IN (:paths)',
                ['ids' => $revisionIds, 'paths' => [self::PATH_GROUPS, self::PATH_ROLES]],
                ['ids' => ArrayParameterType::INTEGER, 'paths' => ArrayParameterType::STRING],
            );
            foreach ($stored as $change) {
                $revisionId = TimelineSql::int($change['id_revisions']);
                $before = $this->ids($change['before_content']);
                $after = $this->ids($change['after_content']);
                $came = array_values(array_diff($after, $before));
                $went = array_values(array_diff($before, $after));
                if ($change['path'] === self::PATH_GROUPS) {
                    $groupsJoined[$revisionId] = $came;
                    $groupsLeft[$revisionId] = $went;
                } else {
                    $rolesAdded[$revisionId] = $came;
                    $rolesRemoved[$revisionId] = $went;
                }
            }
        }

        $result = [];
        foreach ($revisionIds as $id) {
            $result[$id] = [
                'groups_joined' => $groupsJoined[$id] ?? [],
                'groups_left' => $groupsLeft[$id] ?? [],
                'roles_added' => $rolesAdded[$id] ?? [],
                'roles_removed' => $rolesRemoved[$id] ?? [],
            ];
        }

        return $result;
    }

    /** @return list<int> the sorted ids of a stored part (a JSON list of numbers); none when it is empty or unreadable */
    private function ids(mixed $content): array
    {
        $list = TimelineSql::json($content) ?? [];
        $ids = [];
        foreach ($list as $value) {
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $ids[(int) $value] = (int) $value;
            }
        }
        ksort($ids);

        return array_values($ids);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string> id => name
     */
    private function names(string $sql, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        $names = [];
        foreach ($this->connection->fetchAllAssociative($sql, ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]) as $row) {
            $name = TimelineSql::text($row['name']);
            if ($name !== null) {
                $names[TimelineSql::int($row['id'])] = $name;
            }
        }

        return $names;
    }

    /**
     * Which of the jobs that changed a membership belong to a randomized action (they carry the arm of the participant).
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, true> job id => true
     */
    private function randomizedJobs(array $rows): array
    {
        $jobIds = [];
        foreach ($rows as $row) {
            $jobId = TimelineSql::intOrNull($row['id_scheduled_jobs']);
            if ($jobId !== null) {
                $jobIds[$jobId] = $jobId;
            }
        }
        if ($jobIds === []) {
            return [];
        }

        $randomized = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT id FROM scheduled_jobs WHERE id IN (:ids) AND arm IS NOT NULL',
            ['ids' => array_values($jobIds)],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $id) {
            if (is_numeric($id)) {
                $randomized[(int) $id] = true;
            }
        }

        return $randomized;
    }
}

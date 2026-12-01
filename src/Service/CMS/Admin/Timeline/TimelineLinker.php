<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

use App\Service\Core\LookupService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Connects the events of one page of the participant timeline into chains (contract C7): a record that was saved
 * `causes` the jobs it planned and the triggers that planned nothing; a job `causes` its reminders; a job's end (sent,
 * failed, skipped, cancelled, converted) is `caused_by` the job's planning; a job or a skip is `caused_by` the record
 * version that triggered it.
 *
 * The values are event ids, stable across pages: the cause of an event is older than it, so it usually sits on a later
 * page, and the chain stays whole whichever page a client has loaded. A record of somebody else can have caused a job
 * about the participant: its id is named, its event is not on this timeline (`refs.record_ref` names it too).
 *
 * The caller of the timeline sees the chains of the automation only when they may read scheduled jobs: a neutral line
 * has no links. The whole page costs at most three queries, whatever its size: the jobs and the skips each record
 * caused, and the reminders of the jobs of the page.
 */
final class TimelineLinker
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param list<TimelineEvent> $events one page, newest first
     *
     * @return list<TimelineEvent> the same events, in the same order, with their links
     */
    public function link(array $events, int $userId, TimelineViewer $viewer): array
    {
        if (!$viewer->mayReadJobs || $events === []) {
            return $events;
        }

        $recordRefs = [];
        $plannedJobIds = [];
        foreach ($events as $event) {
            if ($event->kind->isRecord() && is_string($event->meta['record_ref'] ?? null)) {
                $recordRefs[$event->meta['record_ref']] = $event->meta['record_ref'];
            }
            if ($event->kind === TimelineKind::JobPlanned && is_int($event->meta['job_id'] ?? null)) {
                $plannedJobIds[] = $event->meta['job_id'];
            }
        }

        $jobsOfRecord = $this->jobsOfRecords(array_values($recordRefs), $userId);
        $skipsOfRecord = $this->skipsOfRecords(array_values($recordRefs), $userId);
        $remindersOfJob = $this->remindersOf($plannedJobIds);

        $linked = [];
        foreach ($events as $event) {
            $linked[] = $event->visible
                ? $event->withLinks($this->linksOf($event, $jobsOfRecord, $skipsOfRecord, $remindersOfJob))
                : $event;
        }

        return $linked;
    }

    /**
     * @param array<string, list<string>> $jobsOfRecord record ref => the planned-job events it caused
     * @param array<string, list<string>> $skipsOfRecord record ref => the trigger-skip events it caused
     * @param array<int, list<string>> $remindersOfJob job id => the planned events of its reminders
     *
     * @return array{caused_by?: string, causes?: list<string>}
     */
    private function linksOf(TimelineEvent $event, array $jobsOfRecord, array $skipsOfRecord, array $remindersOfJob): array
    {
        $recordRef = is_string($event->meta['record_ref'] ?? null) ? $event->meta['record_ref'] : null;
        $jobId = is_int($event->meta['job_id'] ?? null) ? $event->meta['job_id'] : null;
        $parentJobId = is_int($event->meta['parent_job_id'] ?? null) ? $event->meta['parent_job_id'] : null;

        $links = [];
        $causes = [];
        if ($event->kind->isRecord()) {
            if ($recordRef !== null) {
                $causes = [...($skipsOfRecord[$recordRef] ?? []), ...($jobsOfRecord[$recordRef] ?? [])];
            }
        } elseif ($event->kind === TimelineKind::TriggerSkipped) {
            if ($recordRef !== null) {
                $links['caused_by'] = $recordRef;
            }
        } elseif ($event->kind === TimelineKind::JobPlanned) {
            if ($parentJobId !== null) {
                $links['caused_by'] = self::plannedId($parentJobId);
            } elseif ($recordRef !== null) {
                $links['caused_by'] = $recordRef;
            }
            if ($jobId !== null) {
                $causes = $remindersOfJob[$jobId] ?? [];
            }
        } elseif ($event->kind->isAutomation() && $jobId !== null) {
            $links['caused_by'] = self::plannedId($jobId);
        }

        if ($causes !== []) {
            $links['causes'] = $causes;
        }

        return $links;
    }

    /**
     * The planned-job events each record version caused. A reminder is not listed: it is a cause of its parent job.
     *
     * @param list<string> $recordRefs
     *
     * @return array<string, list<string>>
     */
    private function jobsOfRecords(array $recordRefs, int $userId): array
    {
        if ($recordRefs === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT j.id, j.record_ref FROM scheduled_jobs j'
            . ' JOIN lookups jt ON jt.id = j.id_job_types'
            . ' LEFT JOIN scheduled_job_reminders rem ON rem.id_scheduled_jobs = j.id'
            . ' WHERE j.record_ref IN (:refs) AND rem.id IS NULL AND jt.lookup_code <> :plan_type'
            . ' AND (j.id_users = :user OR j.id_subject_users = :user) ORDER BY j.id',
            ['refs' => $recordRefs, 'plan_type' => LookupService::JOB_TYPES_ACTION_PLAN, 'user' => $userId],
            ['refs' => ArrayParameterType::STRING],
        );

        $byRecord = [];
        foreach ($rows as $row) {
            $ref = TimelineSql::text($row['record_ref']);
            if ($ref !== null) {
                $byRecord[$ref][] = self::plannedId(TimelineSql::int($row['id']));
            }
        }

        return $byRecord;
    }

    /**
     * The trigger-skip events each record version caused.
     *
     * @param list<string> $recordRefs
     *
     * @return array<string, list<string>>
     */
    private function skipsOfRecords(array $recordRefs, int $userId): array
    {
        if ($recordRefs === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id, l.record_ref FROM action_trigger_logs l'
            . ' WHERE l.record_ref IN (:refs) AND l.id_users = :user'
            . " AND JSON_EXTRACT(l.outcome, '$.planned') = CAST('false' AS JSON) AND JSON_EXTRACT(l.outcome, '$.reason') IS NOT NULL"
            . ' ORDER BY l.id',
            ['refs' => $recordRefs, 'user' => $userId],
            ['refs' => ArrayParameterType::STRING],
        );

        $byRecord = [];
        foreach ($rows as $row) {
            $ref = TimelineSql::text($row['record_ref']);
            if ($ref !== null) {
                $byRecord[$ref][] = sprintf('trigger_log:%d:skipped', TimelineSql::int($row['id']));
            }
        }

        return $byRecord;
    }

    /**
     * The planned-job events of the reminders each job spawned.
     *
     * @param list<int> $jobIds
     *
     * @return array<int, list<string>>
     */
    private function remindersOf(array $jobIds): array
    {
        $jobIds = array_values(array_unique($jobIds));
        if ($jobIds === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT rem.id_parent_scheduled_jobs AS parent_id, rem.id_scheduled_jobs AS reminder_id'
            . ' FROM scheduled_job_reminders rem WHERE rem.id_parent_scheduled_jobs IN (:ids) ORDER BY rem.id_scheduled_jobs',
            ['ids' => $jobIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $byJob = [];
        foreach ($rows as $row) {
            $byJob[TimelineSql::int($row['parent_id'])][] = self::plannedId(TimelineSql::int($row['reminder_id']));
        }

        return $byJob;
    }

    private static function plannedId(int $jobId): string
    {
        return sprintf('job:%d:planned', $jobId);
    }
}

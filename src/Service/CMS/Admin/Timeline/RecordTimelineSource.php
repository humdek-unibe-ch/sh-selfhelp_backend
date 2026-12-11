<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

use App\Repository\LookupCodeSql;
use App\Service\CMS\OnBehalf\UserLabel;
use App\Service\Core\LookupService;
use App\Service\Revision\ActorKind;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The record events of the participant timeline: every revision of a record the participant owns, and every revision a
 * person made on behalf of somebody else when the participant is that person (contract C7, C6).
 *
 * Two bounded queries (one per stream) read the revision headers newest first, each with the table, the actor, the
 * owner and the number of changed fields joined in, so a page costs the same however many events it holds. A record
 * the caller may not read becomes a neutral line (`visible: false`): its time and kind stay, nothing else does.
 */
final class RecordTimelineSource
{
    private const STREAM_OWNER = 'owner';
    private const STREAM_ON_BEHALF = 'on_behalf';

    /** The kind each revision operation of a record becomes; the baseline (the state before the first change) is no event. */
    private const KIND_OF_OPERATION = [
        LookupService::DATA_REVISION_OPERATIONS_CREATE => TimelineKind::RecordSaved,
        LookupService::DATA_REVISION_OPERATIONS_UPDATE => TimelineKind::RecordSaved,
        LookupService::DATA_REVISION_OPERATIONS_DELETE => TimelineKind::RecordDeleted,
        LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED => TimelineKind::RecordDeleted,
        LookupService::DATA_REVISION_OPERATIONS_RESTORE => TimelineKind::RecordRestored,
        LookupService::DATA_REVISION_OPERATIONS_EXCLUDE => TimelineKind::RecordExcluded,
        LookupService::DATA_REVISION_OPERATIONS_INCLUDE => TimelineKind::RecordIncluded,
    ];

    public const NEUTRAL_TITLE = 'A record in a table you cannot read';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<TimelineEvent> up to `limit + 1` events per stream, newest first within a stream, inside the window
     */
    public function collect(int $userId, TimelineWindow $window, TimelineViewer $viewer): array
    {
        $operations = $this->operationsWanted($window);
        if ($operations === []) {
            return [];
        }

        // A person who enters a record for themselves through the on-behalf door is in both streams: one row, one event.
        $rows = [];
        foreach ([self::STREAM_OWNER, self::STREAM_ON_BEHALF] as $stream) {
            foreach ($this->rows($stream, $userId, $operations, $window) as $row) {
                $rows[TimelineSql::int($row['id'])] = $row;
            }
        }

        $events = [];
        foreach ($rows as $row) {
            $event = $this->event($row, $userId, $viewer);
            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * The revision operations the requested kinds are made of.
     *
     * @return list<string>
     */
    private function operationsWanted(TimelineWindow $window): array
    {
        $operations = [];
        foreach (self::KIND_OF_OPERATION as $operation => $kind) {
            if ($window->wants($kind)) {
                $operations[] = $operation;
            }
        }

        return $operations;
    }

    /**
     * @param list<string> $operations
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $stream, int $userId, array $operations, TimelineWindow $window): array
    {
        $parameters = ['user' => $userId, 'operations' => $operations];
        $stream = $stream === self::STREAM_OWNER
            ? 'r.id_owner_users = :user'
            : "r.id_users = :user AND r.actor_kind = 'on_behalf' AND (r.id_owner_users IS NULL OR r.id_owner_users <> :user)";

        $sql = sprintf(
            'SELECT r.id, r.item_id, r.version, r.created_at, r.actor_kind, r.id_users, r.id_owner_users, r.id_scheduled_jobs,'
            . ' r.content_ref, r.page_ref, r.restored_from_version, r.label, op.lookup_code AS operation, src.lookup_code AS source,'
            . ' %s AS actor_label, %s AS owner_label, dr.id_data_tables AS table_id, dt.name AS table_name, dt.display_name AS table_display_name,'
            . ' (SELECT COUNT(*) FROM revision_changes ch WHERE ch.id_revisions = r.id AND ch.is_snapshot = 0) AS changed_fields'
            . ' FROM revisions r'
            . ' JOIN lookups op ON op.id = r.id_operations'
            . ' JOIN lookups src ON src.id = r.id_sources'
            . ' LEFT JOIN users au ON au.id = r.id_users'
            . ' LEFT JOIN users ou ON ou.id = r.id_owner_users'
            . ' LEFT JOIN data_rows dr ON dr.id = r.item_id'
            . ' LEFT JOIN data_tables dt ON dt.id = dr.id_data_tables'
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId("'record'")
            . ' AND r.hidden_at IS NULL AND op.lookup_code IN (:operations) AND %s%s'
            . ' ORDER BY r.created_at DESC, r.id DESC LIMIT %d',
            UserLabel::sql('au'),
            UserLabel::sql('ou'),
            $stream,
            TimelineSql::window('r.created_at', 'r.id', TimelinePosition::RANK_RECORD, $window, 'rec', $parameters),
            $window->limit + 1,
        );

        $types = ['operations' => ArrayParameterType::STRING];

        return array_map(
            TimelineSql::keyed(...),
            $this->connection->fetchAllAssociative($sql, $parameters, $types),
        );
    }

    /** @param array<string, mixed> $row */
    private function event(array $row, int $subjectId, TimelineViewer $viewer): ?TimelineEvent
    {
        $operation = TimelineSql::text($row['operation']) ?? '';
        $kind = self::KIND_OF_OPERATION[$operation] ?? null;
        $seconds = TimelineSql::seconds($row['created_at']);
        if ($kind === null || $seconds === null) {
            return null;
        }

        $revisionId = TimelineSql::int($row['id']);
        $recordId = TimelineSql::int($row['item_id']);
        $version = TimelineSql::int($row['version']);
        $recordRef = sprintf('record:%d@v%d', $recordId, $version);
        $actorKind = (ActorKind::tryFrom(TimelineSql::text($row['actor_kind']) ?? '') ?? ActorKind::System)->value;
        $position = new TimelinePosition($seconds, TimelinePosition::RANK_RECORD, $revisionId);
        $meta = ['record_ref' => $recordRef, 'record_id' => $recordId, 'job_id' => TimelineSql::intOrNull($row['id_scheduled_jobs'])];

        $tableId = TimelineSql::intOrNull($row['table_id']);
        if ($tableId === null || !$viewer->mayReadTable($tableId)) {
            return new TimelineEvent(
                $position,
                $recordRef,
                $kind,
                ['user_id' => null, 'label' => null, 'kind' => $actorKind],
                [],
                self::NEUTRAL_TITLE,
                null,
                false,
                [],
                $meta,
            );
        }

        $tableName = TimelineSql::text($row['table_name']) ?? 'table ' . $tableId;
        $tableLabel = TimelineSql::text($row['table_display_name']) ?? $tableName;
        $ownerId = TimelineSql::intOrNull($row['id_owner_users']);
        $onBehalf = $actorKind === ActorKind::OnBehalf->value;

        $detail = [
            'table' => ['id' => $tableId, 'name' => $tableName, 'display_name' => $tableLabel],
            'record_id' => $recordId,
            'version' => $version,
            'operation' => $operation,
            'source' => TimelineSql::text($row['source']),
            'changed_fields' => TimelineSql::int($row['changed_fields']),
            'owner' => $ownerId === null ? null : ['user_id' => $ownerId, 'label' => TimelineSql::text($row['owner_label'])],
            'content_ref' => TimelineSql::text($row['content_ref']),
            'page_ref' => TimelineSql::text($row['page_ref']),
            'restored_from_version' => TimelineSql::intOrNull($row['restored_from_version']),
            'reason' => in_array($kind, [TimelineKind::RecordExcluded, TimelineKind::RecordIncluded], true) ? TimelineSql::text($row['label']) : null,
            'entered_on_behalf' => $onBehalf,
        ];

        return new TimelineEvent(
            $position,
            $recordRef,
            $kind,
            TimelineActor::of($actorKind, TimelineSql::intOrNull($row['id_users']), TimelineSql::text($row['actor_label'])),
            ['record_ref' => $recordRef, 'table_id' => $tableId],
            $this->title($kind, $operation, $tableLabel, $onBehalf, $ownerId === $subjectId ? null : TimelineSql::text($row['owner_label'])),
            $detail,
            true,
            [],
            $meta,
        );
    }

    private function title(TimelineKind $kind, string $operation, string $table, bool $onBehalf, ?string $enteredFor): string
    {
        $what = match ($kind) {
            TimelineKind::RecordDeleted => sprintf('Deleted a record in "%s"', $table),
            TimelineKind::RecordRestored => sprintf('Restored a record in "%s"', $table),
            TimelineKind::RecordExcluded => sprintf('Excluded a record in "%s" from the analysis', $table),
            TimelineKind::RecordIncluded => sprintf('Included a record in "%s" in the analysis again', $table),
            default => $operation === LookupService::DATA_REVISION_OPERATIONS_CREATE
                ? sprintf('Saved a new record in "%s"', $table)
                : sprintf('Updated a record in "%s"', $table),
        };

        if ($onBehalf) {
            return $enteredFor !== null ? sprintf('%s, entered for %s', $what, $enteredFor) : $what . ', entered on behalf';
        }

        return $what;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Activity;

use App\Service\CMS\Admin\Timeline\TimelineActor;
use App\Service\CMS\Admin\Timeline\TimelineEvent;
use App\Service\CMS\Admin\Timeline\TimelineKind;
use App\Service\CMS\Admin\Timeline\TimelinePosition;
use App\Service\CMS\Admin\Timeline\TimelineSql;
use App\Service\CMS\Admin\Timeline\TimelineViewer;
use App\Service\CMS\Admin\Timeline\TimelineWindow;
use App\Service\CMS\OnBehalf\UserLabel;
use Doctrine\DBAL\Connection;

/**
 * The activity lines of the participant timeline: one line per page view, with its visible time, and one per click.
 */
final class ActivityTimelineSource
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return list<TimelineEvent> up to `limit + 1` events, newest first, inside the window
     */
    public function collect(int $userId, TimelineWindow $window, TimelineViewer $viewer): array
    {
        unset($viewer);
        if (!$window->wants(TimelineKind::Activity)) {
            return [];
        }

        $parameters = ['user' => $userId];
        $sql = sprintf(
            'SELECT e.id, e.kind, e.id_sections, e.visible_ms, e.started_at, e.page_ref, p.keyword AS page_keyword,'
            . ' %s AS actor_label FROM activity_events e'
            . ' INNER JOIN pages p ON p.id = e.id_pages'
            . ' INNER JOIN users u ON u.id = e.id_users'
            . ' WHERE e.id_users = :user%s ORDER BY e.started_at DESC, e.id DESC LIMIT %d',
            UserLabel::sql('u'),
            TimelineSql::window('e.started_at', 'e.id', TimelinePosition::RANK_ACTIVITY, $window, 'act', $parameters),
            $window->limit + 1,
        );

        $events = [];
        foreach ($this->connection->fetchAllAssociative($sql, $parameters) as $row) {
            $row = TimelineSql::keyed($row);
            $event = $this->event($row, $userId);
            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /** @param array<string, mixed> $row */
    private function event(array $row, int $userId): ?TimelineEvent
    {
        $seconds = $this->seconds($row['started_at'] ?? null);
        if ($seconds === null) {
            return null;
        }

        $id = TimelineSql::int($row['id']);
        $kind = TimelineSql::text($row['kind']) ?? '';
        $keyword = TimelineSql::text($row['page_keyword']) ?? '';
        $sectionId = TimelineSql::intOrNull($row['id_sections'] ?? null);
        $visibleMs = TimelineSql::intOrNull($row['visible_ms'] ?? null);
        $secondsShown = $visibleMs === null ? 0 : (int) round($visibleMs / 1000);
        $title = $kind === 'click'
            ? sprintf('Clicked section %d on %s', $sectionId ?? 0, $keyword)
            : sprintf('Viewed %s (%d s)', $keyword, $secondsShown);

        $refs = [];
        $detail = [
            'kind' => $kind,
            'page_keyword' => $keyword,
            'page_ref' => TimelineSql::text($row['page_ref']),
            'section_id' => $sectionId,
            'visible_ms' => $visibleMs,
        ];

        return new TimelineEvent(
            new TimelinePosition($seconds, TimelinePosition::RANK_ACTIVITY, $id),
            sprintf('activity:%d', $id),
            TimelineKind::Activity,
            TimelineActor::of('user', $userId, TimelineSql::text($row['actor_label'] ?? null)),
            $refs,
            $title,
            $detail,
            true,
        );
    }

    private function seconds(mixed $value): ?int
    {
        $plain = TimelineSql::seconds($value);
        if ($plain !== null) {
            return $plain;
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value, $utc);
        if ($parsed === false) {
            $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', $value, $utc);
        }

        return $parsed === false ? null : $parsed->getTimestamp();
    }
}

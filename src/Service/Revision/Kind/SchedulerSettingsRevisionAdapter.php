<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `scheduler_settings`: the four CMS columns of the runner settings row.
 * Written by {@see \App\Service\Core\ScheduledJobRunnerService}.
 */
final class SchedulerSettingsRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'scheduler_settings';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'scheduler_settings:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM scheduled_job_runner_settings WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT enabled, lock_ttl_seconds, stale_running_after_seconds, retention_max_runs'
            . ' FROM scheduled_job_runner_settings WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'enabled', 'Enabled', $this->text($row['enabled'] ?? null));
        $this->put($state, 'lock_ttl_seconds', 'Lock TTL', $this->text($row['lock_ttl_seconds'] ?? null));
        $this->put($state, 'stale_running_after_seconds', 'Stale after', $this->text($row['stale_running_after_seconds'] ?? null));
        $this->put($state, 'retention_max_runs', 'Retention max runs', $this->text($row['retention_max_runs'] ?? null));

        return $state;
    }
}

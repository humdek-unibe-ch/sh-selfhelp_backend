<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Service\Cache\Core\CacheService;

/**
 * What a change of one job's state clears: the job's cache item and the scheduled-job lists, and the job's entity scope.
 */
class ScheduledJobCacheInvalidator
{
    public function __construct(
        private readonly CacheService $cache,
    ) {
    }

    /**
     * Invalidate scheduled-job cache entries after a state change.
     *
     * @param int $jobId
     *   The scheduled job id whose cache should be invalidated.
     */
    public function invalidateJobCache(int $jobId): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->invalidateItemAndLists("scheduledJob_{$jobId}");

        $this->cache
            ->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SCHEDULED_JOB, $jobId);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Cache;

use App\Service\Cache\Core\CacheService;
use App\Service\Cache\Core\CacheStatsService;
use App\Tests\Support\QaKernelTestCase;

/**
 * Statistics live on Redis counters; reset clears them (P3-A6).
 */
final class CacheStatsResetTest extends QaKernelTestCase
{
    public function testRecordReadResetReadsZero(): void
    {
        /** @var CacheStatsService $stats */
        $stats = self::getContainer()->get(CacheStatsService::class);
        /** @var CacheService $cache */
        $cache = self::getContainer()->get(CacheService::class);

        // Drop leftover Redis entries/generations from earlier tests on this token.
        $cache->withCategory(CacheService::CATEGORY_PAGES)->invalidateCategory();
        $stats->resetStats();

        $probeKey = 'qa_dbf_stats_probe_' . bin2hex(random_bytes(4));
        $read = static fn (): string => $cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->getItem($probeKey, static fn (): string => 'probe');
        $read(); // miss + set
        $read(); // hit

        $before = $stats->getStats(CacheService::CATEGORY_PAGES);
        self::assertSame(1, $before['hit']);

        $stats->resetStats();
        $after = $stats->getStats(CacheService::CATEGORY_PAGES);
        self::assertSame(0, $after['hit']);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Cache\Core\CacheService;
use PHPUnit\Framework\Attributes\Depends;

/**
 * Proves F311 cleanup: a CacheService value written in test A is not visible in
 * test B after the clearing base invalidates the touched category in tearDown.
 *
 * Uses a fixed probe key (not a random one) so a missing clear would make B see
 * A's value. The Redis pools survive DAMA rollback; category invalidation does not.
 */
final class CacheServiceCategoryCleanupTest extends QaCacheClearingKernelTestCase
{
    private const PROBE_KEY = 'qa_f311_cross_test_probe';

    private const PROBE_CATEGORY = CacheService::CATEGORY_DEFAULT;

    public function testA_writesACachedValueAndTracksTheCategory(): void
    {
        $this->touchCacheCategory(self::PROBE_CATEGORY);
        $cache = $this->service(CacheService::class);

        $first = $cache->withCategory(self::PROBE_CATEGORY)->getItem(
            self::PROBE_KEY,
            static fn (): string => 'from-test-a',
        );
        self::assertSame('from-test-a', $first);

        $second = $cache->withCategory(self::PROBE_CATEGORY)->getItem(
            self::PROBE_KEY,
            static fn (): string => 'should-not-run-inside-a',
        );
        self::assertSame('from-test-a', $second, 'the value is cached inside the same test');
    }

    #[Depends('testA_writesACachedValueAndTracksTheCategory')]
    public function testB_doesNotSeeTheValueFromTestA(): void
    {
        $this->touchCacheCategory(self::PROBE_CATEGORY);
        $cache = $this->service(CacheService::class);

        $value = $cache->withCategory(self::PROBE_CATEGORY)->getItem(
            self::PROBE_KEY,
            static fn (): string => 'from-test-b',
        );

        self::assertSame(
            'from-test-b',
            $value,
            'tearDown of test A must have invalidated the category so B recomputes',
        );
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Cache\Core\CacheService;

/**
 * Clears the {@see CacheService} categories a test filled (F311).
 *
 * The Redis pools behind CacheService outlive the DAMA transaction rollback, so
 * a cached value derived from rows a test created can leak into the next test
 * (ids are reused). New tests that write through CacheService call
 * {@see touchCacheCategory()} for every category they fill, and call
 * {@see clearTouchedCacheCategories()} at the start of their `tearDown()`
 * (before `parent::tearDown()`, while the kernel is still booted). Prefer
 * {@see QaCacheClearingKernelTestCase} when the test only needs the kernel.
 */
trait ClearsCacheServiceCategories
{
    /** @var list<string> */
    private array $touchedCacheCategories = [];

    /**
     * Remember CacheService categories this test wrote so tearDown can drop them.
     */
    protected function touchCacheCategory(string ...$categories): void
    {
        foreach ($categories as $category) {
            $this->touchedCacheCategories[] = $category;
        }
    }

    /**
     * Invalidate every category {@see touchCacheCategory()} named. Safe when the
     * kernel is already down or nothing was tracked.
     */
    protected function clearTouchedCacheCategories(): void
    {
        $categories = array_values(array_unique($this->touchedCacheCategories));
        $this->touchedCacheCategories = [];

        if ($categories === [] || !static::$booted) {
            return;
        }

        $cache = static::getContainer()->get(CacheService::class);
        if (!$cache instanceof CacheService) {
            return;
        }

        foreach ($categories as $category) {
            $cache->withCategory($category)->invalidateCategory();
        }
    }
}

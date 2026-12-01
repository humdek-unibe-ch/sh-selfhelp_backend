<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * {@see QaKernelTestCase} that clears CacheService categories the test touched
 * (F311). Call {@see ClearsCacheServiceCategories::touchCacheCategory()} for
 * every category the test fills; tearDown invalidates them before the kernel
 * shuts down.
 */
abstract class QaCacheClearingKernelTestCase extends QaKernelTestCase
{
    use ClearsCacheServiceCategories;

    protected function tearDown(): void
    {
        $this->clearTouchedCacheCategories();
        parent::tearDown();
    }
}

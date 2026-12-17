<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\DataQuery;

use App\Service\CMS\DataQuery\TimeRange;
use PHPUnit\Framework\TestCase;

final class TimeRangeTest extends TestCase
{
    public function testFixedLengths(): void
    {
        self::assertSame(3600, TimeRange::seconds('last_hour'));
        self::assertSame(86400, TimeRange::seconds('last_day'));
        self::assertSame(604800, TimeRange::seconds('last_week'));
        self::assertSame(2592000, TimeRange::seconds('last_month'));
        self::assertSame(31536000, TimeRange::seconds('last_year'));
    }
}

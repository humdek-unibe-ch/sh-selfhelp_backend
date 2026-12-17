<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

/**
 * The fixed lengths of a `data_config` `time_range`. Both the query and the
 * page-cache boundary read the same numbers; a month is 30 days and a year 365.
 */
final class TimeRange
{
    public const LAST_HOUR = 'last_hour';
    public const LAST_DAY = 'last_day';
    public const LAST_WEEK = 'last_week';
    public const LAST_MONTH = 'last_month';
    public const LAST_YEAR = 'last_year';

    public const RANGES = [
        self::LAST_HOUR,
        self::LAST_DAY,
        self::LAST_WEEK,
        self::LAST_MONTH,
        self::LAST_YEAR,
    ];

    private function __construct()
    {
    }

    /**
     * @throws \InvalidArgumentException when the range is not one of {@see self::RANGES}
     */
    public static function seconds(string $range): int
    {
        return match ($range) {
            self::LAST_HOUR => 3600,
            self::LAST_DAY => 86400,
            self::LAST_WEEK => 604800,
            self::LAST_MONTH => 2592000,
            self::LAST_YEAR => 31536000,
            default => throw new \InvalidArgumentException(sprintf('Unknown time range "%s".', $range)),
        };
    }
}

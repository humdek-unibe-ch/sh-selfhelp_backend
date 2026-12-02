<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataQuery;

/**
 * Which records an analysis read leaves out and which marks it shows (contracts C11 and C12).
 *
 * The data browser and the exports are analysis reads: by default they leave out the records of test users
 * (`users.is_test`) and the records marked as excluded from analysis (`data_rows.excluded_at`), and every row carries
 * the marks as the columns `_is_test`, `_excluded_at` and `_excluded_reason`. A caller may ask for either group
 * (`include_test=1`, `include_excluded=1`).
 *
 * Every other read (pages, forms, the owner's own view, plugins) passes no scope and sees every record without
 * marks: an excluded record stays visible to its owner and on pages, it is only an analysis mark.
 */
final readonly class AnalysisScope
{
    public function __construct(
        public bool $includeTest = false,
        public bool $includeExcluded = false,
    ) {
    }

    /**
     * The scope a request names with its `include_test` and `include_excluded` flags (`1`, `true`, `yes`, `on`).
     */
    public static function fromFlags(mixed $includeTest, mixed $includeExcluded): self
    {
        return new self(self::truthy($includeTest), self::truthy($includeExcluded));
    }

    private static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}

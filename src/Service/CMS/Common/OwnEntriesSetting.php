<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Common;

/**
 * One reader for the section property `own_entries_only`: whether a list or form shows only the
 * caller's own records. Off only for an explicit off value (`0`, `false`, `no`, `off`); missing and
 * empty count as on (D52), except where a style declares its own default (a `data-view` does).
 */
final class OwnEntriesSetting
{
    public const FIELD = 'own_entries_only';

    private function __construct()
    {
    }

    public static function isOn(mixed $stored): bool
    {
        if (is_bool($stored)) {
            return $stored;
        }
        if (!is_string($stored) && !is_int($stored)) {
            return true; // missing: own records only
        }

        return !in_array(strtolower(trim((string) $stored)), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * @param array<array-key, mixed> $section
     */
    public static function isOnIn(array $section): bool
    {
        $field = $section[self::FIELD] ?? null;

        return self::isOn(is_array($field) ? ($field['content'] ?? null) : null);
    }
}

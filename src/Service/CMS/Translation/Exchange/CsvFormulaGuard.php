<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

/**
 * The CSV formula guard of contract C11: a spreadsheet must not run a cell that starts with `=`, `+`, `-`, `@`, a tab
 * or a carriage return. The export writes one leading `'`; the import strips exactly that one when the next character
 * is one of those, so a round trip keeps the value.
 */
final class CsvFormulaGuard
{
    private const DANGEROUS = "=+-@\t\r";

    public static function protect(string $value): string
    {
        return $value !== '' && str_contains(self::DANGEROUS, $value[0]) ? "'" . $value : $value;
    }

    public static function undo(string $value): string
    {
        if (strlen($value) < 2 || $value[0] !== "'") {
            return $value;
        }

        return str_contains(self::DANGEROUS, $value[1]) ? substr($value, 1) : $value;
    }
}

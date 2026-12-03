<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

/**
 * The kinds of item that carry translatable text (contract C2). The value is the first part of every unit id and
 * the `kind` of every entry. The list is in the order the answers use (kind, then item label, then unit id).
 */
final class TranslationKind
{
    public const ACTION = 'action';
    public const NAVIGATION_ITEM = 'navigation_item';
    public const PAGE = 'page';
    public const RECORD = 'record';

    /** @var list<string> */
    public const ALL = [self::ACTION, self::NAVIGATION_ITEM, self::PAGE, self::RECORD];

    public static function isKind(string $value): bool
    {
        return in_array($value, self::ALL, true);
    }
}

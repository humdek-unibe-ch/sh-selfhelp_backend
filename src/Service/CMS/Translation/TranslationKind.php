<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

/**
 * The kinds of item that carry translatable text (contract C2). The value is the `kind` of every entry and, after
 * `text:`, the owner kind of the id of every unit but a record (`text:<kind>:<owner id>:<key>`, see {@see TranslationUnitId}).
 * The list is in the order the answers use (kind, then item label, then unit id).
 */
final class TranslationKind
{
    public const ACTION = 'action';
    public const ASSET = 'asset';
    public const GLOBAL = 'global';
    public const NAVIGATION_ITEM = 'navigation_item';
    public const NAVIGATION_SETTINGS = 'navigation_settings';
    public const PAGE = 'page';
    public const RECORD = 'record';
    public const RESOURCE = 'resource';
    public const SECTION = 'section';
    public const SYSTEM = 'system';

    /** @var list<string> */
    public const ALL = [self::ACTION, self::ASSET, self::GLOBAL, self::NAVIGATION_ITEM, self::NAVIGATION_SETTINGS, self::PAGE, self::RECORD, self::RESOURCE, self::SECTION, self::SYSTEM];

    public static function isKind(string $value): bool
    {
        return in_array($value, self::ALL, true);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

/**
 * The id of a translation unit (contract C2): stable, readable and the only key in files.
 *
 *   page:<page_id>:field:<field_name>
 *   page:<page_id>:section:<section_id>:<field_name>
 *   page:<page_id>:global:<variable_name>
 *   action:<action_id>:<translation_key>
 *   navigation_item:<item_id>:<label|description|aria_label>
 *   record:<table_id>:<row_id>:<column_key>
 */
final class TranslationUnitId
{
    public const PART_FIELD = 'field';
    public const PART_SECTION = 'section';
    public const PART_GLOBAL = 'global';

    /** The texts of a menu item, in the order the editor shows them. */
    public const MENU_TEXTS = ['label', 'description', 'aria_label'];

    private const MAX_NAME = 255;

    public static function pageField(int $pageId, string $fieldName): string
    {
        return 'page:' . $pageId . ':field:' . $fieldName;
    }

    public static function sectionField(int $pageId, int $sectionId, string $fieldName): string
    {
        return 'page:' . $pageId . ':section:' . $sectionId . ':' . $fieldName;
    }

    public static function globalValue(int $pageId, string $variable): string
    {
        return 'page:' . $pageId . ':global:' . $variable;
    }

    public static function action(int $actionId, string $translationKey): string
    {
        return 'action:' . $actionId . ':' . $translationKey;
    }

    public static function menuItem(int $itemId, string $text): string
    {
        return 'navigation_item:' . $itemId . ':' . $text;
    }

    public static function record(int $tableId, int $rowId, string $columnKey): string
    {
        return 'record:' . $tableId . ':' . $rowId . ':' . $columnKey;
    }

    /**
     * The parts of a unit id, or null when the text is not the id of any unit.
     */
    public static function parse(string $unitId): ?ParsedUnitId
    {
        if ($unitId === '' || strlen($unitId) > 600) {
            return null;
        }
        $head = explode(':', $unitId, 2);
        switch ($head[0]) {
            case TranslationKind::PAGE:
                return self::parsePage($unitId);
            case TranslationKind::ACTION:
                $parts = explode(':', $unitId, 3);
                $id = self::positiveInt($parts[1] ?? '');
                $key = $parts[2] ?? '';

                return $id !== null && self::isName($key) ? new ParsedUnitId($unitId, TranslationKind::ACTION, $id, '', $key) : null;
            case TranslationKind::NAVIGATION_ITEM:
                $parts = explode(':', $unitId, 3);
                $id = self::positiveInt($parts[1] ?? '');
                $text = $parts[2] ?? '';

                return $id !== null && in_array($text, self::MENU_TEXTS, true)
                    ? new ParsedUnitId($unitId, TranslationKind::NAVIGATION_ITEM, $id, '', $text)
                    : null;
            case TranslationKind::RECORD:
                $parts = explode(':', $unitId, 4);
                $tableId = self::positiveInt($parts[1] ?? '');
                $rowId = self::positiveInt($parts[2] ?? '');
                $column = $parts[3] ?? '';

                return $tableId !== null && $rowId !== null && self::isName($column)
                    ? new ParsedUnitId($unitId, TranslationKind::RECORD, $rowId, '', $column, 0, $tableId)
                    : null;
            default:
                return null;
        }
    }

    private static function parsePage(string $unitId): ?ParsedUnitId
    {
        $parts = explode(':', $unitId, 4);
        $pageId = self::positiveInt($parts[1] ?? '');
        $part = $parts[2] ?? '';
        $rest = $parts[3] ?? '';
        if ($pageId === null || $rest === '') {
            return null;
        }
        if ($part === self::PART_FIELD) {
            return self::isName($rest) && !str_contains($rest, ':')
                ? new ParsedUnitId($unitId, TranslationKind::PAGE, $pageId, self::PART_FIELD, $rest)
                : null;
        }
        if ($part === self::PART_GLOBAL) {
            return self::isName($rest) ? new ParsedUnitId($unitId, TranslationKind::PAGE, $pageId, self::PART_GLOBAL, $rest) : null;
        }
        if ($part === self::PART_SECTION) {
            $tail = explode(':', $rest, 2);
            $sectionId = self::positiveInt($tail[0]);
            $field = $tail[1] ?? '';

            return $sectionId !== null && self::isName($field) && !str_contains($field, ':')
                ? new ParsedUnitId($unitId, TranslationKind::PAGE, $pageId, self::PART_SECTION, $field, $sectionId)
                : null;
        }

        return null;
    }

    private static function positiveInt(string $text): ?int
    {
        if ($text === '' || strlen($text) > 10 || !ctype_digit($text)) {
            return null;
        }
        $value = (int) $text;

        return $value > 0 ? $value : null;
    }

    private static function isName(string $name): bool
    {
        return $name !== '' && strlen($name) <= self::MAX_NAME && preg_match('/[\x00-\x1F]/', $name) !== 1;
    }
}

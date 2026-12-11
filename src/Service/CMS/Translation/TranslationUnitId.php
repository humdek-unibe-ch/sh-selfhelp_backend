<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Exception\ServiceException;
use App\Plugin\Resource\RegisteredResourceTypes;
use App\Service\Text\TextKey;

/**
 * The id of a translation unit (contract C2): stable, readable and the only key in files.
 *
 *   text:page:<page_id>:<key>          a text of a page (a field name)
 *   text:section:<section_id>:<key>    a text of a section: a field name, or the key of the text of an item
 *                                      (`options.A`, see {@see TextKey}); the unit is the stored text, never a page
 *                                      that shows it
 *   text:action:<action_id>:<key>      a text of an action: the text key of `ActionKeyService`
 *   text:navigation_item:<item_id>:<label|description|aria_label>
 *   text:asset:<asset_id>:alt          the alt of an asset
 *   text:global:0:<name>               a global value (owner id 0)
 *   text:navigation_settings:0:logo_alt  the logo alt (owner id 0)
 *   text:system:0:<key>                an override of a system text (owner id 0)
 *   text:res:<type>:<item_id>:<key>    a text of an item of a plugin resource type (kind `resource`)
 *   record:<table_id>:<row_id>:<column_key>
 */
final class TranslationUnitId
{
    /** The part of a text unit (every owner kind of the text store but a record cell). */
    public const PART_TEXT = 'text';

    /** The first part of the id of a text unit. */
    private const TEXT_PREFIX = 'text';

    /** The texts of a menu item, in the order the editor shows them. */
    public const MENU_TEXTS = ['label', 'description', 'aria_label'];

    private const MAX_NAME = 255;

    /** The second part of the id of a plugin item text. */
    private const RESOURCE_OWNER = 'res';

    /** The owner kinds whose texts are units, and those whose only owner is the id 0. */
    private const TEXT_KINDS = [
        TranslationKind::ACTION, TranslationKind::ASSET, TranslationKind::GLOBAL, TranslationKind::NAVIGATION_ITEM,
        TranslationKind::NAVIGATION_SETTINGS, TranslationKind::PAGE, TranslationKind::SECTION, TranslationKind::SYSTEM,
    ];
    private const SINGLE_OWNER_KINDS = [TranslationKind::GLOBAL, TranslationKind::NAVIGATION_SETTINGS, TranslationKind::SYSTEM];

    /**
     * The id of the text `$key` of the owner `$ownerId` of a kind (owner `0` for the global values, the navigation
     * settings and the system texts): `text:<kind>:<owner id>:<key>`.
     *
     * @param string $kind one of {@see TranslationKind::ALL} but a record
     */
    public static function text(string $kind, int $ownerId, string $key): string
    {
        return self::TEXT_PREFIX . ':' . $kind . ':' . $ownerId . ':' . $key;
    }

    public static function action(int $actionId, string $translationKey): string
    {
        return self::text(TranslationKind::ACTION, $actionId, $translationKey);
    }

    public static function menuItem(int $itemId, string $text): string
    {
        return self::text(TranslationKind::NAVIGATION_ITEM, $itemId, $text);
    }

    /** The id of the text `$key` of the item `$itemId` of the plugin resource type `$type`. */
    public static function resource(string $type, int $itemId, string $key): string
    {
        return self::TEXT_PREFIX . ':' . self::RESOURCE_OWNER . ':' . $type . ':' . $itemId . ':' . $key;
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
            case self::TEXT_PREFIX:
                return self::parseText($unitId);
            case TranslationKind::RECORD:
                $parts = explode(':', $unitId, 4);
                $tableId = self::positiveInt($parts[1] ?? '');
                $rowId = self::positiveInt($parts[2] ?? '');
                $column = $parts[3] ?? '';

                return $tableId !== null && $rowId !== null && self::isName($column)
                    ? new ParsedUnitId($unitId, TranslationKind::RECORD, $rowId, '', $column, $tableId)
                    : null;
            default:
                return null;
        }
    }

    /** `text:<kind>:<owner id>:<key>` */
    private static function parseText(string $unitId): ?ParsedUnitId
    {
        $parts = explode(':', $unitId, 4);
        $kind = $parts[1] ?? '';
        if ($kind === self::RESOURCE_OWNER) {
            return self::parseResource($unitId);
        }
        $key = $parts[3] ?? '';
        if (!in_array($kind, self::TEXT_KINDS, true) || !self::isKey($key)) {
            return null;
        }
        $single = in_array($kind, self::SINGLE_OWNER_KINDS, true);
        $ownerId = $single ? (($parts[2] ?? '') === '0' ? 0 : null) : self::positiveInt($parts[2] ?? '');
        if ($ownerId === null) {
            return null;
        }
        if ($kind === TranslationKind::NAVIGATION_ITEM && !in_array($key, self::MENU_TEXTS, true)) {
            return null;
        }

        return new ParsedUnitId($unitId, $kind, $ownerId, self::PART_TEXT, $key);
    }

    /** `text:res:<type>:<item id>:<key>` */
    private static function parseResource(string $unitId): ?ParsedUnitId
    {
        $parts = explode(':', $unitId, 5);
        $type = $parts[2] ?? '';
        $itemId = self::positiveInt($parts[3] ?? '');
        $key = $parts[4] ?? '';
        if (preg_match(RegisteredResourceTypes::CODE_PATTERN, $type) !== 1 || $itemId === null || !self::isKey($key)) {
            return null;
        }

        return new ParsedUnitId($unitId, TranslationKind::RESOURCE, $itemId, self::PART_TEXT, $key, 0, $type);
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

    /** Whether `$key` has the shape of a text key (ASCII, at most 191 bytes); a text that is not one is no unit. */
    private static function isKey(string $key): bool
    {
        try {
            TextKey::assertValid($key);
        } catch (ServiceException | \InvalidArgumentException) {
            return false;
        }

        return true;
    }
}

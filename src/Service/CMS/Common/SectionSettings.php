<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Common;

/**
 * The five settings every section has, whatever its style: when it is shown (`condition`), what data it loads
 * (`data_config`), the classes of the web and the mobile container (`css`, `css_mobile`) and its debug switch (`debug`).
 *
 * Each is a field with `translatable = false` that every style carries, stored as a property of the section
 * (`section_properties`) like any other property. They stay different in two ways, and this class is the one place
 * that names them: the page payload keeps them flat on the section (`section.condition`, `section.css`, ...) instead
 * of `{content}` entries, and the section inspector edits them in its own settings area instead of a card of fields.
 */
final class SectionSettings
{
    public const CONDITION = 'condition';
    public const DATA_CONFIG = 'data_config';
    public const CSS = 'css';
    public const CSS_MOBILE = 'css_mobile';
    public const DEBUG = 'debug';

    /** The field names, in the order the inspector shows them. */
    public const NAMES = [self::CONDITION, self::DATA_CONFIG, self::CSS, self::CSS_MOBILE, self::DEBUG];

    public static function isSetting(string $fieldName): bool
    {
        return in_array($fieldName, self::NAMES, true);
    }

    /**
     * The settings of a section as the flat values the page payload carries, from its stored properties
     * (field name => content): a missing setting is null, `debug` is 0 or 1.
     *
     * @param array<string, string> $properties the section's properties by field name
     * @return array{condition: ?string, data_config: ?string, css: ?string, css_mobile: ?string, debug: int}
     */
    public static function flat(array $properties): array
    {
        $debug = $properties[self::DEBUG] ?? null;

        return [
            self::CONDITION => $properties[self::CONDITION] ?? null,
            self::DATA_CONFIG => $properties[self::DATA_CONFIG] ?? null,
            self::CSS => $properties[self::CSS] ?? null,
            self::CSS_MOBILE => $properties[self::CSS_MOBILE] ?? null,
            self::DEBUG => $debug !== null && in_array(strtolower($debug), ['1', 'true', 'on'], true) ? 1 : 0,
        ];
    }
}

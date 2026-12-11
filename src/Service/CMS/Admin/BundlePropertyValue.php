<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

/**
 * A property as a bundle carries it and as the store keeps it.
 *
 * The store keeps every property as one text (`section_properties.content`). A bundle is read by people, so a property
 * whose text is a JSON list or object (the options of a select, the columns of a list, `data_config`) travels as that
 * list or object, and any other property as its text. The import accepts both forms and, for a scalar, the number or
 * the boolean a hand-written bundle may use.
 */
final class BundlePropertyValue
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    private function __construct()
    {
    }

    /**
     * The value a bundle carries for a stored property: the decoded list or object, otherwise the text itself.
     */
    public static function toWire(string $stored): mixed
    {
        $trimmed = trim($stored);
        if ($trimmed === '' || ($trimmed[0] !== '[' && $trimmed[0] !== '{')) {
            return $stored;
        }
        $decoded = json_decode($trimmed, true);

        // An empty list or object would come back as `[]` either way: keep the stored text
        return is_array($decoded) && $decoded !== [] ? $decoded : $stored;
    }

    /**
     * The text the store keeps for a bundle's value; null when the value is no property value (null, an object that
     * cannot be encoded).
     */
    public static function toStored(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_float($value) => (string) $value,
            is_array($value) => self::encode($value),
            default => null,
        };
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function encode(array $value): ?string
    {
        $encoded = json_encode($value, self::JSON_FLAGS);

        return $encoded === false ? null : $encoded;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shape of a text key and of an owner kind (`texts.text_key`, and the `lookup_code` of the lookup group
 * `textOwnerKinds` that `texts.id_text_owner_kinds` points at, D263).
 *
 * A key is ASCII and compared byte for byte: a field name (`label`) or a key of a structured property
 * (`options.A`, see {@see StructureTexts}), whose segments are percent-encoded so a person's value (`Ja/Nein`, `ä`)
 * stays ASCII. The column holds 191 bytes; a key that is longer is refused (`400 text_key_too_long`), never cut.
 */
final class TextKey
{
    /** The width of `texts.text_key` in bytes. */
    public const MAX_BYTES = 191;

    /** The longest owner kind code in bytes (`res:` and a 64-byte resource type fit; `lookups.lookup_code` holds 100). */
    public const MAX_OWNER_KIND_BYTES = 80;

    /** The answer code of a key that does not fit the column. */
    public const TOO_LONG = 'text_key_too_long';

    /** What a key may contain: unreserved characters, the dot between segments and the percent of an escape. */
    private const KEY_PATTERN = '/^[A-Za-z0-9._~%-]+$/D';

    /** What an owner kind may contain: a lower-case name, or `res:` and the type of a plugin resource. */
    private const OWNER_KIND_PATTERN = '/^[a-z][a-z0-9_:-]*$/D';

    /**
     * The part of a key that comes from a person's value, such as an option's `value`: RFC 3986 unreserved characters
     * (`A-Za-z0-9-_~`) stay, every other byte becomes `%XX` with upper-case hex over its UTF-8 bytes, the dot and the
     * percent sign included (`a.b` -> `a%2Eb`, `a%2Eb` -> `a%252Eb`, `ä` -> `%C3%A4`). So a segment holds no dot and the
     * dots of a key always separate segments. `@selfhelp/shared` has the same function (`encodeTextKeySegment`); both
     * run `tests/fixtures/text-store/key-encoding.json`.
     */
    public static function segment(string $value): string
    {
        // No `u` flag: the pattern works on bytes, so a multibyte character becomes one escape per byte
        $encoded = preg_replace_callback(
            '/[^A-Za-z0-9_~-]/',
            static fn (array $match): string => sprintf('%%%02X', ord($match[0])),
            $value,
        );

        return $encoded ?? '';
    }

    /**
     * The key of the text of an item of a structured property: `<property>.<id>` for the first text member of the
     * item, `<property>.<id>.<member>` for a later one ({@see StructureTexts}). The id and the member are segments.
     */
    public static function item(string $property, string $itemId, ?string $member = null): string
    {
        $key = $property . '.' . self::segment($itemId);

        return $member === null ? $key : $key . '.' . self::segment($member);
    }

    /**
     * The parts of the key of an item text (the reverse of {@see self::item()}): the structured property, the item id
     * and the member as the person wrote them, or null when the key is no item key (a plain field name, a key with
     * more segments than an item key has).
     *
     * @return array{property: string, itemId: string, member: string|null}|null
     */
    public static function parseItem(string $key): ?array
    {
        $parts = explode('.', $key);
        if (count($parts) < 2 || count($parts) > 3 || in_array('', $parts, true)) {
            return null;
        }

        return [
            'property' => $parts[0],
            'itemId' => rawurldecode($parts[1]),
            'member' => isset($parts[2]) ? rawurldecode($parts[2]) : null,
        ];
    }

    /**
     * @throws ServiceException 400 `text_key_too_long`
     * @throws \InvalidArgumentException a key that is empty or holds a character a key never holds (a programming error)
     */
    public static function assertValid(string $key): void
    {
        if (strlen($key) > self::MAX_BYTES) {
            throw new ServiceException(
                self::TOO_LONG,
                Response::HTTP_BAD_REQUEST,
                ['code' => self::TOO_LONG, 'max_bytes' => self::MAX_BYTES, 'bytes' => strlen($key)],
            );
        }
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a text key: a key is ASCII letters, digits and ._~%%- only.', $key));
        }
    }

    /**
     * @throws \InvalidArgumentException an owner kind that is empty, too long or not a name
     */
    public static function assertOwnerKind(string $ownerKind): void
    {
        if (strlen($ownerKind) > self::MAX_OWNER_KIND_BYTES || preg_match(self::OWNER_KIND_PATTERN, $ownerKind) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a text owner kind.', $ownerKind));
        }
    }
}

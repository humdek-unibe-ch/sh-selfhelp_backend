<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Util\TranslationContentHelper;

/**
 * One translation unit as a kind adapter reads it (contract C2): the stored text in every real language, what the
 * caller may do with it and where it belongs. The answers of the Translations routes are built from these rows;
 * nothing here is cached (a row carries the caller's rights).
 *
 * `format` is the storage kind the server decides (K1a): `html` when the item editor writes HTML (RichTextField /
 * TextInputWithMentions), `markdown` for markdown source, `text` for plain identifiers, menus, records, global
 * values, code and other plain inputs. File exchange (K2a) tokenizes tags only for `html`.
 *
 * @phpstan-type VariablesRef array{context: 'section'|'page'|'action'|'global', id: int|null}
 */
final class TranslationUnitRow
{
    public const FORMAT_TEXT = 'text';
    public const FORMAT_MARKDOWN = 'markdown';
    public const FORMAT_HTML = 'html';

    /**
     * @param array<int, string> $values language id => stored value, every language that holds one
     * @param string $format storage kind: {@see FORMAT_TEXT}, {@see FORMAT_MARKDOWN} or {@see FORMAT_HTML}
     * @param int|null $pageId the page the unit is listed under: the page whose edit lock guards the unit (page units), for a
     *        section text the lowest page the caller may read that shows it
     * @param int|null $expectedVersion the record's version (record units)
     * @param VariablesRef|null $variables where `{{` variables of this unit come from, or null when none
     * @param list<int> $contextPageIds the pages a write of the unit may go through for this caller: pages that show
     *        the section text and that the caller may update, lowest first; empty for a unit without a context
     */
    public function __construct(
        public readonly string $unitId,
        public readonly string $kind,
        public readonly int $itemId,
        public readonly string $itemLabel,
        public readonly string $context,
        public readonly string $format,
        public readonly array $values,
        public readonly bool $canRead,
        public readonly bool $canUpdate,
        public readonly ?int $pageId = null,
        public readonly ?int $expectedVersion = null,
        public readonly string $fieldType = 'text',
        public readonly ?string $fieldName = null,
        public readonly ?array $variables = null,
        public readonly array $contextPageIds = [],
    ) {
    }

    /** The stored value in one language, or null when the language has none (a stored `''` is returned as it is). */
    public function valueIn(int $languageId): ?string
    {
        return $this->values[$languageId] ?? null;
    }

    /**
     * The value as the screen shows it: null when it is missing (absent, `''` or effectively empty rich text).
     */
    public function shownIn(int $languageId): ?string
    {
        $value = $this->valueIn($languageId);

        return $value === null || TranslationContentHelper::isEffectivelyEmpty($value) ? null : $value;
    }

    /**
     * A unit exists when the source or any real language holds a text that is not missing (contract C2).
     */
    public function exists(): bool
    {
        foreach ($this->values as $value) {
            if (!TranslationContentHelper::isEffectivelyEmpty($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lowercase hex SHA-256 of the exact stored UTF-8 value; `''` for a missing value (contract C3).
     */
    public static function hashOf(?string $shown): string
    {
        return $shown === null ? '' : hash('sha256', $shown);
    }
}

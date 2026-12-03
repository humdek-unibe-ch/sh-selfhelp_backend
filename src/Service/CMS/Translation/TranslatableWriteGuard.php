<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Entity\Language;
use App\Exception\ServiceException;
use App\Util\TranslationContentHelper;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one guard of the rule "translatable text is never stored under the language-independent row" (contract C10,
 * rule 2.8, finding F280).
 *
 * Language id 1 (`Language::INDEPENDENT_ID`) holds properties (`display = 0`) and plain record values. Text a person
 * reads in a language (a `display = 1` field, an action text, a menu `label`, `description` or `aria_label`, a cell of a
 * translatable column) belongs to a real language, because a reader of any language falls back to the effective
 * default and never to id 1. Every write path of such text calls {@see self::assertAllowed()} before it writes, in
 * its own transaction, so a refusal writes nothing. A bundle import asks {@see self::refuses()} while it validates, to
 * list the item in its errors, and meets {@see self::assertAllowed()} again when it writes.
 *
 * The answer is `400 language_independent_not_translatable`: the error message is the code, and `data.code` repeats it,
 * with `data.what` naming the text (an item, a field) so a client can show it.
 */
final class TranslatableWriteGuard
{
    public const CODE = 'language_independent_not_translatable';

    /**
     * Whether writing `$value` under `$languageId` as translatable text is refused: language id 1 and a text that has
     * something to say. An empty value under id 1 clears a stored row, which the rule allows (an old row can be removed).
     */
    public static function refuses(int $languageId, ?string $value = null): bool
    {
        return $languageId === Language::INDEPENDENT_ID && !TranslationContentHelper::isEffectivelyEmpty($value);
    }

    /**
     * @param string $what what is written, for the answer (an item and its field, `menu item 12 label`); no user text
     * @throws ServiceException 400 `language_independent_not_translatable`
     */
    public static function assertAllowed(int $languageId, ?string $value, string $what = ''): void
    {
        if (self::refuses($languageId, $value)) {
            throw self::refusal($what);
        }
    }

    /**
     * The refusal of a whole request: a language id that can hold no translatable text at all (the Translations
     * screen's `language_id` 1).
     *
     * @throws ServiceException 400 `language_independent_not_translatable`
     */
    public static function assertRealLanguage(int $languageId, string $what = ''): void
    {
        if ($languageId === Language::INDEPENDENT_ID) {
            throw self::refusal($what);
        }
    }

    /**
     * The check of a bundle import after its dry run: when the validation found translatable text under the
     * language-independent row, the import answers `400 language_independent_not_translatable` with those issues in
     * `data.issues` (the item and its locale named in each), before any generic validation answer, and writes nothing.
     *
     * @param list<array<string, mixed>> $issues the issues of the dry run, each with a string `code`
     * @throws ServiceException 400 `language_independent_not_translatable`
     */
    public static function assertNoRefusedIssues(array $issues, string $what = 'bundle import'): void
    {
        $refused = array_values(array_filter(
            $issues,
            static fn (array $issue): bool => ($issue['code'] ?? null) === self::CODE,
        ));
        if ($refused !== []) {
            throw self::refusal($what, ['issues' => $refused]);
        }
    }

    /**
     * @param array<string, mixed> $more further facts for the answer (the items of a bundle import)
     */
    public static function refusal(string $what = '', array $more = []): ServiceException
    {
        return new ServiceException(
            self::CODE,
            Response::HTTP_BAD_REQUEST,
            ['code' => self::CODE, 'what' => $what] + $more,
        );
    }
}

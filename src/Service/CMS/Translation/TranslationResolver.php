<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Entity\Language;
use App\Service\CMS\CmsPreferenceService;
use App\Util\TranslationContentHelper;

/**
 * The one fallback every reader of per-language text applies (rule 2.8).
 *
 * The chain is: the requested real language, then (data cells only) the
 * language-independent row {@see Language::INDEPENDENT_ID}, then the effective
 * default language ({@see CmsPreferenceService::getEffectiveDefaultLanguageId()}:
 * the CMS setting, else the lowest real language id, never id 1). A value that
 * is **missing** (absent, null, `''` or effectively empty rich text, see
 * {@see TranslationContentHelper::isEffectivelyEmpty()}) never wins: the next
 * link of the chain is read instead. Nothing else falls back: a text with no
 * value anywhere along the chain stays missing.
 *
 * Properties (`fields.display = 0`) are language-independent and read from id 1
 * directly; they never use the chain.
 *
 * Readers do not repeat this chain and do not read the CMS default language
 * themselves: they ask {@see self::chain()} (or {@see self::pick()}) for it.
 * Code that picks many values in a loop calls {@see self::chain()} once and
 * then {@see self::pickAlong()} / {@see self::pickEntryAlong()} per value, so
 * the default language is read once per operation, not once per field.
 *
 * Every cached result that applies the chain carries
 * {@see self::effectiveDefaultLanguageId()} in its cache key, so a change of
 * the default language is a cache miss, never a stale hit.
 */
class TranslationResolver
{
    public function __construct(
        private readonly CmsPreferenceService $cmsPreferenceService,
    ) {
    }

    /**
     * The default language as a real language: the CMS setting, else the lowest
     * real language id. Never {@see Language::INDEPENDENT_ID}.
     */
    public function effectiveDefaultLanguageId(): int
    {
        return $this->cmsPreferenceService->getEffectiveDefaultLanguageId();
    }

    /**
     * The language ids to read, in order: the requested language when it is a
     * real one (an id of 1 or below counts as "no language"), then the
     * language-independent row when `$withIndependent`, then the effective
     * default. Duplicates are removed.
     *
     * @return list<int>
     */
    public function chain(int $requestedLanguageId, bool $withIndependent = false): array
    {
        return self::chainFor($requestedLanguageId, $this->effectiveDefaultLanguageId(), $withIndependent);
    }

    /**
     * The first value along the chain of `$requestedLanguageId` that is not
     * missing, or null when every link is missing.
     *
     * @param array<int, string|null> $valuesByLanguage language id => value
     */
    public function pick(array $valuesByLanguage, int $requestedLanguageId, bool $withIndependent = false): ?string
    {
        return self::pickAlong($valuesByLanguage, $this->chain($requestedLanguageId, $withIndependent));
    }

    /**
     * True for absent, null, `''` and effectively empty rich text
     * (`<p></p>`, `<p><br></p>`, `&nbsp;`); false for any other value.
     */
    public function isMissing(?string $value): bool
    {
        return TranslationContentHelper::isEffectivelyEmpty($value);
    }

    /**
     * {@see self::chain()} for an effective default the caller already holds.
     * Pure: reads nothing.
     *
     * @return list<int>
     */
    public static function chainFor(int $requestedLanguageId, int $effectiveDefaultLanguageId, bool $withIndependent = false): array
    {
        $chain = [];
        if ($requestedLanguageId > Language::INDEPENDENT_ID) {
            $chain[] = $requestedLanguageId;
        }
        if ($withIndependent) {
            $chain[] = Language::INDEPENDENT_ID;
        }
        // A default of 1 or below only happens on an install with no real language: nothing to read.
        if ($effectiveDefaultLanguageId > Language::INDEPENDENT_ID && !in_array($effectiveDefaultLanguageId, $chain, true)) {
            $chain[] = $effectiveDefaultLanguageId;
        }

        return $chain;
    }

    /**
     * {@see self::pick()} along a chain the caller already holds. Pure.
     *
     * @param array<int, string|null> $valuesByLanguage language id => value
     * @param list<int> $chain
     */
    public static function pickAlong(array $valuesByLanguage, array $chain): ?string
    {
        foreach ($chain as $languageId) {
            $value = $valuesByLanguage[$languageId] ?? null;
            if ($value !== null && !TranslationContentHelper::isEffectivelyEmpty($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Like {@see self::pickAlong()} for stored entries (`content` plus `meta`):
     * the first entry along the chain whose `content` is not missing.
     *
     * @param array<int, array{content: mixed, meta: mixed}> $entriesByLanguage language id => entry
     * @param list<int> $chain
     * @return array{content: mixed, meta: mixed}|null
     */
    public static function pickEntryAlong(array $entriesByLanguage, array $chain): ?array
    {
        foreach ($chain as $languageId) {
            $entry = $entriesByLanguage[$languageId] ?? null;
            if ($entry !== null && !TranslationContentHelper::isEffectivelyEmpty($entry['content'])) {
                return $entry;
            }
        }

        return null;
    }
}

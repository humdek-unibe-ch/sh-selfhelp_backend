<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS;

use App\Repository\LanguageRepository;
use App\Service\Text\TextStore;

/**
 * The texts of assets: owner `asset` of the text store, key `alt`, one text per real language.
 *
 * The asset services read and write the alt only through this class. It clears no cache and sends no notice: the
 * asset write service does (rule 3.4). The alt is live: a page payload reads it when it is served, never from a
 * snapshot.
 */
final class AssetTexts
{
    public const ALT = 'alt';

    /** The longest alt the editor may store, as before the move to the store. */
    public const MAX_ALT_CHARACTERS = 500;

    public function __construct(
        private readonly TextStore $texts,
        private readonly LanguageRepository $languages,
    ) {
    }

    /**
     * The alt of each asset along a language chain (an asset without one in the chain is not listed).
     *
     * @param list<int> $assetIds
     * @param list<int> $chain
     *
     * @return array<int, string> asset id => alt
     */
    public function alts(array $assetIds, array $chain): array
    {
        if ($assetIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->texts->resolved(TextStore::OWNER_ASSET, $assetIds, $chain, [self::ALT]) as $assetId => $byKey) {
            if (isset($byKey[self::ALT])) {
                $out[$assetId] = $byKey[self::ALT];
            }
        }

        return $out;
    }

    /**
     * The alt of each asset per language, as the admin answer and the asset bundle carry it, ordered by language id.
     *
     * @param list<int> $assetIds
     *
     * @return array<int, list<array{language_id: int, locale: string, alt: string}>>
     */
    public function rows(array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }
        $locales = $this->locales();
        $out = [];
        foreach ($this->texts->all(TextStore::OWNER_ASSET, $assetIds, null, [self::ALT]) as $assetId => $byKey) {
            $byLanguage = $byKey[self::ALT] ?? [];
            ksort($byLanguage);
            foreach ($byLanguage as $languageId => $content) {
                if ($content === '' || !isset($locales[$languageId])) {
                    continue;
                }
                $out[$assetId][] = ['language_id' => $languageId, 'locale' => $locales[$languageId], 'alt' => $content];
            }
        }

        return $out;
    }

    /**
     * Replaces the alt of an asset in every language: a language the list does not carry, or carries empty, loses
     * its text. Each alt is trimmed and cut to {@see self::MAX_ALT_CHARACTERS}.
     * A language that is not live (marked deleted, D267) keeps its stored text: it is neither removed nor written (D278).
     *
     * @param array<int, string|null> $byLanguage language id => alt
     */
    public function replace(int $assetId, array $byLanguage): void
    {
        $live = array_flip($this->languages->findLiveIds());
        $wanted = [];
        foreach ($byLanguage as $languageId => $alt) {
            $alt = trim((string) $alt);
            if ($alt !== '') {
                $wanted[$languageId] = mb_substr($alt, 0, self::MAX_ALT_CHARACTERS);
            }
        }
        $stored = $this->texts->all(TextStore::OWNER_ASSET, [$assetId], null, [self::ALT])[$assetId][self::ALT] ?? [];
        foreach (array_keys($stored) as $languageId) {
            if (!isset($live[$languageId])) {
                continue;
            }
            if (!isset($wanted[$languageId])) {
                $this->texts->delete(TextStore::OWNER_ASSET, $assetId, self::ALT, $languageId);
            }
        }
        foreach ($wanted as $languageId => $alt) {
            if (!isset($live[$languageId])) {
                continue;
            }
            if (($stored[$languageId] ?? null) !== $alt) {
                $this->texts->write(TextStore::OWNER_ASSET, $assetId, self::ALT, $languageId, $alt);
            }
        }
    }

    /** Sets the alt of an asset in one language; null or empty removes it (the Translations screen). */
    public function write(int $assetId, int $languageId, ?string $alt): void
    {
        $alt = trim((string) $alt);
        if ($alt === '') {
            $this->texts->delete(TextStore::OWNER_ASSET, $assetId, self::ALT, $languageId);

            return;
        }
        $this->texts->write(TextStore::OWNER_ASSET, $assetId, self::ALT, $languageId, mb_substr($alt, 0, self::MAX_ALT_CHARACTERS));
    }

    /**
     * The assets whose alt contains a search text, in any language (the asset search).
     *
     * @return list<int>
     */
    public function ownersMatching(string $search): array
    {
        return $this->texts->ownersContaining(TextStore::OWNER_ASSET, self::ALT, $search);
    }

    /** Removes the texts of an asset (the asset is deleted). */
    public function deleteAsset(int $assetId): void
    {
        $this->texts->deleteOwner(TextStore::OWNER_ASSET, $assetId);
    }

    /**
     * The `translations` list of an admin request as language id => alt (rows without a language are skipped; the
     * first row of a language wins).
     *
     * @return array<int, string|null>
     */
    public static function fromTranslations(mixed $translations): array
    {
        $byLanguage = [];
        if (!is_array($translations)) {
            return $byLanguage;
        }
        foreach ($translations as $row) {
            if (!is_array($row)) {
                continue;
            }
            $languageId = $row['language_id'] ?? null;
            if ((is_int($languageId) || is_numeric($languageId)) && !array_key_exists((int) $languageId, $byLanguage)) {
                $alt = $row['alt'] ?? null;
                $byLanguage[(int) $languageId] = is_string($alt) ? $alt : null;
            }
        }

        return $byLanguage;
    }

    /** @return array<int, string> language id => locale */
    private function locales(): array
    {
        $out = [];
        foreach ($this->languages->findLiveLanguages() as $language) {
            if ($language->getId() !== null) {
                $out[$language->getId()] = (string) $language->getLocale();
            }
        }

        return $out;
    }
}

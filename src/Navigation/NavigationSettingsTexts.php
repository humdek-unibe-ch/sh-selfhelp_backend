<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Navigation;

use App\Repository\LanguageRepository;
use App\Service\Text\TextStore;

/**
 * The texts of the navigation settings: owner `navigation_settings` of the text store (owner id 0, the settings are one
 * row), key `logo_alt`, one text per real language.
 *
 * The navigation services read and write these texts only through this class. It clears no cache and sends no
 * notice: the navigation service that writes does both (rule 3.4).
 */
final class NavigationSettingsTexts
{
    /** The one owner id: there is one set of navigation settings. */
    public const OWNER_ID = 0;

    public const LOGO_ALT = 'logo_alt';

    public function __construct(
        private readonly TextStore $texts,
        private readonly LanguageRepository $languages,
    ) {
    }

    /**
     * The logo alt per language, as the admin answer carries it, ordered by language id.
     *
     * @return list<array{language_id: int, locale: string, logo_alt: string}>
     */
    public function rows(): array
    {
        $byLanguage = $this->texts->all(TextStore::OWNER_NAVIGATION_SETTINGS, [self::OWNER_ID], null, [self::LOGO_ALT])[self::OWNER_ID][self::LOGO_ALT] ?? [];
        ksort($byLanguage);
        $locales = [];
        foreach ($this->languages->findLiveLanguages() as $language) {
            if ($language->getId() !== null) {
                $locales[$language->getId()] = (string) $language->getLocale();
            }
        }

        $rows = [];
        foreach ($byLanguage as $languageId => $content) {
            if ($content === '' || !isset($locales[$languageId])) {
                continue;
            }
            $rows[] = ['language_id' => $languageId, 'locale' => $locales[$languageId], 'logo_alt' => $content];
        }

        return $rows;
    }

    /**
     * The logo alt along a language chain; null when no language of the chain has one.
     *
     * @param list<int> $chain
     */
    public function logoAlt(array $chain): ?string
    {
        return $this->texts->resolved(TextStore::OWNER_NAVIGATION_SETTINGS, [self::OWNER_ID], $chain, [self::LOGO_ALT])[self::OWNER_ID][self::LOGO_ALT] ?? null;
    }

    /**
     * Replaces the logo alt in every language: a language the list does not carry, or carries empty, loses its text.
     * A language that is not live (marked deleted, D267) keeps its stored text: it is neither removed nor written (D278).
     *
     * @param list<array{language_id?: mixed, logo_alt?: mixed}> $translations
     */
    public function replace(array $translations): void
    {
        $live = array_flip($this->languages->findLiveIds());
        $wanted = [];
        foreach ($translations as $row) {
            $languageId = $row['language_id'] ?? null;
            $content = $row['logo_alt'] ?? null;
            if ((is_int($languageId) || is_numeric($languageId)) && is_string($content) && trim($content) !== '') {
                $wanted[(int) $languageId] = $content;
            }
        }
        $stored = $this->texts->all(TextStore::OWNER_NAVIGATION_SETTINGS, [self::OWNER_ID], null, [self::LOGO_ALT])[self::OWNER_ID][self::LOGO_ALT] ?? [];
        foreach (array_keys($stored) as $languageId) {
            if (!isset($live[$languageId])) {
                continue;
            }
            if (!isset($wanted[$languageId])) {
                $this->texts->delete(TextStore::OWNER_NAVIGATION_SETTINGS, self::OWNER_ID, self::LOGO_ALT, $languageId);
            }
        }
        foreach ($wanted as $languageId => $content) {
            if (!isset($live[$languageId])) {
                continue;
            }
            if (($stored[$languageId] ?? null) !== $content) {
                $this->texts->write(TextStore::OWNER_NAVIGATION_SETTINGS, self::OWNER_ID, self::LOGO_ALT, $languageId, $content);
            }
        }
    }

    /** Sets the logo alt in one language; null or empty removes it (the Translations screen). */
    public function write(int $languageId, ?string $content): void
    {
        if ($content === null || trim($content) === '') {
            $this->texts->delete(TextStore::OWNER_NAVIGATION_SETTINGS, self::OWNER_ID, self::LOGO_ALT, $languageId);

            return;
        }
        $this->texts->write(TextStore::OWNER_NAVIGATION_SETTINGS, self::OWNER_ID, self::LOGO_ALT, $languageId, $content);
    }
}

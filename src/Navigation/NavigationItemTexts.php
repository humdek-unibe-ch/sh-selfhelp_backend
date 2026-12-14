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
 * The texts of menu items: owner `navigation_item` of the text store, keys `label`, `description` and `aria_label`,
 * one text per real language.
 *
 * The navigation services read and write menu texts only through this class; it reaches {@see TextStore} and adds
 * nothing of its own: no cache clearing and no change notice (the navigation service that writes does both, rule
 * 3.4). A group heading or an external link takes its visible label from `label`; a page item shows its page's
 * title and may carry a description and an accessible label.
 */
final class NavigationItemTexts
{
    /** The three texts a menu item may have, in the order an answer lists them. */
    public const KEYS = ['label', 'description', 'aria_label'];

    public function __construct(
        private readonly TextStore $texts,
        private readonly LanguageRepository $languages,
    ) {
    }

    /**
     * Every text of the items.
     *
     * @param list<int> $itemIds
     *
     * @return array<int, array<int, array{label: string|null, description: string|null, aria_label: string|null}>>
     *         item id => language id => the three texts (a text that is not stored is null)
     */
    public function byLanguage(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $out = [];
        foreach ($this->texts->all(TextStore::OWNER_NAVIGATION_ITEM, $itemIds, null, self::KEYS) as $itemId => $byKey) {
            foreach ($byKey as $key => $byLanguage) {
                foreach ($byLanguage as $languageId => $content) {
                    $texts = $out[$itemId][$languageId] ?? ['label' => null, 'description' => null, 'aria_label' => null];
                    $content = $content === '' ? null : $content;
                    match ($key) {
                        'label' => $texts['label'] = $content,
                        'description' => $texts['description'] = $content,
                        'aria_label' => $texts['aria_label'] = $content,
                        default => null,
                    };
                    $out[$itemId][$languageId] = $texts;
                }
            }
        }
        foreach ($out as &$byLanguage) {
            ksort($byLanguage);
        }
        unset($byLanguage);

        return $out;
    }

    /**
     * The labels of the items per language (a language without a label is not listed).
     *
     * @param list<int> $itemIds
     *
     * @return array<int, array<int, string>> item id => language id => label
     */
    public function labels(array $itemIds): array
    {
        $out = [];
        foreach ($this->byLanguage($itemIds) as $itemId => $byLanguage) {
            foreach ($byLanguage as $languageId => $texts) {
                if ($texts['label'] !== null) {
                    $out[$itemId][$languageId] = $texts['label'];
                }
            }
        }

        return $out;
    }

    /**
     * The texts of the items as the admin answers and the menu bundles carry them: one row per language that has a
     * text, ordered by language id.
     *
     * @param list<int> $itemIds
     *
     * @return array<int, list<array{language_id: int, locale: string, label: string|null, description: string|null, aria_label: string|null}>>
     */
    public function rows(array $itemIds): array
    {
        $locales = $this->locales();
        $out = [];
        foreach ($this->byLanguage($itemIds) as $itemId => $byLanguage) {
            foreach ($byLanguage as $languageId => $texts) {
                if (!isset($locales[$languageId])) {
                    continue;
                }
                $out[$itemId][] = ['language_id' => $languageId, 'locale' => $locales[$languageId]] + $texts;
            }
        }

        return $out;
    }

    /**
     * Sets one text of an item in one language; null or an empty text removes it.
     */
    public function write(int $itemId, int $languageId, string $key, ?string $content): void
    {
        if (!in_array($key, self::KEYS, true)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a menu text.', $key));
        }
        if ($content === null || trim($content) === '') {
            $this->texts->delete(TextStore::OWNER_NAVIGATION_ITEM, $itemId, $key, $languageId);

            return;
        }
        $this->texts->write(TextStore::OWNER_NAVIGATION_ITEM, $itemId, $key, $languageId, $content);
    }

    /**
     * Replaces every text of an item: the languages and keys the set does not carry are removed.
     * A language that is not live (marked deleted, D267) keeps its stored text: it is neither removed nor written (D278).
     *
     * @param array<int, array{label?: string|null, description?: string|null, aria_label?: string|null}> $byLanguage
     *        language id => texts
     */
    public function replace(int $itemId, array $byLanguage): void
    {
        $live = array_flip($this->languages->findLiveIds());
        $stored = $this->byLanguage([$itemId])[$itemId] ?? [];
        foreach ($stored as $languageId => $texts) {
            if (!isset($live[$languageId])) {
                continue;
            }
            foreach (self::KEYS as $key) {
                if ($texts[$key] !== null && !isset($byLanguage[$languageId][$key])) {
                    $this->texts->delete(TextStore::OWNER_NAVIGATION_ITEM, $itemId, $key, $languageId);
                }
            }
        }
        foreach ($byLanguage as $languageId => $texts) {
            if (!isset($live[$languageId])) {
                continue;
            }
            foreach (self::KEYS as $key) {
                $content = $texts[$key] ?? null;
                if ($content !== null && trim($content) !== '' && ($stored[$languageId][$key] ?? null) !== $content) {
                    $this->texts->write(TextStore::OWNER_NAVIGATION_ITEM, $itemId, $key, $languageId, $content);
                }
            }
        }
    }

    /**
     * Removes every text of the items (the items are deleted).
     *
     * @param list<int> $itemIds
     */
    public function deleteItems(array $itemIds): void
    {
        foreach ($itemIds as $itemId) {
            $this->texts->deleteOwner(TextStore::OWNER_NAVIGATION_ITEM, $itemId);
        }
    }

    /** @return array<int, string> language id => locale */
    private function locales(): array
    {
        $out = [];
        foreach ($this->languages->findLiveLanguages() as $language) {
            $languageId = $language->getId();
            if ($languageId !== null) {
                $out[$languageId] = (string) $language->getLocale();
            }
        }

        return $out;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Navigation;

use App\Entity\NavigationMenuItem;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\LookupService;

/**
 * Applies and resolves the texts of menu items (owner `navigation_item` of the text store, {@see NavigationItemTexts}).
 *
 * A group heading or an external link shows its `label`; a page item shows its page's title, and every item may carry a
 * per-language `description` and `aria_label`. There is no stored label outside the text store.
 */
final class NavigationMenuItemTranslationSupport
{
    public function __construct(
        private readonly NavigationItemTexts $itemTexts,
    ) {
    }

    /**
     * Replace an item's texts from an admin or import payload. A `translations` array is the whole set, the
     * presentation texts (`description`, `aria_label`) included: the languages it carries are written, the
     * languages it does not carry are removed. A bare `label` sets the label in the effective default language only.
     * The item must be stored (it has an id).
     *
     * Page items are presentation-only: their menu label always comes from the page title, so a `label` sent for a
     * page item is ignored; their rows may still carry a `description` and an `aria_label`.
     *
     * @param array<string, mixed> $data
     */
    public function syncMenuItemTranslations(NavigationMenuItem $item, array $data, int $defaultLanguageId): void
    {
        $itemId = $item->getId();
        if ($itemId === null) {
            throw new \LogicException('Menu texts are written for an item that is stored.');
        }
        $labelDriven = $this->isTranslatableItemType($item->getItemType()?->getLookupCode() ?? '');

        if (array_key_exists('translations', $data) && is_array($data['translations'])) {
            $byLanguage = [];
            foreach ($data['translations'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $languageId = $row['language_id'] ?? null;
                if (!is_int($languageId) && !is_numeric($languageId)) {
                    continue;
                }
                $languageId = (int) $languageId;
                if (isset($byLanguage[$languageId])) {
                    continue;
                }
                $byLanguage[$languageId] = [
                    'label' => $labelDriven ? $this->clean($row['label'] ?? null) : null,
                    'description' => $this->clean($row['description'] ?? null),
                    'aria_label' => $this->clean($row['aria_label'] ?? null),
                ];
            }
            $this->itemTexts->replace($itemId, $byLanguage);

            return;
        }

        if ($labelDriven && array_key_exists('label', $data)) {
            $label = $data['label'];
            $this->itemTexts->write($itemId, $defaultLanguageId, 'label', is_string($label) ? $label : null);
        }
    }

    /**
     * Set one text of an item in one language and leave every other text as it is (the Translations screen). An
     * empty value removes the text.
     */
    public function writeText(NavigationMenuItem $item, int $languageId, string $field, ?string $value): void
    {
        $itemId = $item->getId();
        if ($itemId === null) {
            throw new \LogicException('A text is written for an item that is stored.');
        }
        $this->itemTexts->write($itemId, $languageId, $field, $value);
    }

    /**
     * The label of an item along a language chain; null when no language of the chain has one.
     *
     * @param array<int, string> $labelsByLanguage
     * @param list<int> $chain
     */
    public function resolveLabel(array $labelsByLanguage, array $chain): ?string
    {
        return TranslationResolver::pickAlong($labelsByLanguage, $chain);
    }

    /**
     * A presentation text (description or accessible label) along a language chain.
     *
     * @param array<int, string|null> $valuesByLanguage
     * @param list<int> $chain
     */
    public function resolveText(array $valuesByLanguage, array $chain): ?string
    {
        return TranslationResolver::pickAlong($valuesByLanguage, $chain);
    }

    public function isTranslatableItemType(string $typeCode): bool
    {
        return $typeCode === LookupService::NAVIGATION_ITEM_TYPE_GROUP
            || $typeCode === LookupService::NAVIGATION_ITEM_TYPE_EXTERNAL_URL;
    }

    /**
     * A group heading or an external link needs a label in at least one language.
     *
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException when such an item has no label at all
     */
    public function assertTranslatableLabelsPresent(array $data, string $typeCode): void
    {
        if (!$this->isTranslatableItemType($typeCode)) {
            return;
        }

        if (array_key_exists('translations', $data) && is_array($data['translations'])) {
            foreach ($data['translations'] as $row) {
                if (is_array($row) && $this->clean($row['label'] ?? null) !== null) {
                    return;
                }
            }
        }

        if ($this->clean($data['label'] ?? null) !== null) {
            return;
        }

        throw new \InvalidArgumentException('Group headings and external links require at least one translated label.');
    }

    private function clean(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

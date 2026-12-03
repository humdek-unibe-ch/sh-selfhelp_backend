<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Navigation;

use App\Entity\Language;
use App\Entity\NavigationMenuItem;
use App\Entity\NavigationMenuItemTranslation;
use App\Repository\NavigationMenuItemTranslationRepository;
use App\Service\CMS\Translation\TranslatableWriteGuard;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\LookupService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Syncs and resolves translatable labels for group/external navigation menu items.
 */
final class NavigationMenuItemTranslationSupport
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NavigationMenuItemTranslationRepository $translationRepository,
    ) {
    }

    /**
     * Refuse a payload that carries menu text under the language-independent row, before anything is changed
     * (contract C10). The write itself refuses the same way ({@see self::upsertTranslation()}).
     *
     * @param array<string, mixed> $data
     * @throws \App\Exception\ServiceException 400 `language_independent_not_translatable`
     */
    public function assertTextsAllowed(array $data): void
    {
        $rows = is_array($data['translations'] ?? null) ? $data['translations'] : [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $languageId = $row['language_id'] ?? $row['languageId'] ?? null;
            if (!is_numeric($languageId)) {
                continue;
            }
            $text = '';
            foreach (['label', 'description', 'aria_label'] as $key) {
                $value = $row[$key] ?? null;
                $text .= is_string($value) ? $value : '';
            }
            TranslatableWriteGuard::assertAllowed((int) $languageId, $text, 'menu item texts');
        }
    }

    /**
     * Replace an item's translations from an admin/import payload. A
     * `translations` array is a full replace including the presentation
     * fields (`description`, `aria_label`): the languages it carries are
     * updated or created, the languages it does not carry are removed. A bare
     * `label` upserts the default-language label only.
     *
     * Page items are presentation-only: their menu label always comes from
     * the page title, but translation rows may still carry a per-language
     * `description` / `aria_label` (shown under mega-menu entries).
     *
     * @param array<string, mixed> $data
     */
    public function syncMenuItemTranslations(NavigationMenuItem $item, array $data, int $defaultLanguageId): void
    {
        $typeCode = $item->getItemType()?->getLookupCode() ?? '';
        $labelDriven = $this->isTranslatableItemType($typeCode);

        if (array_key_exists('translations', $data) && is_array($data['translations'])) {
            /** @var list<array<string, mixed>> $translationRows */
            $translationRows = array_values($data['translations']);
            $this->replaceTranslationsFromPayload($item, $translationRows, $defaultLanguageId, $labelDriven);

            return;
        }

        if (!$labelDriven) {
            return;
        }

        if (array_key_exists('label', $data)) {
            $label = $data['label'];
            if (is_string($label) && $label !== '') {
                $this->upsertTranslation($item, $defaultLanguageId, $label);
                $item->setLabel($label);
            } elseif ($label === null || $label === '') {
                $item->setLabel(null);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $translations
     */
    private function replaceTranslationsFromPayload(
        NavigationMenuItem $item,
        array $translations,
        int $defaultLanguageId,
        bool $labelDriven = true,
    ): void {
        $itemId = $item->getId();
        /** @var array<int, NavigationMenuItemTranslation> $stored the rows the item has now, by language */
        $stored = [];
        if ($itemId !== null) {
            foreach ($this->translationRepository->findByMenuItemId($itemId) as $storedRow) {
                $storedLanguageId = $storedRow->getLanguage()?->getId();
                if ($storedLanguageId !== null) {
                    $stored[$storedLanguageId] = $storedRow;
                }
            }
        }

        $defaultLabel = null;
        /** @var array<int, true> $seenLanguageIds */
        $seenLanguageIds = [];
        foreach ($translations as $row) {
            $languageId = $row['language_id'] ?? $row['languageId'] ?? null;
            $label = $row['label'] ?? null;
            if (!is_int($languageId) && !is_numeric($languageId)) {
                continue;
            }
            $trimmed = is_string($label) ? trim($label) : '';
            if ($labelDriven && $trimmed === '') {
                continue;
            }
            if (!$labelDriven && $trimmed === '' && !$this->rowHasPresentation($row)) {
                continue;
            }
            $languageId = (int) $languageId;
            if (isset($seenLanguageIds[$languageId])) {
                continue;
            }
            $seenLanguageIds[$languageId] = true;
            $this->upsertTranslation($item, $languageId, $trimmed !== '' ? $trimmed : null, $row);
            if ($languageId === $defaultLanguageId && $trimmed !== '') {
                $defaultLabel = $trimmed;
            }
        }

        // The payload is the whole set: the rows of the languages it does not carry go. A row it carries was updated
        // in place above. (Removing every row first and looking each one up again loaded the same row as a second
        // object, and the flush then deleted it: the texts a builder save sent again were lost.)
        foreach ($stored as $storedLanguageId => $storedRow) {
            if (!isset($seenLanguageIds[$storedLanguageId])) {
                $this->entityManager->remove($storedRow);
            }
        }

        if (!$labelDriven) {
            // Page items keep a NULL stored label — the menu label is the page title.
            return;
        }

        // The payload is the whole set of texts: the stored label is its label in the effective default language, or
        // none (never the first language that happens to be stored, see defaultLabelOf()).
        $item->setLabel($defaultLabel);
    }

    /**
     * The item's stored `label` is the label in the effective default language, the last step of the read chain
     * ({@see self::resolveLabel()}). It never takes "whichever language is stored first": that was a second fallback
     * chain on the write side (rule 2.8). An item without a label in the default language has no stored label.
     */
    private function defaultLabelOf(int $itemId, int $defaultLanguageId): ?string
    {
        $labels = $this->translationRepository->findLabelsByMenuItemIds([$itemId]);

        return TranslationResolver::pickAlong($labels[$itemId] ?? [], [$defaultLanguageId]);
    }

    /**
     * Set one text of one language of an item and leave every other text as it is (the Translations screen writes a
     * unit, never the whole set the way {@see self::syncMenuItemTranslations()} replaces it). An empty value clears
     * the text; a row that ends with no text at all is removed. A label also refreshes the item's stored `label`.
     *
     * @param string $field `label`, `description` or `aria_label`
     * @throws \App\Exception\ServiceException 400 `language_independent_not_translatable`
     */
    public function writeText(NavigationMenuItem $item, int $languageId, string $field, ?string $value, int $defaultLanguageId): void
    {
        $itemId = $item->getId();
        if ($itemId === null) {
            throw new \LogicException('A text is written for an item that is stored.');
        }
        $value = $value === null || trim($value) === '' ? null : $value;
        TranslatableWriteGuard::assertAllowed($languageId, $value, sprintf('menu item %d %s', $itemId, $field));

        $row = $this->translationRepository->findOneBy(['menuItem' => $itemId, 'language' => $languageId]);
        if (!$row instanceof NavigationMenuItemTranslation) {
            if ($value === null) {
                return;
            }
            $row = (new NavigationMenuItemTranslation())
                ->setMenuItem($item)
                ->setLanguage($this->entityManager->getReference(Language::class, $languageId));
            $this->entityManager->persist($row);
        }

        match ($field) {
            'label' => $row->setLabel($value),
            'description' => $row->setDescription($value),
            'aria_label' => $row->setAriaLabel($value),
            default => throw new \InvalidArgumentException(sprintf('"%s" is not a menu text.', $field)),
        };

        if ($row->getLabel() === null && $row->getDescription() === null && $row->getAriaLabel() === null) {
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();

        if ($field === 'label' && $this->isTranslatableItemType($item->getItemType()?->getLookupCode() ?? '')) {
            $item->setLabel($this->defaultLabelOf($itemId, $defaultLanguageId));
            $this->entityManager->flush();
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowHasPresentation(array $row): bool
    {
        $description = $row['description'] ?? null;
        $ariaLabel = $row['aria_label'] ?? null;

        return (is_string($description) && trim($description) !== '')
            || (is_string($ariaLabel) && trim($ariaLabel) !== '');
    }

    /**
     * @param array<string, mixed>|null $presentation
     */
    public function upsertTranslation(NavigationMenuItem $item, int $languageId, ?string $label, ?array $presentation = null): void
    {
        $description = null;
        $ariaLabel = null;
        if ($presentation !== null) {
            $desc = $presentation['description'] ?? null;
            $description = is_string($desc) && $desc !== '' ? $desc : null;
            $aria = $presentation['aria_label'] ?? null;
            $ariaLabel = is_string($aria) && $aria !== '' ? $aria : null;
        }

        // C10: the label, description and aria label of a menu item are translatable text; never under language id 1.
        TranslatableWriteGuard::assertAllowed(
            $languageId,
            ($label ?? '') . ($description ?? '') . ($ariaLabel ?? ''),
            sprintf('menu item %s texts', $item->getId() !== null ? (string) $item->getId() : '(new)'),
        );

        $itemId = $item->getId();
        if ($itemId === null) {
            $translation = (new NavigationMenuItemTranslation())
                ->setMenuItem($item)
                ->setLanguage($this->entityManager->getReference(Language::class, $languageId))
                ->setLabel($label)
                ->setDescription($description)
                ->setAriaLabel($ariaLabel);
            $this->entityManager->persist($translation);

            return;
        }

        $existing = $this->translationRepository->findOneBy([
            'menuItem' => $itemId,
            'language' => $languageId,
        ]);
        if ($existing instanceof NavigationMenuItemTranslation) {
            $existing->setLabel($label);
            if ($presentation !== null) {
                $existing->setDescription($description);
                $existing->setAriaLabel($ariaLabel);
            }

            return;
        }

        $translation = (new NavigationMenuItemTranslation())
            ->setMenuItem($item)
            ->setLanguage($this->entityManager->getReference(Language::class, $languageId))
            ->setLabel($label)
            ->setDescription($description)
            ->setAriaLabel($ariaLabel);
        $this->entityManager->persist($translation);
    }

    /**
     * Resolve the label of a group or external-link item: the translation chain
     * ({@see TranslationResolver::chain()}: requested language, effective default
     * language), then the item's own stored `label` as the last step.
     *
     * @param array<int, string> $labelsByLanguage
     * @param list<int> $chain languages to read, in order
     */
    public function resolveLabel(
        array $labelsByLanguage,
        ?string $storedLabel,
        array $chain,
    ): ?string {
        $label = TranslationResolver::pickAlong($labelsByLanguage, $chain);
        if ($label !== null) {
            return $label;
        }
        if ($storedLabel !== null && $storedLabel !== '') {
            return $storedLabel;
        }

        return null;
    }

    /**
     * Resolve one translated text field along the translation chain.
     *
     * @param array<int, ?string> $valuesByLanguage
     * @param list<int> $chain languages to read, in order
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
     * @param array<string, mixed> $data
     */
    public function assertTranslatableLabelsPresent(array $data, string $typeCode, int $defaultLanguageId): void
    {
        if (!$this->isTranslatableItemType($typeCode)) {
            return;
        }

        if (array_key_exists('translations', $data) && is_array($data['translations'])) {
            foreach ($data['translations'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $label = $row['label'] ?? null;
                if (is_string($label) && trim($label) !== '') {
                    return;
                }
            }
        }

        $label = $data['label'] ?? null;
        if (is_string($label) && trim($label) !== '') {
            return;
        }

        throw new \InvalidArgumentException('Group headings and external links require at least one translated label.');
    }
}

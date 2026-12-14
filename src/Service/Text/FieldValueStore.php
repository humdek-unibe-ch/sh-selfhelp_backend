<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Entity\Field;
use App\Exception\ServiceException;
use App\Service\CMS\Common\SectionSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes the value of one field of a section or a page to the place its kind belongs to: a translatable field is a
 * text of the owner in a real language ({@see TextStore}, key = the field name); a field that is not translatable is a
 * property without a language ({@see PropertyStore}).
 *
 * The one place that decides it, so the admin save, a section import, a duplicate, the CMS app wizard and a version
 * restore cannot disagree about where a field's value goes. It owns no cache and sends no notice: the caller's write
 * path does.
 */
final class FieldValueStore
{
    public function __construct(
        private readonly TextStore $texts,
        private readonly PropertyStore $properties,
        private readonly StructureTexts $structures,
    ) {
    }

    /**
     * A structured property ({@see StructureTexts}, a select's options) is checked first: a text member inside it is
     * refused (`400 text_in_structure`); after the save the texts of items that are no longer in it are removed.
     *
     * @param int|null $languageId the real language of a text; ignored for a property
     * @throws \InvalidArgumentException a text without a real language
     * @throws ServiceException 400 when a structured property is not valid
     */
    public function writeSectionField(int $sectionId, Field $field, ?int $languageId, string $content): void
    {
        if ($field->isTranslatable()) {
            $this->texts->write(TextStore::OWNER_SECTION, $sectionId, (string) $field->getName(), (int) $languageId, $content);

            return;
        }
        $name = (string) $field->getName();
        // A setting that is empty (or `debug` that is off) is not stored: a section without the row has none
        if (SectionSettings::isSetting($name) && self::isUnsetSetting($name, $content)) {
            $this->properties->deleteSection($sectionId, (int) $field->getId());

            return;
        }
        $keys = $this->structures->checkOnSave($name, $content);
        $this->properties->writeSection($sectionId, (int) $field->getId(), $content);
        if ($keys !== null) {
            $this->texts->pruneKeys(TextStore::OWNER_SECTION, $sectionId, $name . '.', $keys);
        }
    }

    private static function isUnsetSetting(string $name, string $content): bool
    {
        if ($name === SectionSettings::DEBUG) {
            return !in_array(strtolower(trim($content)), ['1', 'true', 'on'], true);
        }

        return trim($content) === '';
    }

    /**
     * Stores the text of one item of a structured property of a section (the label of an option), in a real language.
     * The item has to be in the property as it is stored now.
     *
     * @param string|null $part the declared text member; null = the first (main) one
     * @param string|null $childId the id of a child item of the item (a choice of a list control); null = the item itself
     * @throws ServiceException 400 `text_item_unknown` when the item is not in the stored property
     */
    public function writeSectionItemText(int $sectionId, string $fieldName, string $itemId, ?string $part, int $languageId, string $content, ?string $childId = null): void
    {
        $key = $this->structures->keyFor($fieldName, $itemId, $part, $childId);
        $stored = $this->properties->ofSections([$sectionId], [$fieldName])[$sectionId][$fieldName] ?? '';
        if (!in_array($key, $this->structures->checkOnSave($fieldName, $stored) ?? [], true)) {
            throw new ServiceException(
                'text_item_unknown',
                Response::HTTP_BAD_REQUEST,
                ['code' => 'text_item_unknown', 'field' => $fieldName, 'item' => $itemId],
            );
        }
        $this->texts->write(TextStore::OWNER_SECTION, $sectionId, $key, $languageId, $content);
    }

    /**
     * @param int|null $languageId the real language of a text; ignored for a property
     * @throws \InvalidArgumentException a text without a real language
     */
    public function writePageField(int $pageId, Field $field, ?int $languageId, string $content): void
    {
        if ($field->isTranslatable()) {
            $this->texts->write(TextStore::OWNER_PAGE, $pageId, (string) $field->getName(), (int) $languageId, $content);

            return;
        }
        $this->properties->writePage($pageId, (int) $field->getId(), $content);
    }

    /** Removes the value of a field of a section: one language of a text (every language when null), or the property. */
    public function deleteSectionField(int $sectionId, Field $field, ?int $languageId = null): void
    {
        if ($field->isTranslatable()) {
            $this->texts->delete(TextStore::OWNER_SECTION, $sectionId, (string) $field->getName(), $languageId);

            return;
        }
        $this->properties->deleteSection($sectionId, (int) $field->getId());
    }

    /** Removes the value of a field of a page: one language of a text (every language when null), or the property. */
    public function deletePageField(int $pageId, Field $field, ?int $languageId = null): void
    {
        if ($field->isTranslatable()) {
            $this->texts->delete(TextStore::OWNER_PAGE, $pageId, (string) $field->getName(), $languageId);

            return;
        }
        $this->properties->deletePage($pageId, (int) $field->getId());
    }

    /**
     * What is stored for a section, for the readers of its configuration: field name (or text key of an item of a
     * structured property) => language key => content. A text is under the id of its language, a property under
     * {@see PropertyStore::NO_LANGUAGE}. Nothing else is added: no style default, no fallback. The five settings
     * (condition, data_config, css, css_mobile, debug) are not here: they are flat on the rows of the section tree.
     *
     * @return array<string, array<int, string>>
     */
    public function rawOfSection(int $sectionId): array
    {
        return $this->rawOfSections([$sectionId])[$sectionId] ?? [];
    }

    /**
     * {@see self::rawOfSection()} of many sections with one read of the texts and one read of the properties, so the cost of a
     * page does not follow its number of sections (rule 11.2). A section that holds nothing is not in the answer.
     *
     * @param list<int> $sectionIds
     * @return array<int, array<string, array<int, string>>> section id => field name (or text key) => language key => content
     */
    public function rawOfSections(array $sectionIds): array
    {
        if ($sectionIds === []) {
            return [];
        }

        $raw = [];
        foreach ($this->texts->all(TextStore::OWNER_SECTION, $sectionIds) as $sectionId => $byKey) {
            foreach ($byKey as $key => $byLanguage) {
                foreach ($byLanguage as $languageId => $content) {
                    $raw[$sectionId][$key][$languageId] = $content;
                }
            }
        }
        foreach ($this->properties->ofSections($sectionIds) as $sectionId => $byName) {
            foreach ($byName as $name => $content) {
                if (!SectionSettings::isSetting($name)) {
                    $raw[$sectionId][$name][PropertyStore::NO_LANGUAGE] = $content;
                }
            }
        }

        return $raw;
    }

    /** Copies every text and property of a section to another section (a duplicate). */
    public function copySection(int $fromSectionId, int $toSectionId): void
    {
        $this->texts->copyOwner(TextStore::OWNER_SECTION, $fromSectionId, $toSectionId);
        $this->properties->copySection($fromSectionId, $toSectionId);
    }

    /** Removes every text and property of a section (the section is deleted). */
    public function deleteSection(int $sectionId): void
    {
        $this->texts->deleteOwner(TextStore::OWNER_SECTION, $sectionId);
        $this->properties->deleteAllOfSection($sectionId);
    }

    /** Removes every text and property of a page (the page is deleted). */
    public function deletePage(int $pageId): void
    {
        $this->texts->deleteOwner(TextStore::OWNER_PAGE, $pageId);
        $this->properties->deleteAllOfPage($pageId);
    }
}

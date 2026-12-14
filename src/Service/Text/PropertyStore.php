<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Repository\PagePropertyRepository;
use App\Repository\SectionPropertyRepository;

/**
 * The properties of sections and pages: the values of fields with `translatable = false`, one value for everybody
 * (`section_properties`, `page_properties`). A property has no language and no chain.
 *
 * Like {@see TextStore} for texts, this is the only class that writes the two property tables. It clears no cache
 * and sends no change notice: the owner's write path does.
 */
final class PropertyStore
{
    /**
     * The language key under which a reader that holds the texts and the properties of an owner side by side
     * (field name => language key => content) keeps a property: a value without a language. A real language is never 0.
     */
    public const NO_LANGUAGE = 0;

    public function __construct(
        private readonly SectionPropertyRepository $sectionProperties,
        private readonly PagePropertyRepository $pageProperties,
    ) {
    }

    /**
     * The properties of sections by field name.
     *
     * @param list<int> $sectionIds
     * @param list<string>|null $fieldNames only these fields; null = every field
     *
     * @return array<int, array<string, string>> section id => field name => content
     */
    public function ofSections(array $sectionIds, ?array $fieldNames = null): array
    {
        $values = [];
        foreach ($this->sectionProperties->fetchForSections($sectionIds, $fieldNames) as $sectionId => $byName) {
            foreach ($byName as $name => $row) {
                $values[$sectionId][$name] = $row['content'];
            }
        }

        return $values;
    }

    /**
     * The value of one field in every section that has it.
     *
     * @return array<int, string> section id => content
     */
    public function ofFieldInAllSections(string $fieldName): array
    {
        return $this->sectionProperties->fetchAllOfField($fieldName);
    }

    /**
     * The properties of pages by field name.
     *
     * @param list<int> $pageIds
     * @param list<string>|null $fieldNames only these fields; null = every field
     *
     * @return array<int, array<string, string>> page id => field name => content
     */
    public function ofPages(array $pageIds, ?array $fieldNames = null): array
    {
        $values = [];
        foreach ($this->pageProperties->fetchForPages($pageIds, $fieldNames) as $pageId => $byName) {
            foreach ($byName as $name => $row) {
                $values[$pageId][$name] = $row['content'];
            }
        }

        return $values;
    }

    /** Stores the property of a field of a section; an earlier value is replaced. */
    public function writeSection(int $sectionId, int $fieldId, string $content): void
    {
        $this->sectionProperties->upsert($sectionId, $fieldId, $content);
    }

    /** Stores the property of a field of a page; an earlier value is replaced. */
    public function writePage(int $pageId, int $fieldId, string $content): void
    {
        $this->pageProperties->upsert($pageId, $fieldId, $content);
    }

    /** Removes the property of a field of a section. */
    public function deleteSection(int $sectionId, int $fieldId): void
    {
        $this->sectionProperties->delete($sectionId, $fieldId);
    }

    /** Removes the property of a field of a page. */
    public function deletePage(int $pageId, int $fieldId): void
    {
        $this->pageProperties->delete($pageId, $fieldId);
    }

    /** Removes every property of a section. */
    public function deleteAllOfSection(int $sectionId): void
    {
        $this->sectionProperties->deleteSection($sectionId);
    }

    /** Removes every property of a page. */
    public function deleteAllOfPage(int $pageId): void
    {
        $this->pageProperties->deletePage($pageId);
    }

    /** Copies every property of a section to another (a duplicate); the target's own properties are replaced. */
    public function copySection(int $fromSectionId, int $toSectionId): void
    {
        $this->sectionProperties->deleteSection($toSectionId);
        $this->sectionProperties->copySection($fromSectionId, $toSectionId);
    }
}

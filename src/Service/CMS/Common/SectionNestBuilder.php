<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Common;

use App\Entity\Section;
use App\Repository\StylesFieldRepository;

/**
 * Builds a nested section tree and applies section translations (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionNestBuilder
{
    public function __construct(
        private readonly StylesFieldRepository $stylesFieldRepository,
        private readonly SectionDataApplicator $dataApplicator,
    ) {
    }

    /**
     * Build a nested hierarchical structure from flat sections array
     *
     * @param list<array<string, mixed>> $sections Flat array of sections with path and level information
     * @param bool $applyData Whether to apply data to sections
     * @param int $languageId Language ID for data retrieval (0 = no language: the tree is not for one reader)
     * @return list<array<string, mixed>> Hierarchical structure of sections
     */
    public function buildNestedSections(array $sections, bool $applyData = false, int $languageId = 0): array
    {
        // Create a map of sections by ID for quick lookup
        $sectionsById = [];
        $rootSections = [];

        // First pass: index all sections by ID
        foreach ($sections as $section) {
            $section['children'] = [];
            if ($applyData) {
                $this->dataApplicator->applySectionData($section, $languageId);
            }
            $sectionsById[$this->dataApplicator->asInt($section['id'])] = $section;
        }

        // Second pass: build the hierarchy
        foreach ($sections as $section) {
            $id = $this->dataApplicator->asInt($section['id']);

            // If it's a root section (level 0), add to root array
            if ($section['level'] === 0) {
                $rootSections[] = &$sectionsById[$id];
            } else {
                // Find parent using the path
                $pathParts = explode(',', $this->dataApplicator->asString($section['path']));
                if (count($pathParts) >= 2) {
                    $parentId = (int) $pathParts[count($pathParts) - 2];

                    // If parent exists, add this as its child
                    if (isset($sectionsById[$parentId]) && is_array($sectionsById[$parentId]['children'] ?? null)) {
                        $sectionsById[$parentId]['children'][] = &$sectionsById[$id];
                    }
                }
            }
        }

        // Recursively sort children by position
        $sortChildren = function (array &$nodes) use (&$sortChildren): void {
            usort($nodes, static function ($a, $b): int {
                $posA = is_array($a) && isset($a['position']) ? $a['position'] : 0;
                $posB = is_array($b) && isset($b['position']) ? $b['position'] : 0;
                return $posA <=> $posB;
            });
            foreach ($nodes as &$node) {
                if (is_array($node) && !empty($node['children']) && is_array($node['children'])) {
                    $sortChildren($node['children']);
                }
            }
            unset($node);
        };
        $sortChildren($rootSections);

        /** @var list<array<string, mixed>> $rootSections */
        return $rootSections;
    }

    /**
     * Recursively extract all section IDs from a hierarchical sections structure
     * 
     * @param list<array<string, mixed>> $sections Hierarchical sections structure
     * @return list<int> Flat array of section IDs
     */
    public function extractSectionIds(array $sections): array
    {
        $ids = [];

        foreach ($sections as $section) {
            if (isset($section['id'])) {
                $ids[] = $this->dataApplicator->asInt($section['id']);
            }

            // Process children recursively
            if (isset($section['children']) && is_array($section['children']) && $section['children'] !== []) {
                /** @var list<array<string, mixed>> $children */
                $children = $section['children'];
                $childIds = $this->extractSectionIds($children);
                $ids = array_merge($ids, $childIds);
            }
        }

        return $ids;
    }

    /**
     * Apply translations to sections recursively
     * 
     * @param list<array<string, mixed>> &$sections The sections to apply translations to (passed by reference)
     * @param array<int|string, array<string, mixed>> $translations The translations keyed by section ID
     * @param array<int|string, array<string, mixed>> $defaultTranslations Default language translations for fallback
     * @param array<int|string, array<string, mixed>> $propertyTranslations Property values (no language) by section ID and field name
     */
    public function applySectionTranslations(
        array &$sections,
        array $translations,
        array $defaultTranslations = [],
        array $propertyTranslations = []
    ): void {
        // First pass: collect all unique style IDs to batch fetch default values
        $styleIds = $this->collectUniqueStyleIds($sections);

        // Batch fetch default values for all styles in one query to avoid N+1
        $defaultValuesByStyle = [];
        if (!empty($styleIds)) {
            $defaultValuesByStyle = $this->stylesFieldRepository->findDefaultValuesByStyleIds($styleIds);
        }

        // Second pass: apply translations and default values
        $this->applySectionTranslationsRecursive(
            $sections,
            $translations,
            $defaultTranslations,
            $propertyTranslations,
            $defaultValuesByStyle
        );
    }

    /**
     * Collect all unique style IDs from sections recursively
     * 
     * @param list<array<string, mixed>> $sections The sections to collect style IDs from
     * @return list<int> Array of unique style IDs
     */
    private function collectUniqueStyleIds(array $sections): array
    {
        $styleIds = [];

        foreach ($sections as $section) {
            $styleId = $section['id_styles'] ?? null;
            if ($styleId !== null) {
                $styleIds[$this->dataApplicator->asInt($styleId)] = true; // Use array key to ensure uniqueness
            }

            // Process children recursively
            if (isset($section['children']) && is_array($section['children'])) {
                /** @var list<array<string, mixed>> $children */
                $children = $section['children'];
                $childStyleIds = $this->collectUniqueStyleIds($children);
                foreach ($childStyleIds as $childStyleId) {
                    $styleIds[$childStyleId] = true;
                }
            }
        }

        return array_keys($styleIds);
    }

    /**
     * Apply translations to sections recursively with pre-fetched default values
     * 
     * @param list<array<string, mixed>> &$sections The sections to apply translations to (passed by reference)
     * @param array<int|string, array<string, mixed>> $translations The translations keyed by section ID
     * @param array<int|string, array<string, mixed>> $defaultTranslations Default language translations for fallback
     * @param array<int|string, array<string, mixed>> $propertyTranslations Property values (no language) by section ID and field name
     * @param array<int|string, array<string, mixed>> $defaultValuesByStyle Pre-fetched default values organized by style ID
     */
    private function applySectionTranslationsRecursive(
        array &$sections,
        array $translations,
        array $defaultTranslations = [],
        array $propertyTranslations = [],
        array $defaultValuesByStyle = []
    ): void {
        foreach ($sections as &$section) {
            $sectionId = $this->dataApplicator->asInt($section['id'] ?? 0);

            if ($sectionId) {
                // Get the section's style ID to fetch default values if needed
                $styleId = $this->dataApplicator->asInt($section['id_styles'] ?? 0);

                // First apply property translations (for fields of type 1)
                if (isset($propertyTranslations[$sectionId])) {
                    $section = array_merge($section, $propertyTranslations[$sectionId]);
                }

                // Then apply default language translations as fallback
                if (isset($defaultTranslations[$sectionId])) {
                    $section = array_merge($section, $defaultTranslations[$sectionId]);
                }

                // Finally apply requested language translations (overriding any fallbacks)
                if (isset($translations[$sectionId])) {
                    $section = array_merge($section, $translations[$sectionId]);
                }

                // For any fields that still don't have values, use pre-fetched default values
                if ($styleId && isset($defaultValuesByStyle[$styleId])) {
                    $stylesFields = $defaultValuesByStyle[$styleId];

                    // Apply default values for fields that don't have translations
                    foreach ($stylesFields as $fieldName => $defaultValue) {
                        // The five settings stay flat on the section; they have no `{content}` entry or default
                        if (SectionSettings::isSetting((string) $fieldName)) {
                            continue;
                        }
                        // Only apply default value if the field doesn't already have a value
                        // Check for null or empty string, not empty() which considers '0' as empty
                        if (!isset($section[$fieldName]) ||
                            !is_array($section[$fieldName]) ||
                            $section[$fieldName]['content'] === null ||
                            $section[$fieldName]['content'] === '') {
                            $section[$fieldName] = ['content' => $defaultValue];
                        }
                    }
                }
            }

            // Process children recursively
            if (isset($section['children']) && is_array($section['children'])) {
                /** @var list<array<string, mixed>> $children */
                $children = $section['children'];
                $this->applySectionTranslationsRecursive(
                    $children,
                    $translations,
                    $defaultTranslations,
                    $propertyTranslations,
                    $defaultValuesByStyle
                );
                $section['children'] = $children;
            }
        }
        unset($section);
    }

    /**
     * Normalize a Section entity for API response
     * 
     * @param Section|array<string, mixed> $section Section entity or array with section data
     * @return array<string, mixed> Normalized section data
     */
    public function normalizeSection($section): array
    {
        if ($section instanceof Section) {
            // It's an entity, convert to array
            return [
                'id' => $section->getId(),
                'name' => $section->getName(),
                'id_styles' => $section->getStyle() ? $section->getStyle()->getId() : null,
                'style_name' => $section->getStyle() ? $section->getStyle()->getName() : null,
            ];
        }

        // It's already an array, ensure it has the expected structure
        return array_merge([
            'id' => $section['id'] ?? null,
            'name' => $section['name'] ?? null,
            'id_styles' => $section['id_styles'] ?? null,
            'style_name' => $section['style_name'] ?? null,
        ], $section);
    }

}

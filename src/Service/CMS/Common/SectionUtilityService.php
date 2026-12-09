<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Common;

use App\Entity\Language;
use App\Entity\Section;

/**
 * Entry point for nested section trees and section data_config. Nesting is SectionNestBuilder; data binding is SectionDataApplicator (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionUtilityService
{
    public function __construct(
        private readonly SectionDataApplicator $dataApplicator,
        private readonly SectionNestBuilder $nestBuilder,
    ) {
    }

    /**
     * Build a nested hierarchical structure from flat sections array
     *
     * @param list<array<string, mixed>> $sections Flat array of sections with path and level information
     * @param bool $applyData Whether to apply data to sections
     * @param int $languageId Language ID for data retrieval
     * @return list<array<string, mixed>> Hierarchical structure of sections
     */
    public function buildNestedSections(array $sections, bool $applyData = false, int $languageId = Language::INDEPENDENT_ID): array
    {
        return $this->nestBuilder->buildNestedSections($sections, $applyData, $languageId);
    }

    /**
     * Recursively extract all section IDs from a hierarchical sections structure
     * 
     * @param list<array<string, mixed>> $sections Hierarchical sections structure
     * @return list<int> Flat array of section IDs
     */
    public function extractSectionIds(array $sections): array
    {
        return $this->nestBuilder->extractSectionIds($sections);
    }

    /**
     * Apply translations to sections recursively
     * 
     * @param list<array<string, mixed>> &$sections The sections to apply translations to (passed by reference)
     * @param array<int|string, array<string, mixed>> $translations The translations keyed by section ID
     * @param array<int|string, array<string, mixed>> $defaultTranslations Default language translations for fallback
     * @param array<int|string, array<string, mixed>> $propertyTranslations Property translations (language ID 1) for fields of type 1
     */
    public function applySectionTranslations(
        array &$sections,
        array $translations,
        array $defaultTranslations = [],
        array $propertyTranslations = []
    ): void
    {
        $this->nestBuilder->applySectionTranslations($sections, $translations, $defaultTranslations, $propertyTranslations);
    }

    /**
     * Normalize a Section entity for API response
     * 
     * @param Section|array<string, mixed> $section Section entity or array with section data
     * @return array<string, mixed> Normalized section data
     */
    public function normalizeSection($section): array
    {
        return $this->nestBuilder->normalizeSection($section);
    }

    /**
     * Retrieve data based on JSON configuration
     *
     * @param array<string, mixed> $dataConfig JSON structure defining data source
     * @param array<string, mixed> $params Parameters to replace in the config
     * @param int $languageId Language ID for data retrieval
     * @param array<string, mixed> $interpolationContext
     * @return array<array-key, mixed> Retrieved data or empty array if failed
     */
    public function retrieveData(array $dataConfig, array $params = [], int $languageId = Language::INDEPENDENT_ID, array $interpolationContext = []): array
    {
        return $this->dataApplicator->retrieveData($dataConfig, $params, $languageId, $interpolationContext);
    }

    /**
     * Apply data to a section
     *
     * @param array<string, mixed> &$section The section to apply data to (passed by reference)
     * @param int $languageId Language ID for data retrieval
     * @param array<string, mixed> $routeParams Public route URL parameters
     *   ({{route.*}} scope) — used by the form-record edit mode to resolve
     *   `load_record_from` into a concrete record id.
     */
    public function applySectionData(array &$section, int $languageId = Language::INDEPENDENT_ID, array $routeParams = []): void
    {
        $this->dataApplicator->applySectionData($section, $languageId, $routeParams);
    }

}

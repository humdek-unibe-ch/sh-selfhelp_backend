<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Service\CMS\Common\SectionSettings;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\PageSectionsReader;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Text\PropertyStore;
use App\Service\Text\StructureTexts;
use App\Service\Text\TextStore;

/**
 * Reads the texts and properties of a page for the page payload, along the translation chain (requested
 * language, then the effective default): the page's own fields (title, description, the modal properties), the
 * texts of a published version and the translated section tree of the draft.
 *
 * Of the classes that build the page payload this is the only one that reads the text store and the property store
 * for a page and its sections ({@see TextStore}, {@see PropertyStore}). The five settings of a section
 * ({@see SectionSettings}) are not read here: {@see PageSectionsReader} puts them flat on the section rows.
 */
class PageTextReader extends BaseService
{
    /**
     * Page behaviour property projected onto the single-page content response so the web renderer can open the page
     * inside a modal. Consumed by `@selfhelp/shared` `IPageContent.open_in_modal` and the frontend `DynamicPageClient`.
     */
    private const OPEN_IN_MODAL_FIELD = 'open_in_modal';

    /**
     * Modal-size page properties projected next to `open_in_modal` on the single-page content response. Free-text CSS
     * lengths or `auto`; empty means "use the frontend default (80%)". Consumed by `@selfhelp/shared`
     * `IPageContent.modal_width|modal_height` and `DynamicPageClient`.
     *
     * @var list<string>
     */
    private const MODAL_SIZE_FIELDS = ['modal_width', 'modal_height'];

    /**
     * The translatable page fields the page payload and the page lists read: the title and the description.
     *
     * @var list<string>
     */
    private const SEO_FIELDS = ['title', 'description'];

    public function __construct(
        private readonly TextStore $texts,
        private readonly PropertyStore $properties,
        private readonly StructureTexts $structures,
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /**
     * Extract language-specific translations from multi-language translation data
     *
     * Converts from:
     * section['translations'][language_id][field_name] = {content}
     *
     * To:
     * section[field_name] = {content}
     *
     * Each field takes the first language of the chain whose content is not missing
     * ({@see TranslationResolver::pickEntryAlong()}). A field with no value along the chain keeps what
     * the section already holds at the top level: the properties and the style default.
     *
     * IMPORTANT: This method ONLY adds/overrides translatable fields.
     * All other section fields (structure, config, etc.) are preserved.
     *
     * @param array<int, array<string, mixed>> &$sections Sections array (passed by reference)
     * @param list<int> $chain Language ids to read, in order ({@see TranslationResolver::chain()})
     */
    public function extractLanguageTranslations(array &$sections, array $chain): void
    {
        foreach ($sections as &$section) {
            // If section has translations data, pick every field along the chain
            if (isset($section['translations']) && is_array($section['translations'])) {
                /** @var array<array-key, mixed> $translations */
                $translations = $section['translations'];

                // field name => language id => entry, for the languages of the chain only
                $entriesByField = [];
                foreach ($chain as $chainLanguageId) {
                    $fieldsOfLanguage = $translations[$chainLanguageId] ?? null;
                    if (!is_array($fieldsOfLanguage)) {
                        continue;
                    }
                    foreach ($fieldsOfLanguage as $fieldName => $fieldData) {
                        if (is_array($fieldData) && array_key_exists('content', $fieldData)) {
                            $entriesByField[(string) $fieldName][$chainLanguageId] = ['content' => $fieldData['content']];
                        }
                    }
                }

                // Apply the picked entries as direct fields. This OVERRIDES existing field
                // values but doesn't remove other fields. A key with a dot is the text of an item inside a
                // structured property: it is filled into that property's items, not set as a field.
                $structureTexts = [];
                foreach ($entriesByField as $fieldName => $entriesByLanguage) {
                    $picked = TranslationResolver::pickEntryAlong($entriesByLanguage, $chain);
                    if ($picked === null) {
                        continue;
                    }
                    if (str_contains($fieldName, '.')) {
                        $structureTexts[$fieldName] = is_string($picked['content'] ?? null) ? $picked['content'] : '';
                    } else {
                        $section[$fieldName] = $picked;
                    }
                }
                if ($structureTexts !== []) {
                    $this->structures->fill($section, $structureTexts);
                }
            }

            // Remove what only the stored version holds after extraction: every language's texts, and the stored
            // properties (the flat fields of the node carry them, with the style defaults, as the page is drawn)
            unset($section['translations'], $section['properties']);

            // Recursively process children
            if (isset($section['children']) && is_array($section['children'])) {
                /** @var array<int, array<string, mixed>> $children */
                $children = $section['children'];
                $this->extractLanguageTranslations($children, $chain);
                $section['children'] = $children;
            }
        }
        unset($section);
    }

    /**
     * The page behaviour properties of the single-page response: `open_in_modal` (true only for the boolean-like
     * string `1`/`true`) and the optional `modal_width` / `modal_height` (the authored CSS length or `auto`, or null
     * so the frontend applies its default of 80%).
     *
     * @return array{open_in_modal: bool, modal_width: ?string, modal_height: ?string}
     */
    public function resolvePageBehaviour(int $pageId): array
    {
        $properties = $this->properties->ofPages([$pageId], [self::OPEN_IN_MODAL_FIELD, ...self::MODAL_SIZE_FIELDS])[$pageId] ?? [];

        return [
            'open_in_modal' => self::isOn($properties[self::OPEN_IN_MODAL_FIELD] ?? null),
            'modal_width' => self::lengthOrNull($properties['modal_width'] ?? null),
            'modal_height' => self::lengthOrNull($properties['modal_height'] ?? null),
        ];
    }

    /**
     * Resolve translated `title` + `description` (both translatable page fields) for a single page along the
     * translation chain (requested language, then the effective default language). Used by the single-page endpoints
     * so the frontend can build <title> / <meta description> without a second lookup against the nav list.
     *
     * @param list<int> $chain {@see TranslationResolver::chain()}
     * @return array{title: ?string, description: ?string}
     */
    public function resolvePageSeoFields(int $pageId, array $chain): array
    {
        $texts = $this->texts->resolved(TextStore::OWNER_PAGE, [$pageId], $chain, self::SEO_FIELDS)[$pageId] ?? [];

        return [
            'title' => $texts['title'] ?? null,
            'description' => $texts['description'] ?? null,
        ];
    }

    /**
     * Page settings as published: read from the version's `page` part, `fields` (name => [language id => content],
     * the texts) and `properties` (name => content). Title and description follow the translation chain (requested
     * language, then the effective default language), ignoring empty rich-text wrappers.
     *
     * @param array<array-key, mixed> $page the `page` part of a published version (only `fields` and `properties` are read)
     * @param list<int> $chain {@see TranslationResolver::chain()}
     * @return array{title: ?string, description: ?string, open_in_modal: bool, modal_width: ?string, modal_height: ?string}
     */
    public function publishedPageSettings(array $page, array $chain): array
    {
        $fields = is_array($page['fields'] ?? null) ? $page['fields'] : [];
        $properties = is_array($page['properties'] ?? null) ? $page['properties'] : [];

        $translated = static function (string $name) use ($fields, $chain): ?string {
            $byLanguage = [];
            if (is_array($fields[$name] ?? null)) {
                foreach ($fields[$name] as $languageId => $content) {
                    $byLanguage[(int) $languageId] = is_string($content) ? $content : null;
                }
            }

            return TranslationResolver::pickAlong($byLanguage, $chain);
        };
        $property = static fn (string $name): ?string => is_string($properties[$name] ?? null) ? $properties[$name] : null;

        return [
            'title' => $translated('title'),
            'description' => $translated('description'),
            'open_in_modal' => self::isOn($property(self::OPEN_IN_MODAL_FIELD)),
            'modal_width' => self::lengthOrNull($property('modal_width')),
            'modal_height' => self::lengthOrNull($property('modal_height')),
        ];
    }

    /**
     * The live (draft) section tree of a page, nested and translated for one language, before any data is
     * retrieved, value interpolated or condition evaluated.
     *
     * @param list<array<string, mixed>> $flatSections rows from {@see PageSectionsReader::hierarchicalByPageId()}
     * @return array<int, array<string, mixed>>
     */
    public function translatedDraftSections(array $flatSections, int $languageId): array
    {
        // Build nested hierarchical structure (without applying data initially)
        $sections = $this->sectionUtilityService->buildNestedSections($flatSections, false, $languageId);

        // Extract all section IDs from the hierarchical structure
        $sectionIds = $this->sectionUtilityService->extractSectionIds($sections);

        // The texts of these sections along the translation chain (requested language, then the effective default)
        $resolved = $this->texts->resolved(
            TextStore::OWNER_SECTION,
            $sectionIds,
            $this->translationResolver->chain($languageId)
        );

        // The properties: one value for everybody
        $propertyEntries = $this->sectionProperties($sectionIds);

        // Apply translations to the sections recursively
        $this->sectionUtilityService->applySectionTranslations($sections, $this->entries($resolved), [], $propertyEntries);

        // The texts inside structured properties (an option's label) go into the property's items
        $this->fillStructureTexts($sections, $resolved);

        return $sections;
    }

    /**
     * @param array<int, array<string, mixed>> $sections nested sections (changed in place, children included)
     * @param array<int, array<string, string>> $resolved section id => key => content
     */
    private function fillStructureTexts(array &$sections, array $resolved): void
    {
        foreach ($sections as &$section) {
            $sectionId = is_numeric($section['id'] ?? null) ? (int) $section['id'] : 0;
            if (isset($resolved[$sectionId])) {
                $this->structures->fill($section, $resolved[$sectionId]);
            }
            if (isset($section['children']) && is_array($section['children'])) {
                /** @var array<int, array<string, mixed>> $children */
                $children = $section['children'];
                $this->fillStructureTexts($children, $resolved);
                $section['children'] = $children;
            }
        }
        unset($section);
    }

    /**
     * The title and description of pages from their live fields, along the translation chain.
     *
     * @param list<int> $pageIds
     * @param list<int> $chain Language ids to read, in order ({@see TranslationResolver::chain()})
     * @return array<int, array<string, string>> page id => field name => text; every page has an entry
     */
    public function draftPageTitles(array $pageIds, array $chain): array
    {
        $resolved = $this->texts->resolved(TextStore::OWNER_PAGE, $pageIds, $chain, self::SEO_FIELDS);

        $titles = [];
        foreach ($pageIds as $pageId) {
            $titles[$pageId] = $resolved[$pageId] ?? [];
        }

        return $titles;
    }

    /**
     * The properties of sections, `section id => field name => {content}`. The five settings of a section
     * ({@see SectionSettings}) are not among them: they are flat on the section rows.
     *
     * @param list<int> $sectionIds
     * @return array<int, array<string, array{content: string}>>
     */
    public function sectionProperties(array $sectionIds): array
    {
        $entries = [];
        foreach ($this->properties->ofSections($sectionIds) as $sectionId => $byName) {
            foreach ($byName as $name => $content) {
                if (!SectionSettings::isSetting($name)) {
                    $entries[$sectionId][$name] = ['content' => $content];
                }
            }
        }

        return $entries;
    }

    /**
     * Wraps resolved texts as the `{content}` entries the section tree carries. A key with a dot is the text of an item
     * inside a structured property (`options.A`, see {@see StructureTexts}), not a field: the
     * structure fills it into the property's items, it is not an entry of the section.
     *
     * @param array<int, array<string, string>> $resolved owner id => key => content
     * @return array<int, array<string, array{content: string}>>
     */
    private function entries(array $resolved): array
    {
        $entries = [];
        foreach ($resolved as $ownerId => $byKey) {
            foreach ($byKey as $key => $content) {
                if (!str_contains($key, '.')) {
                    $entries[$ownerId][$key] = ['content' => $content];
                }
            }
        }

        return $entries;
    }

    private static function isOn(?string $value): bool
    {
        return $value === '1' || $value === 'true';
    }

    private static function lengthOrNull(?string $value): ?string
    {
        return ($value === null || $value === '') ? null : $value;
    }
}

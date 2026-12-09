<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Entity\Language;
use App\Repository\PagesFieldsTranslationRepository;
use App\Repository\SectionsFieldsTranslationRepository;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\PageSectionsReader;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;

/**
 * Reads the texts and properties of a page for the page payload, along the translation chain (requested
 * language, then the effective default): the page's own fields (title, description, the modal properties), the
 * texts of a published version and the translated section tree of the draft.
 *
 * Of the classes that build the page payload this is the only one that uses the two field translation
 * repositories (`pages_fields_translation`, `sections_fields_translation`), so it is the class the text store
 * replaces when those tables go away. It is not the only reader of the tables: `OptionLabelHydrator` (the labels of
 * enum options, with its own query) and several services outside the page payload read them for their own jobs.
 */
class PageTextReader extends BaseService
{
    /**
     * Page behaviour property field (display=0) projected onto the single-page
     * content response so the web renderer can open the page inside a modal.
     * Seeded by Version20260710093044; consumed by `@selfhelp/shared`
     * `IPageContent.open_in_modal` and the frontend `DynamicPageClient`.
     */
    private const OPEN_IN_MODAL_FIELD = 'open_in_modal';

    /**
     * Modal-size page property fields (display=0) projected next to
     * `open_in_modal` on the single-page content response. Free-text CSS
     * lengths or `auto`; empty means "use the frontend default (80%)". Seeded by
     * Version20260710093044; consumed by `@selfhelp/shared`
     * `IPageContent.modal_width|modal_height` and `DynamicPageClient`.
     *
     * @var list<string>
     */
    private const MODAL_SIZE_FIELDS = ['modal_width', 'modal_height'];

    public function __construct(
        private readonly PagesFieldsTranslationRepository $pagesFieldsTranslationRepository,
        private readonly SectionsFieldsTranslationRepository $translationRepository,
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
     * the section already holds at the top level: the properties (language-independent row), the
     * style default, and, in a version published before the chain moved to render time, the default
     * language's text that was baked in then.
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
                // values but doesn't remove other fields.
                foreach ($entriesByField as $fieldName => $entriesByLanguage) {
                    $picked = TranslationResolver::pickEntryAlong($entriesByLanguage, $chain);
                    if ($picked !== null) {
                        $section[$fieldName] = $picked;
                    }
                }

                // Remove the translations array after extraction
                unset($section['translations']);
            }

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
     * Resolve the `open_in_modal` page behaviour property (display=0, stored
     * under the property language in `pages_fields_translation`). Returns true
     * only when the authored value is the boolean-like string `1`/`true`.
     */
    public function resolveOpenInModal(int $pageId): bool
    {
        $properties = $this->pagesFieldsTranslationRepository->fetchPropertyFieldsForPages(
            [$pageId],
            [self::OPEN_IN_MODAL_FIELD]
        );

        $value = $properties[$pageId][self::OPEN_IN_MODAL_FIELD] ?? null;

        return $value === '1' || $value === 'true';
    }

    /**
     * Resolve the optional `modal_width` / `modal_height` page properties
     * (display=0, stored under the property language in
     * `pages_fields_translation`). Returns a `{modal_width, modal_height}` map
     * with the authored CSS length / `auto`, or `null` per field when unset so
     * the frontend applies its default (80%). Only meaningful together with
     * `open_in_modal`.
     *
     * @return array{modal_width: ?string, modal_height: ?string}
     */
    public function resolveModalSize(int $pageId): array
    {
        $properties = $this->pagesFieldsTranslationRepository->fetchPropertyFieldsForPages(
            [$pageId],
            self::MODAL_SIZE_FIELDS
        );

        $resolved = ['modal_width' => null, 'modal_height' => null];
        foreach (self::MODAL_SIZE_FIELDS as $field) {
            $value = $properties[$pageId][$field] ?? null;
            $resolved[$field] = ($value === null || $value === '') ? null : $this->asStringOrNull($value);
        }

        return $resolved;
    }

    /**
     * Resolve translated `title` + `description` (both display=1 page fields)
     * for a single page along the translation chain (requested language, then
     * the effective default language). Used by the single-page endpoints
     * so the frontend can build <title> / <meta description> without a second
     * lookup against the nav list.
     *
     * @param list<int> $chain {@see TranslationResolver::chain()}
     * @return array{title: ?string, description: ?string}
     */
    public function resolvePageSeoFields(int $pageId, array $chain): array
    {
        $translations = $this->pagesFieldsTranslationRepository->fetchTitleTranslationsWithFallback(
            [$pageId],
            $chain
        );

        $entry = $translations[$pageId] ?? [];
        return [
            'title'       => isset($entry['title']) ? $this->asStringOrNull($entry['title']) : null,
            'description' => isset($entry['description']) ? $this->asStringOrNull($entry['description']) : null,
        ];
    }

    /**
     * Page settings as published: read from the version's `page.fields`
     * (name => [language id => content]) with the same rules as the live
     * readers. Title and description follow the translation chain (requested
     * language, then the effective default language), ignoring empty rich-text
     * wrappers; properties take the first non-empty value by language id.
     *
     * @param array<array-key, mixed> $fields
     * @param list<int> $chain {@see TranslationResolver::chain()}
     * @return array{title: ?string, description: ?string, open_in_modal: bool, modal_width: ?string, modal_height: ?string}
     */
    public function publishedPageSettings(array $fields, array $chain): array
    {
        $translated = function (string $name) use ($fields, $chain): ?string {
            $byLanguage = [];
            if (is_array($fields[$name] ?? null)) {
                foreach ($fields[$name] as $languageId => $content) {
                    $byLanguage[(int) $languageId] = is_string($content) ? $content : null;
                }
            }

            return TranslationResolver::pickAlong($byLanguage, $chain);
        };
        $property = function (string $name) use ($fields): ?string {
            $byLanguage = is_array($fields[$name] ?? null) ? $fields[$name] : [];
            ksort($byLanguage);
            foreach ($byLanguage as $content) {
                if (is_string($content) && $content !== '') {
                    return $content;
                }
            }
            return null;
        };

        $openInModal = $property(self::OPEN_IN_MODAL_FIELD);

        return [
            'title' => $translated('title'),
            'description' => $translated('description'),
            'open_in_modal' => $openInModal === '1' || $openInModal === 'true',
            'modal_width' => $property('modal_width'),
            'modal_height' => $property('modal_height'),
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

        // Fetch all translations for these sections along the translation chain
        // (requested language, then the effective default language)
        $translations = $this->translationRepository->fetchTranslationsForSectionsWithFallback(
            $sectionIds,
            $this->translationResolver->chain($languageId)
        );

        // Fetch property translations (language ID 1) for fields of type 1
        $propertyTranslations = $this->translationRepository->fetchTranslationsForSections(
            $sectionIds,
            Language::INDEPENDENT_ID
        );

        // Apply translations to the sections recursively
        // Note: the chain is applied by fetchTranslationsForSectionsWithFallback
        $this->sectionUtilityService->applySectionTranslations($sections, $translations, [], $propertyTranslations);

        return $sections;
    }

    /**
     * The title and description of pages from their live fields, along the translation chain.
     *
     * @param list<int> $pageIds
     * @param list<int> $chain Language ids to read, in order ({@see TranslationResolver::chain()})
     * @return array<int|string, array<string, mixed>> page id => field name => content
     */
    public function draftPageTitles(array $pageIds, array $chain): array
    {
        return $this->pagesFieldsTranslationRepository->fetchTitleTranslationsWithFallback($pageIds, $chain);
    }

    /**
     * The properties (language-independent row) of sections, `section id => field name => {content}`.
     *
     * @param list<int> $sectionIds
     * @return array<int|string, array<string, array{content: mixed}>>
     */
    public function sectionProperties(array $sectionIds): array
    {
        return $this->translationRepository->fetchTranslationsForSections($sectionIds, Language::INDEPENDENT_ID);
    }
}

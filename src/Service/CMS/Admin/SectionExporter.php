<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Repository\LanguageRepository;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\FormList\EntryTablePortability;
use App\Service\CMS\FormList\FormListPortability;
use App\Service\CMS\PageSectionsReader;
use App\Service\Core\BaseService;
use App\Service\Core\UserContextAwareService;
use App\Service\Text\PropertyStore;
use App\Service\Text\TextStore;

/**
 * Exports a page's or one section's tree as portable JSON: the nodes of a `selfhelp/section-bundle` or of the pages
 * of a `selfhelp/page-bundle` (the envelope is {@see BundleEnvelope}).
 *
 * A node is `{ section_name, style_name, properties?, texts?, children? }`:
 *  - `properties`: field name => value, the section's properties (the five section settings among them);
 *  - `texts`: text key => locale => text, the section's texts in every language it has one;
 *  - a property that equals the style's default is left out (the import reads an absent property as the default), and
 *    so is every empty member; a text is written as stored, also when it equals the style's default, because the
 *    default is no text (rule 2.8: the language chain ends in the default language, not in the style's default).
 */
class SectionExporter extends BaseService
{
    public function __construct(
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly PageSectionsReader $pageSections,
        private readonly SectionRelationshipService $sectionRelationshipService,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly StyleSchemaService $styleSchemaService,
        private readonly FormListPortability $listPortability,
        private readonly EntryTablePortability $entryTablePortability,
        private readonly TextStore $texts,
        private readonly PropertyStore $properties,
        private readonly LanguageRepository $languages,
    ) {
    }

    /**
     * Export all sections of a given page (including all nested sections) as JSON.
     *
     * @param int $pageId The ID of the page to export sections from
     * @return array<int, array<string, mixed>> JSON-serializable nodes of the page's sections
     * @throws ServiceException If page not found or access denied
     */
    public function exportPageSections(int $pageId): array
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'select');

        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        $flatSections = $this->pageSections->hierarchicalByPageId((int) $page->getId());
        if ($flatSections === []) {
            return [];
        }

        return $this->portable($this->sectionUtilityService->buildNestedSections($flatSections, false));
    }

    /**
     * Export a selected section (and all of its nested children) as JSON.
     *
     * @param int $pageId The ID of the page containing the section
     * @param int $sectionId The ID of the section to export
     * @return array<int, array<string, mixed>> JSON-serializable nodes: the section and its children
     * @throws ServiceException If section not found or access denied
     */
    public function exportSection(int $pageId, int $sectionId): array
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'select');
        $this->sectionRelationshipService->checkSectionInPage($pageId, $sectionId);

        if (!$this->sectionRepository->find($sectionId)) {
            $this->throwNotFound('Section not found');
        }
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        $flatSections = $this->pageSections->hierarchicalByPageId((int) $page->getId());
        $hierarchicalSections = $this->sectionUtilityService->buildNestedSections($flatSections, false);

        $targetSection = $this->findSectionInHierarchy($hierarchicalSections, $sectionId);
        if (!$targetSection) {
            $this->throwNotFound('Section not found in page hierarchy');
        }

        return $this->portable([$targetSection]);
    }

    /**
     * Find a section in hierarchical structure recursively.
     *
     * @param list<array<string, mixed>> $sections Hierarchical sections array
     * @param int $sectionId The section ID to find
     * @return array<string, mixed>|null The found section with its children, or null if not found
     */
    private function findSectionInHierarchy(array $sections, int $sectionId): ?array
    {
        foreach ($sections as $section) {
            if (($section['id'] ?? null) == $sectionId) {
                return $section;
            }

            if (isset($section['children']) && is_array($section['children']) && $section['children'] !== []) {
                /** @var list<array<string, mixed>> $children */
                $children = $section['children'];
                $found = $this->findSectionInHierarchy($children, $sectionId);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * The portable nodes of a nested section tree: the stores are read once for every section of the tree.
     *
     * @param list<array<string, mixed>> $sections nested sections as {@see SectionUtilityService::buildNestedSections()} builds them
     * @return array<int, array<string, mixed>>
     */
    private function portable(array $sections): array
    {
        $ids = $this->sectionUtilityService->extractSectionIds($sections);
        $locales = [];
        foreach ($this->languages->findLiveLanguages() as $language) {
            $locales[(int) $language->getId()] = (string) $language->getLocale();
        }

        return $this->nodes(
            $sections,
            $this->texts->all(TextStore::OWNER_SECTION, $ids),
            $this->properties->ofSections($ids),
            $locales,
            $this->styleSchemaService->getDefaultValuesByStyleName(),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param array<int, array<string, array<int, string>>> $textsById section id => key => language id => content
     * @param array<int, array<string, string>> $propertiesById section id => field name => content
     * @param array<int, string> $locales language id => locale
     * @param array<string, array<string, string|null>> $defaultsByStyle style name => field name => default value
     * @return array<int, array<string, mixed>>
     */
    private function nodes(array $sections, array $textsById, array $propertiesById, array $locales, array $defaultsByStyle): array
    {
        $nodes = [];
        foreach ($sections as $section) {
            $sectionId = $this->asInt($section['id'] ?? 0);
            if ($sectionId <= 0) {
                continue;
            }
            $styleName = $this->asStringOrNull($section['style_name'] ?? null);
            $styleDefaults = $styleName !== null ? ($defaultsByStyle[$styleName] ?? []) : [];

            $node = [
                'section_name' => $section['section_name'] ?? '',
                'style_name' => $styleName,
            ];

            $properties = [];
            foreach ($propertiesById[$sectionId] ?? [] as $name => $content) {
                if (!$this->isSameAsDefault($content, $styleDefaults[$name] ?? null)) {
                    $properties[$name] = $content;
                }
            }
            // A text is exported as it is stored, also when it equals the default of the style: the default is no text, and
            // a reader of that language would fall back to the default language instead of the default of the style
            // (rule 2.8). Only a text a reader treats as missing is left out.
            $texts = [];
            foreach ($textsById[$sectionId] ?? [] as $key => $byLanguage) {
                foreach ($byLanguage as $languageId => $content) {
                    $locale = $locales[$languageId] ?? null;
                    if ($locale !== null && !TextStore::isMissing($content)) {
                        $texts[$key][$locale] = $content;
                    }
                }
            }

            // A list names its columns by form input keys, which differ on every install: the export carries the
            // input names instead, in the columns and in the keys of the column texts
            if ($styleName !== null && in_array($styleName, StyleNames::LIST_STYLE_NAMES, true)) {
                $properties = $this->listPortability->toPortableProperties($sectionId, $properties);
                $texts = $this->listPortability->toPortableTexts($sectionId, $texts);
            }
            // An entry table names its columns the same way, in its `fields_map` and in the keys of its header texts
            if ($styleName === StyleNames::STYLE_ENTRY_TABLE) {
                $texts = $this->entryTablePortability->toPortableTexts($properties, $texts);
                $properties = $this->entryTablePortability->toPortableProperties($properties);
            }

            ksort($properties);
            ksort($texts);
            foreach ($texts as &$byLocale) {
                ksort($byLocale);
            }
            unset($byLocale);

            if ($properties !== []) {
                $node['properties'] = array_map(BundlePropertyValue::toWire(...), $properties);
            }
            if ($texts !== []) {
                $node['texts'] = $texts;
            }

            if (isset($section['children']) && is_array($section['children']) && $section['children'] !== []) {
                /** @var array<int, array<string, mixed>> $children */
                $children = $section['children'];
                $childNodes = $this->nodes($children, $textsById, $propertiesById, $locales, $defaultsByStyle);
                if ($childNodes !== []) {
                    $node['children'] = $childNodes;
                }
            }

            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * Strict-as-possible "same as DB default" comparison with tolerance for common storage quirks:
     *  - null <-> "" <-> default_value unset
     *  - booleans stored as "0" / "1"
     *  - numbers stored as strings
     */
    private function isSameAsDefault(?string $content, ?string $default): bool
    {
        $normalize = static function (?string $v): string {
            if ($v === null) {
                return '';
            }

            return trim($v);
        };

        return $normalize($content) === $normalize($default);
    }
}

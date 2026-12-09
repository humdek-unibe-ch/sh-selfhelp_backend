<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Language;
use App\Service\Core\BaseService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads what a bundle array carries, without judging it: its pages and section lists, the section and style
 * names, the route params its sections use, the value of a property field in the shapes a bundle stores it, and
 * the installed locales a bundle's locale codes are matched against.
 */
class PageBundleReader extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StyleSchemaService $styleSchemaService,
    ) {
    }

    /**
     * @return array<string, int> locale -> language id
     */
    public function buildLocaleMap(): array
    {
        /** @var list<Language> $languages */
        $languages = $this->entityManager->getRepository(Language::class)->findAll();
        $map = [];
        foreach ($languages as $language) {
            $locale = $language->getLocale();
            $id = $language->getId();
            if ($locale !== null && $id !== null) {
                $map[$locale] = (int) $id;
            }
        }

        return $map;
    }

    /**
     * Normalize an exported sections payload into the list-of-arrays shape
     * {@see SectionExportImportService::importSectionsToPage()} expects.
     *
     * @return array<int, array<string, mixed>>
     */
    public function asSectionList(mixed $sections): array
    {
        if (!is_array($sections)) {
            return [];
        }

        $result = [];
        foreach ($sections as $section) {
            if (is_array($section)) {
                /** @var array<string, mixed> $assoc */
                $assoc = [];
                foreach ($section as $key => $value) {
                    $assoc[(string) $key] = $value;
                }
                $result[] = $assoc;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $bundle
     * @return list<array<string, mixed>>
     */
    public function bundlePages(array $bundle): array
    {
        if (!is_array($bundle['pages'] ?? null)) {
            return [];
        }

        $pages = [];
        foreach ($bundle['pages'] as $page) {
            if (is_array($page)) {
                /** @var array<string, mixed> $assoc */
                $assoc = [];
                foreach ($page as $key => $value) {
                    $assoc[(string) $key] = $value;
                }
                $pages[] = $assoc;
            }
        }

        return $pages;
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, true> $names
     * @param-out array<string, true> $names
     */
    public function collectStyleNames(array $sections, array &$names): void
    {
        foreach ($sections as $section) {
            $styleName = $section['style_name'] ?? null;
            if (is_string($styleName) && $styleName !== '') {
                $names[$styleName] = true;
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectStyleNames($this->asSectionList($section['children']), $names);
            }
        }
    }

    /**
     * Collect every section name carried by the bundle (recursively), used to
     * validate owner references resolve before the importer runs.
     *
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, true> $names
     * @param-out array<string, true> $names
     */
    public function collectBundleSectionNames(array $sections, array &$names): void
    {
        foreach ($sections as $section) {
            $name = $this->asString($section['section_name'] ?? '');
            if ($name !== '') {
                $names[$name] = true;
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectBundleSectionNames($this->asSectionList($section['children']), $names);
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, true> $params
     * @param-out array<string, true> $params
     */
    public function collectRouteParamUsage(array $sections, array &$params): void
    {
        foreach ($sections as $section) {
            $encoded = json_encode($section);
            if (is_string($encoded)) {
                if (preg_match_all('/\{\{\s*route\.([A-Za-z0-9_]+)\s*\}\}/', $encoded, $matches)) {
                    foreach ($matches[1] as $param) {
                        $params[$param] = true;
                    }
                }
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectRouteParamUsage($this->asSectionList($section['children']), $params);
            }
        }
    }

    /**
     * @return list<string>
     */
    public function extractPlaceholders(string $pattern): array
    {
        if (preg_match_all('/\{([^}]+)\}/', $pattern, $matches)) {
            return array_values(array_unique($matches[1]));
        }

        return [];
    }

    /**
     * Read a non-translatable property from a bundle section as the import will
     * store it: a field the bundle does not carry takes the style default.
     *
     * The export leaves out every field whose value equals the style default, so
     * "not in the bundle" means "the default", not "empty". A field that is in
     * the bundle keeps its own value, empty included.
     *
     * @param array<string, mixed> $section
     */
    public function readBundlePropertyFieldOrDefault(array $section, string $styleName, string $fieldName): string
    {
        $fields = is_array($section['fields'] ?? null) ? $section['fields'] : [];
        if (array_key_exists($fieldName, $fields)) {
            return $this->readBundlePropertyField($section, $fieldName);
        }

        return $this->styleSchemaService->getDefaultValuesByStyleName()[$styleName][$fieldName] ?? '';
    }

    /**
     * Read a non-translatable property from a bundle section.
     *
     * Gallery / AI templates use the compact map shape
     * `{ "all": { "content": "..." } }`. Round-tripped exports may use a list of
     * `{ "language_id": 1, "content": "..." }` (or `language_code: "all"`).
     *
     * @param array<string, mixed> $section
     */
    private function readBundlePropertyField(array $section, string $fieldName): string
    {
        $fields = is_array($section['fields'] ?? null) ? $section['fields'] : [];
        $entries = is_array($fields[$fieldName] ?? null) ? $fields[$fieldName] : [];

        // Compact gallery format: { "all": { "content": "..." } }
        if (isset($entries['all']) && is_array($entries['all'])) {
            $content = $this->asString($entries['all']['content'] ?? '');
            if (trim($content) !== '') {
                return $content;
            }
        }

        foreach ($entries as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if ($this->asInt($entry['language_id'] ?? null) === Language::INDEPENDENT_ID) {
                return $this->asString($entry['content'] ?? '');
            }
            $languageCode = $this->asString($entry['language_code'] ?? '');
            if ($key === 'all' || $languageCode === 'all') {
                $content = $this->asString($entry['content'] ?? '');
                if (trim($content) !== '') {
                    return $content;
                }
            }
        }

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $content = $this->asString($entry['content'] ?? '');
            if (trim($content) !== '') {
                return $content;
            }
        }

        return '';
    }
}

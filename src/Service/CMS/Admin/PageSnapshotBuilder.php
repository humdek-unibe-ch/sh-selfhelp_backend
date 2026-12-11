<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Plugin\Resource\ResourceFieldMap;
use App\Repository\PageRepository;
use App\Service\CMS\Common\SectionSettings;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Effective\EffectivePage;
use App\Service\CMS\PageSectionsReader;
use App\Service\Core\BaseService;
use App\Service\Revision\RevisionJournal;
use App\Service\Sync\PageResourceScanner;
use App\Service\Text\PropertyStore;
use App\Service\Text\TextStore;
use App\Service\Versioning\VersionRef;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds the snapshot of a page as its draft is now: what a page version holds and what `pages.published_json`
 * copies when the version is published.
 *
 * The snapshot is the RAW page structure with ALL languages, conditions and `data_config`; dynamic elements
 * (retrieved data, condition debug) are never saved, they are re-run when the published version is served. Every
 * page field is in it (the texts of the page under `page.fields` as name => [language id => content], its properties
 * under `page.properties`), so a change of any page field waits for Publish; a section node carries its properties
 * (flat, with the style defaults, as the page is drawn; the stored ones alone under `properties`) and, under
 * `translations`, every text of every language, the texts inside structured properties included. Beside
 * the page it carries what the page was bound to at that moment (contract C15 and F285):
 *  - `bound_items`: for every section field a plugin lists in `resourceFields`, the item and its current version
 *    (`{section_id, field, ref: "res:<type>:<id>@v<n>"}`; `ref` is null for an item that has no version yet);
 *  - `bound_assets`: for every asset the page's content points at, its current version
 *    (`{uuid, ref: "asset:<id>@v<n>"}`), so the page version alone says which bytes it showed. An asset the journal
 *    has not seen yet gets its first version here ({@see AssetVersionService::currentRef()}), written whole from what
 *    it is now, inside the publish transaction.
 * Both are read from the journal at publish only, never when the page is served (rule 5.6b).
 */
class PageSnapshotBuilder extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly PageSectionsReader $pageSections,
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly TextStore $texts,
        private readonly PropertyStore $properties,
        private readonly ResourceFieldMap $resourceFields,
        private readonly RevisionJournal $journal,
        private readonly AssetVersionService $assetVersions,
    ) {
    }

    /**
     * The snapshot of the page's draft, including what it is bound to.
     *
     * @return array{page: array<string, mixed>, bound_items: list<array<string, mixed>>, bound_assets: list<array<string, mixed>>}
     * @throws \App\Exception\ServiceException 404 when the page does not exist or is marked deleted
     */
    public function build(int $pageId): array
    {
        $snapshot = $this->buildPage($pageId);
        $sections = is_array($snapshot['page']['sections'] ?? null) ? array_values($snapshot['page']['sections']) : [];
        /** @var list<array<string, mixed>> $sections */

        return $snapshot + [
            'bound_items' => $this->boundItems($pageId, $sections),
            'bound_assets' => $this->boundAssets($snapshot),
        ];
    }

    /**
     * The page part of the snapshot only (what the draft/publish comparison hashes): no journal reads.
     *
     * @return array{page: array<string, mixed>}
     * @throws \App\Exception\ServiceException 404 when the page does not exist or is marked deleted
     */
    public function buildPage(int $pageId): array
    {
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound("Page with ID {$pageId} not found");
        }

        // All sections of the page (flat structure from the database)
        $flatSections = $this->pageSections->hierarchicalByPageId($pageId);

        // The nested tree (without applying data); the five settings are already flat on its nodes
        $sections = $this->sectionUtilityService->buildNestedSections($flatSections, false);
        $sectionIds = $this->sectionUtilityService->extractSectionIds($sections);

        // The properties of the sections (the five settings stay flat on the node, they have no entry)
        $propertyEntries = [];
        $storedProperties = [];
        foreach ($this->properties->ofSections($sectionIds) as $sectionId => $byName) {
            ksort($byName);
            foreach ($byName as $name => $content) {
                if (!SectionSettings::isSetting($name)) {
                    $propertyEntries[$sectionId][$name] = ['content' => $content];
                    $storedProperties[$sectionId][$name] = $content;
                }
            }
        }

        // Property values and style defaults go on the section; every language's own text goes under
        // `translations`, and the stored properties alone (no style default) under `properties`. The default
        // language's text is NOT copied onto the section: the translation chain is applied when the version is
        // served, so a change of the default language needs no republish.
        $this->sectionUtilityService->applySectionTranslations($sections, [], [], $propertyEntries);
        $this->applyAllLanguageTranslations($sections, $this->fetchAllLanguageTranslations($sectionIds), $storedProperties);

        // The texts of the page by language, and its properties: every page field is part of the version
        $pageTexts = $this->texts->all(TextStore::OWNER_PAGE, [$pageId])[$pageId] ?? [];
        ksort($pageTexts);
        foreach ($pageTexts as &$byLanguage) {
            ksort($byLanguage);
        }
        unset($byLanguage);
        $pageProperties = $this->properties->ofPages([$pageId])[$pageId] ?? [];
        ksort($pageProperties);

        return [
            'page' => [
                'id' => $page->getId(),
                'keyword' => $page->getKeyword(),
                'url' => $page->getUrl(),
                'parent_page_id' => $page->getParentPage()?->getId(),
                'is_headless' => $page->isHeadless(),
                'fields' => $pageTexts,
                'properties' => $pageProperties,
                'sections' => $sections,
            ],
        ];
    }

    /**
     * The plugin items the page's sections are bound to, each with the version the item has now.
     *
     * @param list<array<string, mixed>> $sections the nested tree of the snapshot
     * @return list<array{section_id: int, field: string, ref: string|null}>
     */
    private function boundItems(int $pageId, array $sections): array
    {
        $map = $this->resourceFields->styles();
        if ($map === []) {
            return [];
        }

        $effective = EffectivePage::published($pageId, 0, $sections);
        $bound = [];
        foreach ($effective->rows() as $row) {
            $sectionId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            $style = is_string($row['style_name'] ?? null) ? $row['style_name'] : '';
            if ($sectionId <= 0 || !isset($map[$style])) {
                continue;
            }
            foreach ($map[$style] as $field => $type) {
                $itemId = PageResourceScanner::idOf($effective->fieldContent($sectionId, $field));
                if ($itemId <= 0) {
                    continue;
                }
                $version = $this->journal->currentVersion('res:' . $type, $itemId);
                $bound[$sectionId . '|' . $field] = [
                    'section_id' => $sectionId,
                    'field' => (string) $field,
                    'ref' => $version > 0 ? VersionRef::resource($type, $itemId, $version) : null,
                ];
            }
        }
        ksort($bound);

        return array_values($bound);
    }

    /**
     * The assets the page's content points at, each with the version the asset has now.
     *
     * @param array{page: array<string, mixed>} $snapshot
     * @return list<array{uuid: string, ref: string|null}>
     */
    private function boundAssets(array $snapshot): array
    {
        $uuids = [];
        $this->collectAssetUuids($snapshot['page']['sections'] ?? [], $uuids);
        if ($uuids === []) {
            return [];
        }

        $uuids = array_keys($uuids);
        sort($uuids);
        $assets = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, uuid FROM assets WHERE uuid IN (:uuids)',
            ['uuids' => $uuids],
            ['uuids' => \Doctrine\DBAL\ArrayParameterType::STRING],
        ) as $row) {
            $assets[$this->asString($row['uuid'])] = $this->asInt($row['id']);
        }

        $bound = [];
        foreach ($uuids as $uuid) {
            if (!isset($assets[$uuid])) {
                continue;
            }
            $bound[] = ['uuid' => $uuid, 'ref' => $this->assetVersions->currentRef($assets[$uuid])];
        }

        return $bound;
    }

    /**
     * @param mixed $value a part of the snapshot
     * @param array<string, true> $uuids
     */
    private function collectAssetUuids(mixed $value, array &$uuids): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->collectAssetUuids($item, $uuids);
            }

            return;
        }
        if (!is_string($value) || $value === '') {
            return;
        }
        if (preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $value, $matches) === 0) {
            return;
        }
        foreach ($matches[0] as $candidate) {
            // Only an uuid that names an asset counts; {@see boundAssets()} looks them up.
            $uuids[$candidate] = true;
        }
    }

    /**
     * Fetch translations for ALL languages for the given section ids.
     *
     * @param array<int, int> $sectionIds
     * @return array<int, array<int, array<string, array{content: mixed}>>> section id => language id => field name => content
     */
    private function fetchAllLanguageTranslations(array $sectionIds): array
    {
        if (empty($sectionIds)) {
            return [];
        }

        $translations = [];
        foreach ($this->texts->all(TextStore::OWNER_SECTION, array_values($sectionIds)) as $sectionId => $byKey) {
            foreach ($byKey as $key => $byLanguage) {
                foreach ($byLanguage as $languageId => $content) {
                    $translations[$sectionId][$languageId][$key] = ['content' => $content];
                }
            }
        }

        // Stable order (the snapshot is hashed and compared): languages by id, keys by name
        foreach ($translations as &$byLanguage) {
            ksort($byLanguage);
            foreach ($byLanguage as &$byKey) {
                ksort($byKey);
            }
            unset($byKey);
        }
        unset($byLanguage);

        return $translations;
    }

    /**
     * Put every language's translations and the stored properties on the sections, recursively.
     *
     * @param array<array-key, mixed> $sections passed by reference
     * @param array<int, mixed> $translations section id => language id => field name => content
     * @param array<int, array<string, string>> $properties section id => property name => stored value
     */
    private function applyAllLanguageTranslations(array &$sections, array $translations, array $properties): void
    {
        foreach ($sections as &$section) {
            if (!is_array($section)) {
                continue;
            }

            $sectionId = $this->asInt($section['id'] ?? 0);
            if (isset($translations[$sectionId])) {
                $section['translations'] = $translations[$sectionId];
            }
            if (isset($properties[$sectionId])) {
                $section['properties'] = $properties[$sectionId];
            }
            if (isset($section['children']) && is_array($section['children'])) {
                $this->applyAllLanguageTranslations($section['children'], $translations, $properties);
            }
        }
        unset($section);
    }
}

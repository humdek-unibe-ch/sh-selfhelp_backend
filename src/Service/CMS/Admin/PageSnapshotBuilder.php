<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Plugin\Resource\ResourceFieldMap;
use App\Repository\PageRepository;
use App\Repository\PagesFieldsTranslationRepository;
use App\Repository\SectionRepository;
use App\Repository\SectionsFieldsTranslationRepository;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Effective\EffectivePage;
use App\Service\Core\BaseService;
use App\Service\Revision\RevisionJournal;
use App\Service\Sync\PageResourceScanner;
use App\Service\Versioning\VersionRef;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds the snapshot of a page as its draft is now: what a page version holds and what `pages.published_json`
 * copies when the version is published.
 *
 * The snapshot is the RAW page structure with ALL languages, conditions and `data_config`; dynamic elements
 * (retrieved data, condition debug) are never saved, they are re-run when the published version is served. Beside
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
    /**
     * Page settings (pages_fields_translation) that are versioned with the sections: stored under `page.fields` as
     * name => [language id => content] and served from the published version, so editing them waits for Publish. A
     * version without `page.fields` has no settings: it serves none and reports the draft as changed until the next
     * Publish.
     */
    public const VERSIONED_PAGE_FIELDS = ['title', 'description', 'open_in_modal', 'modal_width', 'modal_height'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly SectionRepository $sectionRepository,
        private readonly SectionsFieldsTranslationRepository $translationRepository,
        private readonly SectionUtilityService $sectionUtilityService,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly PagesFieldsTranslationRepository $pagesFieldsTranslationRepository,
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
        $flatSections = $this->sectionRepository->fetchSectionsHierarchicalByPageId($pageId);

        // The nested tree (without applying data), language 1 for property translations
        $sections = $this->sectionUtilityService->buildNestedSections($flatSections, false, 1);
        $sectionIds = $this->sectionUtilityService->extractSectionIds($sections);

        // Default language for fallback translations
        $defaultLanguageId = null;
        try {
            $defaultLanguageId = $this->cmsPreferenceService->getDefaultLanguageId();
        } catch (\Exception $e) {
            // Without a default language the fallback is simply not applied.
        }

        $propertyTranslations = $this->translationRepository->fetchTranslationsForSections($sectionIds, 1);
        $defaultTranslations = [];
        if ($defaultLanguageId) {
            $defaultTranslations = $this->translationRepository->fetchTranslationsForSections($sectionIds, $defaultLanguageId);
        }

        // Property translations and default values first, then every language's translations
        $this->sectionUtilityService->applySectionTranslations($sections, [], $defaultTranslations, $propertyTranslations);
        $this->applyAllLanguageTranslations($sections, $this->fetchAllLanguageTranslations($sectionIds));

        return [
            'page' => [
                'id' => $page->getId(),
                'keyword' => $page->getKeyword(),
                'url' => $page->getUrl(),
                'parent_page_id' => $page->getParentPage()?->getId(),
                'is_headless' => $page->isHeadless(),
                'fields' => $this->pagesFieldsTranslationRepository->fetchFieldsByLanguageForPage($pageId, self::VERSIONED_PAGE_FIELDS),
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
     * @return array<int, array<int, array<string, array{content: mixed, meta: mixed}>>> section id => language id => field name => content
     */
    private function fetchAllLanguageTranslations(array $sectionIds): array
    {
        if (empty($sectionIds)) {
            return [];
        }

        $qb = $this->translationRepository->createQueryBuilder('sft')
            ->select('s.id AS section_id, f.id AS field_id, f.name AS field_name, l.id AS language_id, l.locale AS locale, sft.content, sft.meta')
            ->leftJoin('sft.section', 's')
            ->leftJoin('sft.field', 'f')
            ->leftJoin('sft.language', 'l')
            ->where('s.id IN (:sectionIds)')
            ->setParameter('sectionIds', $sectionIds);

        /** @var list<array<string, mixed>> $results */
        $results = $qb->getQuery()->getResult();

        $translations = [];
        foreach ($results as $result) {
            $sectionId = $this->asInt($result['section_id'] ?? 0);
            $languageId = $this->asInt($result['language_id'] ?? 0);
            $fieldName = $this->asString($result['field_name'] ?? '');

            $translations[$sectionId][$languageId][$fieldName] = [
                'content' => $result['content'] ?? null,
                'meta' => $result['meta'] ?? null,
            ];
        }

        return $translations;
    }

    /**
     * Put every language's translations on the sections, recursively.
     *
     * @param array<array-key, mixed> $sections passed by reference
     * @param array<int, mixed> $translations section id => language id => field name => content
     */
    private function applyAllLanguageTranslations(array &$sections, array $translations): void
    {
        foreach ($sections as &$section) {
            if (!is_array($section)) {
                continue;
            }

            $sectionId = $this->asInt($section['id'] ?? 0);
            if (isset($translations[$sectionId])) {
                $section['translations'] = $translations[$sectionId];
            }
            if (isset($section['children']) && is_array($section['children'])) {
                $this->applyAllLanguageTranslations($section['children'], $translations);
            }
        }
        unset($section);
    }
}

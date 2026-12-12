<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS;

use App\Repository\SectionRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Common\SectionSettings;
use App\Service\Text\PropertyStore;

/**
 * Reads the section tree of a page as flat rows (the rows of
 * {@see SectionRepository::fetchSectionsHierarchicalByPageId()} plus the
 * five settings of each section, see {@see SectionSettings}), from the cache when it can.
 *
 * The repository only queries (rule 1.4b: a repository calls no service); this is the one place that keeps the
 * rows in the sections category under the page scope, so a page change (`invalidateEntityScope(page, id)`)
 * clears them and every service that reads the tree sees the same rows. A write of a section's property clears the
 * scope of every page that holds the section, the same as any other section change.
 */
class PageSectionsReader
{
    public function __construct(
        private readonly SectionRepository $sections,
        private readonly CacheService $cache,
        private readonly PropertyStore $properties,
    ) {
    }

    /**
     * The sections of the page (every depth) as flat rows, children after their parents.
     *
     * @return list<array<string, mixed>>
     */
    public function hierarchicalByPageId(int $pageId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
            ->getList(
                "page_sections_hierarchical_{$pageId}",
                fn () => $this->withSettings($this->sections->fetchSectionsHierarchicalByPageId($pageId))
            );

        return $rows;
    }

    /**
     * The rows with the five settings of every section (`condition`, `data_config`, `css`, `css_mobile`, `debug`),
     * flat, as the page payload carries them.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withSettings(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (is_numeric($row['id'] ?? null)) {
                $ids[] = (int) $row['id'];
            }
        }
        $properties = $this->properties->ofSections($ids, SectionSettings::NAMES);

        foreach ($rows as &$row) {
            $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            $row = array_merge($row, SectionSettings::flat($properties[$id] ?? []));
        }
        unset($row);

        return $rows;
    }
}

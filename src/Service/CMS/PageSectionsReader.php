<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS;

use App\Repository\SectionRepository;
use App\Service\Cache\Core\CacheService;

/**
 * Reads the section tree of a page as the flat rows of the `get_page_sections_hierarchical` procedure, from the
 * cache when it can.
 *
 * The repository only queries (rule 1.4b: a repository calls no service); this is the one place that keeps the
 * rows in the sections category under the page scope, so a page change (`invalidateEntityScope(page, id)`)
 * clears them and every service that reads the tree sees the same rows.
 */
class PageSectionsReader
{
    public function __construct(
        private readonly SectionRepository $sections,
        private readonly CacheService $cache,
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
                fn () => $this->sections->fetchSectionsHierarchicalByPageId($pageId)
            );

        return $rows;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\DataService;
use App\Service\CMS\Frontend\PageRenderCache;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The rows of a list are read after the page cache (rule 3.6b), so the cached page does not depend on the table of a
 * list: a saved record must not rebuild the page. The own record a form shows is part of the cached page, so its table is
 * a dependency.
 */
final class ListPageCacheScopeTest extends QaKernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function listStyles(): iterable
    {
        yield 'data-view' => ['data-view'];
        yield 'entry-form-list' => ['entry-form-list'];
    }

    #[DataProvider('listStyles')]
    public function testTheTableOfAListIsNoDependencyOfTheCachedPage(string $style): void
    {
        $pages = $this->pages();
        $page = $pages->createPage('qa_cache_' . str_replace('-', '_', $style), openAccess: false);
        $section = $pages->createSection('qa_cache_list', $style);
        $pages->linkSectionToPage($page, $section, 10);
        $pages->setSectionField($section, 'data_table', (string) $this->tableId('qa_cache_table'));

        self::assertSame([], $this->dependencies((int) $page->getId(), (int) $section->getId(), $style));
    }

    public function testTheOwnRecordOfAFormIsADependency(): void
    {
        $pages = $this->pages();
        $page = $pages->createPage('qa_cache_form', openAccess: false);
        $section = $pages->createSection('qa_cache_form_section', 'form-record');
        $pages->linkSectionToPage($page, $section, 10);
        $tableId = $this->tableId((string) $section->getId());

        self::assertSame(
            [$tableId => ['has_current_user_config' => true, 'has_global_config' => false]],
            $this->dependencies((int) $page->getId(), (int) $section->getId(), 'form-record'),
        );
    }

    /**
     * @return array<int, array{has_current_user_config: bool, has_global_config: bool}>
     */
    private function dependencies(int $pageId, int $sectionId, string $style): array
    {
        return $this->service(PageRenderCache::class)->extractDataTableDependencies([['id' => $sectionId, 'style_name' => $style]], $pageId);
    }

    private function tableId(string $name): int
    {
        $owner = $this->em->getRepository(User::class)->findOneBy(['email' => 'qa.user@tpfwb.test']);
        self::assertInstanceOf(User::class, $owner);
        [$table] = (new DataTableFactory($this->em, $this->service(DataService::class)))->createTableWithRow($name, (int) $owner->getId());

        return (int) $table->getId();
    }

    private function pages(): PageSectionFactory
    {
        return new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }
}

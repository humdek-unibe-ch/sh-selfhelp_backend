<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\NavigationMenuItem;
use App\Entity\Page;
use App\Repository\NavigationMenuItemRepository;
use App\Repository\PageRepository;
use App\Service\CMS\Admin\AdminNavigationService;
use App\Service\CMS\NavigationMenuService;
use App\Service\Core\LookupService;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class NavigationMenuCacheTest extends QaWebTestCase
{
    use InteractsWithCmsDefaultLanguage;

    private const KEYWORD = 'qa_nav_cache_bust';

    /** The real languages of the test CMS (id 1 is the language-independent row, never a language). */
    private const GERMAN = 2;
    private const ENGLISH = 3;

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();

        $admin = $this->loginAsQaAdmin();
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);
        $page = $pageRepo->findOneBy(['keyword' => self::KEYWORD]);
        if ($page instanceof Page) {
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $page->getId(), null, $admin);
        }

        parent::tearDown();
    }

    public function testMenuReorderUpdatesPublicNavigationPayload(): void
    {
        $admin = $this->loginAsQaAdmin();
        $itemId = $this->createHeaderPage($admin);

        /** @var NavigationMenuItemRepository $itemRepo */
        $itemRepo = self::getContainer()->get(NavigationMenuItemRepository::class);
        $item = $itemRepo->find($itemId);
        self::assertInstanceOf(NavigationMenuItem::class, $item);
        $originalPosition = $item->getPosition();

        $navigationMenuService = $this->navigation();
        $before = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, self::GERMAN);
        $beforePosition = $this->findItemPositionInHeader($before, $itemId);

        /** @var AdminNavigationService $adminNavigation */
        $adminNavigation = self::getContainer()->get(AdminNavigationService::class);
        $newPosition = $originalPosition + 50;
        $adminNavigation->reorderMenuItems(LookupService::NAVIGATION_MENU_KEY_WEB_HEADER, [
            ['item_id' => $itemId, 'position' => $newPosition, 'parent_item_id' => null],
        ]);

        $after = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, self::GERMAN);
        $afterPosition = $this->findItemPositionInHeader($after, $itemId);

        self::assertSame($originalPosition, $beforePosition);
        self::assertSame($newPosition, $afterPosition);
    }

    /**
     * P1-A7: the label of a page item is the page title along the translation chain (the visitor's language, then the
     * effective default language), and the effective default is part of the key of the cached payload, so a change of the
     * default is never answered with the labels cached for the old one. Only the preference cache is cleared here.
     */
    public function testAPageLabelFollowsTheEffectiveDefaultAndTheCacheKeyHoldsIt(): void
    {
        $admin = $this->loginAsQaAdmin();
        $itemId = $this->createHeaderPage($admin);
        $pageId = (int) $this->pageId();

        // The page has a title in German only.
        $connection = $this->entityManager()->getConnection();
        $titleField = $connection->fetchOne("SELECT id FROM fields WHERE name = 'title' AND display = 1");
        self::assertNotFalse($titleField);
        $connection->executeStatement(
            'INSERT INTO pages_fields_translation (id_pages, id_fields, id_languages, content) VALUES (:page, :field, :language, :content)',
            ['page' => $pageId, 'field' => $titleField, 'language' => self::GERMAN, 'content' => 'Qa Titel DE'],
        );

        $this->writeCmsDefaultLanguage(null);
        $this->navigation()->invalidateNavigationCaches();
        self::assertSame('Qa Titel DE', $this->headerLabel($itemId, self::ENGLISH), 'No English title: the default (German) title.');
        self::assertSame('Qa Titel DE', $this->headerLabel($itemId, self::ENGLISH), 'The same read again is served from the cache.');

        // English becomes the default: it has no title, and the German title is neither the visitor's nor the default's.
        $this->writeCmsDefaultLanguage(self::ENGLISH, keepResults: true);
        self::assertSame(self::KEYWORD, $this->headerLabel($itemId, self::ENGLISH), 'The labels cached for German as the default are not served.');
        self::assertSame('Qa Titel DE', $this->headerLabel($itemId, self::GERMAN));

        // And back: the first default is a new entry again.
        $this->writeCmsDefaultLanguage(null, keepResults: true);
        self::assertSame('Qa Titel DE', $this->headerLabel($itemId, self::ENGLISH));
    }

    // -- helpers ------------------------------------------------------------------------------------------------------

    /**
     * Creates the page of this test and puts it into the header menu.
     *
     * @return int the id of the menu item
     */
    private function createHeaderPage(string $admin): int
    {
        $created = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::KEYWORD,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . self::KEYWORD,
            'navigationAssignments' => [
                ['menuKey' => LookupService::NAVIGATION_MENU_KEY_WEB_HEADER],
            ],
        ], $admin);
        $pageData = $this->assertEnvelopeSuccess($created, Response::HTTP_CREATED);
        $pageId = $pageData['id'] ?? null;
        self::assertIsInt($pageId);

        /** @var NavigationMenuItemRepository $itemRepo */
        $itemRepo = self::getContainer()->get(NavigationMenuItemRepository::class);
        $menuItems = $itemRepo->findBy(['page' => $pageId]);
        self::assertNotEmpty($menuItems);
        $item = $menuItems[0];
        self::assertInstanceOf(NavigationMenuItem::class, $item);
        $itemId = $item->getId();
        self::assertIsInt($itemId);

        return $itemId;
    }

    private function pageId(): int
    {
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);
        $page = $pageRepo->findOneBy(['keyword' => self::KEYWORD]);
        self::assertInstanceOf(Page::class, $page);

        return (int) $page->getId();
    }

    private function navigation(): NavigationMenuService
    {
        $service = self::getContainer()->get(NavigationMenuService::class);
        self::assertInstanceOf(NavigationMenuService::class, $service);

        return $service;
    }

    private function entityManager(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    /**
     * The label the public payload gives a header item in a language; null when the item is not in the payload.
     */
    private function headerLabel(int $itemId, int $languageId): ?string
    {
        $payload = $this->navigation()->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, $languageId);
        $label = $this->findHeaderItem($payload, $itemId)['label'] ?? null;

        return is_string($label) ? $label : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function findItemPositionInHeader(array $payload, int $itemId): ?int
    {
        $position = $this->findHeaderItem($payload, $itemId)['position'] ?? null;

        return is_int($position) ? $position : (is_numeric($position) ? (int) $position : null);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<mixed>|null
     */
    private function findHeaderItem(array $payload, int $itemId): ?array
    {
        $menus = $payload['menus'] ?? null;
        if (!is_array($menus)) {
            return null;
        }
        $header = $menus[LookupService::NAVIGATION_MENU_KEY_WEB_HEADER] ?? null;
        if (!is_array($header)) {
            return null;
        }
        $items = $header['items'] ?? null;
        if (!is_array($items)) {
            return null;
        }

        return $this->findItemInTree($items, $itemId);
    }

    /**
     * @param array<mixed> $items
     *
     * @return array<mixed>|null
     */
    private function findItemInTree(array $items, int $itemId): ?array
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['id'] ?? null) === $itemId) {
                return $item;
            }
            $children = $item['children'] ?? null;
            if (is_array($children) && $children !== []) {
                $nested = $this->findItemInTree($children, $itemId);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
    }
}

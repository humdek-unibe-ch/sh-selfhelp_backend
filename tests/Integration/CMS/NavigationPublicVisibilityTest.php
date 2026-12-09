<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Entity\Page;
use App\Entity\PageKind;
use App\Entity\PageType;
use App\Repository\PageRepository;
use App\Repository\PageTypeRepository;
use App\Service\CMS\NavigationMenuService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use Symfony\Component\HttpFoundation\Response;

/**
 * Covers public-navigable page types (kind not settings) and the
 * `public_visibility` verdict the admin navigation payload exposes so the
 * builder can explain why an item never shows up in the public menu.
 */
#[TestGroup('integration')]
final class NavigationPublicVisibilityTest extends QaWebTestCase
{
    private const PAGE_NORMAL = 'qa_nav_vis_core';
    private const PAGE_HEADLESS = 'qa_nav_vis_headless';
    private const PAGE_SETTINGS_TYPE = 'qa_nav_vis_settings';

    private const QA_PAGE_TYPE_NAME = 'qa_nav_vis_type';

    protected function tearDown(): void
    {
        $admin = $this->loginAsQaAdmin();
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $contentId = $em->getConnection()->fetchOne(
            'SELECT id FROM page_types WHERE name = :n',
            ['n' => PageType::CONTENT],
        );
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);
        foreach ([self::PAGE_NORMAL, self::PAGE_HEADLESS, self::PAGE_SETTINGS_TYPE] as $keyword) {
            $page = $pageRepo->findOneBy(['keyword' => $keyword]);
            if (!$page instanceof Page) {
                continue;
            }
            // Tests may have reassigned the page to a settings type (undeletable): put it back to content in SQL.
            if (is_numeric($contentId)) {
                $em->getConnection()->executeStatement(
                    'UPDATE pages SET id_page_types = :t WHERE id = :id',
                    ['t' => (int) $contentId, 'id' => (int) $page->getId()],
                );
                $em->clear();
            }
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $page->getId(), null, $admin);
        }

        $em->getConnection()->executeStatement(
            'DELETE FROM page_types WHERE name = :n',
            ['n' => self::QA_PAGE_TYPE_NAME],
        );

        parent::tearDown();
    }

    public function testPublicNavigableTypesCoverContentAndSystemNotSettings(): void
    {
        /** @var PageTypeRepository $pageTypeRepo */
        $pageTypeRepo = self::getContainer()->get(PageTypeRepository::class);
        $ids = $pageTypeRepo->findPublicNavigableIds();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        foreach ([PageType::CONTENT, PageType::SYSTEM] as $name) {
            $type = $em->getRepository(PageType::class)->findOneBy(['name' => $name]);
            self::assertInstanceOf(PageType::class, $type, sprintf('Page type "%s" must exist', $name));
            self::assertContains($type->getId(), $ids, sprintf('"%s" must be public-navigable', $name));
        }

        $settings = $em->getRepository(PageType::class)->findOneBy(['name' => 'mail_config']);
        self::assertInstanceOf(PageType::class, $settings);
        self::assertSame(PageKind::Settings, $settings->getKind());
        self::assertNotContains($settings->getId(), $ids, 'Settings type "mail_config" must not be public-navigable');
    }

    public function testPublicNavigableResolutionIsKindBasedNotIdBased(): void
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $qaType = new PageType();
        $qaType->setName(self::QA_PAGE_TYPE_NAME);
        $qaType->setKind(PageKind::Settings);
        $em->persist($qaType);
        $em->flush();

        $newId = $qaType->getId();
        self::assertIsInt($newId);

        /** @var PageTypeRepository $pageTypeRepo */
        $pageTypeRepo = self::getContainer()->get(PageTypeRepository::class);

        self::assertNotContains($newId, $pageTypeRepo->findPublicNavigableIds());

        $expected = array_merge(
            $pageTypeRepo->findIdsByKind(PageKind::Content),
            $pageTypeRepo->findIdsByKind(PageKind::System),
        );
        sort($expected);
        $actual = $pageTypeRepo->findPublicNavigableIds();
        sort($actual);

        self::assertSame(
            $expected,
            $actual,
            'Resolution must follow page type kind, not hardcoded type ids',
        );
    }

    public function testAdminPayloadReportsPublicVisibilityReasons(): void
    {
        $admin = $this->loginAsQaAdmin();

        $normalId = $this->createPage(self::PAGE_NORMAL, false, $admin);
        $headlessId = $this->createPage(self::PAGE_HEADLESS, true, $admin);

        $this->addMenuItem($normalId, $admin);
        $this->addMenuItem($headlessId, $admin);

        $visibility = $this->adminVisibilityByPageId($admin);

        self::assertSame(
            ['rendered' => true, 'reason' => null],
            $visibility[$normalId] ?? null,
            'A normal content page renders in the public menu',
        );
        self::assertSame(
            ['rendered' => false, 'reason' => NavigationMenuService::PUBLIC_VISIBILITY_REASON_HEADLESS],
            $visibility[$headlessId] ?? null,
            'A headless page is dropped with reason "headless"',
        );
    }

    public function testSettingsTypePageReportsPageTypeExcluded(): void
    {
        $admin = $this->loginAsQaAdmin();
        $pageId = $this->createPage(self::PAGE_SETTINGS_TYPE, false, $admin);
        $this->addMenuItem($pageId, $admin);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $page = $em->getRepository(Page::class)->find($pageId);
        self::assertInstanceOf(Page::class, $page);
        $mailConfig = $em->getRepository(PageType::class)->findOneBy(['name' => 'mail_config']);
        self::assertInstanceOf(PageType::class, $mailConfig);
        $page->setPageType($mailConfig);
        $em->flush();
        $this->invalidateNavigationAndPageCaches();

        $visibility = $this->adminVisibilityByPageId($admin);

        self::assertSame(
            ['rendered' => false, 'reason' => NavigationMenuService::PUBLIC_VISIBILITY_REASON_PAGE_TYPE_EXCLUDED],
            $visibility[$pageId] ?? null,
        );
    }

    public function testAdminVerdictMatchesActualPublicRendering(): void
    {
        $admin = $this->loginAsQaAdmin();

        $normalId = $this->createPage(self::PAGE_NORMAL, false, $admin);
        $headlessId = $this->createPage(self::PAGE_HEADLESS, true, $admin);
        $this->addMenuItem($normalId, $admin);
        $this->addMenuItem($headlessId, $admin);
        $this->invalidateNavigationAndPageCaches();

        $visibility = $this->adminVisibilityByPageId($admin);
        $publicKeywords = $this->publicMenuPageKeywords($admin);

        foreach ([self::PAGE_NORMAL => $normalId, self::PAGE_HEADLESS => $headlessId] as $keyword => $pageId) {
            $verdict = $visibility[$pageId] ?? null;
            self::assertIsArray($verdict, sprintf('Missing public_visibility for %s', $keyword));

            self::assertSame(
                $verdict['rendered'],
                in_array($keyword, $publicKeywords, true),
                sprintf(
                    'Admin verdict (rendered=%s) disagrees with the public menu for "%s"',
                    $verdict['rendered'] ? 'true' : 'false',
                    $keyword,
                ),
            );
        }
    }

    public function testMenuEligibilityCoversPageTypeOnlyNotHeadless(): void
    {
        $admin = $this->loginAsQaAdmin();

        $contentPageId = $this->createPage(self::PAGE_NORMAL, false, $admin);
        $headlessContentId = $this->createPage(self::PAGE_HEADLESS, true, $admin);

        $eligibility = $this->adminPagesMenuEligibility($admin);

        self::assertTrue($eligibility[$contentPageId] ?? null, 'A content page is menu-eligible');
        self::assertTrue(
            $eligibility[$headlessContentId] ?? null,
            'A headless content page stays menu-eligible — headless is fixable, so it is tagged, not filtered',
        );

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $page = $em->getRepository(Page::class)->find($contentPageId);
        self::assertInstanceOf(Page::class, $page);
        $mailConfig = $em->getRepository(PageType::class)->findOneBy(['name' => 'mail_config']);
        self::assertInstanceOf(PageType::class, $mailConfig);
        $page->setPageType($mailConfig);
        $em->flush();
        $this->invalidateNavigationAndPageCaches();

        self::assertFalse(
            $this->adminPagesMenuEligibility($admin)[$contentPageId] ?? null,
            'A settings-type page is never menu-eligible',
        );
    }

    /**
     * @return array<int, bool>
     */
    private function adminPagesMenuEligibility(string $token): array
    {
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/admin/pages', null, $token);
        $pages = $this->assertEnvelopeSuccess($envelope);

        $out = [];
        foreach ($pages as $page) {
            if (!is_array($page)) {
                continue;
            }
            $pageId = $page['id_pages'] ?? null;
            $eligible = $page['menu_eligible'] ?? null;
            if (is_int($pageId) && is_bool($eligible)) {
                $out[$pageId] = $eligible;
            }
        }

        return $out;
    }

    private function createPage(string $keyword, bool $headless, string $token): int
    {
        $create = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => $keyword,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => $headless,
            'openAccess' => true,
            'url' => '/' . $keyword,
        ], $token);
        $pageData = $this->assertEnvelopeSuccess($create, Response::HTTP_CREATED);
        $pageId = $pageData['id'] ?? null;
        self::assertIsInt($pageId);

        return $pageId;
    }

    private function addMenuItem(int $pageId, string $token): void
    {
        $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_HEADER . '/items',
            ['item_type' => 'page', 'page_id' => $pageId],
            $token,
        );
    }

    /**
     * @return array<int, array{rendered: bool, reason: string|null}>
     */
    private function adminVisibilityByPageId(string $token): array
    {
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/admin/navigation', null, $token);
        $payload = $this->assertEnvelopeSuccess($envelope);

        $menus = $payload['menus'] ?? [];
        self::assertIsArray($menus);
        $webHeader = $menus[LookupService::NAVIGATION_MENU_KEY_WEB_HEADER] ?? [];
        self::assertIsArray($webHeader);
        $items = $webHeader['items'] ?? [];
        self::assertIsArray($items);

        $out = [];
        $this->collectVisibility($items, $out);

        return $out;
    }

    /**
     * @param array<mixed> $items
     * @param array<int, array{rendered: bool, reason: string|null}> $out
     */
    private function collectVisibility(array $items, array &$out): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $pageId = $item['page_id'] ?? null;
            $visibility = $item['public_visibility'] ?? null;
            if (is_int($pageId) && is_array($visibility)) {
                /** @var array{rendered: bool, reason: string|null} $visibility */
                $out[$pageId] = $visibility;
            }
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                $this->collectVisibility($children, $out);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function publicMenuPageKeywords(string $token): array
    {
        $this->client->request(
            'GET',
            '/cms-api/v1/navigation',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'HTTP_X_CLIENT_TYPE' => LookupService::PAGE_ACCESS_TYPES_WEB,
            ],
        );
        $envelope = $this->decode($this->client->getResponse());
        $payload = $this->assertEnvelopeSuccess($envelope);

        $menus = $payload['menus'] ?? [];
        self::assertIsArray($menus);
        $webHeader = $menus[LookupService::NAVIGATION_MENU_KEY_WEB_HEADER] ?? [];
        self::assertIsArray($webHeader);
        $items = $webHeader['items'] ?? [];
        self::assertIsArray($items);

        $out = [];
        $this->collectKeywords($items, $out);

        return $out;
    }

    /**
     * @param array<mixed> $items
     * @param list<string> $out
     */
    private function collectKeywords(array $items, array &$out): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $page = $item['page'] ?? null;
            if (is_array($page) && is_string($page['keyword'] ?? null)) {
                $out[] = $page['keyword'];
            }
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                $this->collectKeywords($children, $out);
            }
        }
    }

    private function invalidateNavigationAndPageCaches(): void
    {
        /** @var CacheService $cache */
        $cache = self::getContainer()->get(CacheService::class);
        $cache->withCategory(CacheService::CATEGORY_PAGES)->invalidateCategory();

        /** @var NavigationMenuService $navigationMenuService */
        $navigationMenuService = self::getContainer()->get(NavigationMenuService::class);
        $navigationMenuService->invalidateNavigationCaches();
    }
}

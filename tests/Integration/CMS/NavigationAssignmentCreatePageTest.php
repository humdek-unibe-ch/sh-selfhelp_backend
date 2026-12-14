<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Navigation\NavigationItemTexts;
use App\Entity\NavigationMenuItem;
use App\Entity\Page;
use App\Repository\NavigationMenuItemRepository;
use App\Repository\PageRepository;
use App\Service\CMS\NavigationAssignmentService;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class NavigationAssignmentCreatePageTest extends QaWebTestCase
{
    private const KEYWORD = 'qa_nav_assign_page';

    protected function tearDown(): void
    {
        $admin = $this->loginAsQaAdmin();
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);
        foreach ([self::KEYWORD, self::KEYWORD . '_parent', self::KEYWORD . '_labels'] as $keyword) {
            $page = $pageRepo->findOneBy(['keyword' => $keyword]);
            if ($page instanceof Page) {
                $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $page->getId(), null, $admin);
            }
        }

        parent::tearDown();
    }

    public function testCreatePageRejectsNavigationAssignmentLabels(): void
    {
        // F270 / F275: labels were accepted by the schema but never applied; page
        // items take the page title. Sending labels must fail request validation
        // with 400 (not 500) and create no page.
        $admin = $this->loginAsQaAdmin();
        $keyword = self::KEYWORD . '_labels';

        $envelope = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => $keyword,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . $keyword,
            'navigationAssignments' => [
                [
                    'menuKey' => LookupService::NAVIGATION_MENU_KEY_WEB_HEADER,
                    'labels' => ['en' => 'Should not be accepted'],
                ],
            ],
        ], $admin);

        self::assertSame(Response::HTTP_BAD_REQUEST, $envelope['status'] ?? null, json_encode($envelope) ?: 'expected 400');
        self::assertSame('request_invalid', $envelope['error'] ?? null);
        self::assertSame('Request validation failed', $envelope['message'] ?? null);
        $validation = $envelope['validation'] ?? null;
        self::assertIsArray($validation);
        $schemaErrors = $validation['errors'] ?? null;
        self::assertIsArray($schemaErrors);
        $joined = implode("\n", array_map(
            static function (mixed $e): string {
                if (is_string($e)) {
                    return $e;
                }
                $encoded = json_encode($e);

                return is_string($encoded) ? $encoded : '';
            },
            $schemaErrors,
        ));
        self::assertStringContainsString('labels', $joined);
        self::assertStringContainsString('additional properties', $joined);

        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);
        self::assertNull($pageRepo->findOneBy(['keyword' => $keyword]), 'schema refusal must not create the page');
    }

    public function testCreatePageWithNavigationAssignmentsCreatesMenuItems(): void
    {
        $admin = $this->loginAsQaAdmin();

        $envelope = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::KEYWORD,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . self::KEYWORD,
            'navigationAssignments' => [
                ['menuKey' => LookupService::NAVIGATION_MENU_KEY_WEB_HEADER],
                ['menuKey' => LookupService::NAVIGATION_MENU_KEY_MOBILE_DRAWER],
            ],
        ], $admin);

        $data = $this->assertEnvelopeSuccess($envelope, Response::HTTP_CREATED);
        self::assertSame(self::KEYWORD, $data['keyword'] ?? null);
        $pageId = $data['id'] ?? null;
        self::assertIsInt($pageId);
        self::assertGreaterThan(0, $pageId);

        /** @var NavigationMenuItemRepository $itemRepo */
        $itemRepo = self::getContainer()->get(NavigationMenuItemRepository::class);
        $items = $itemRepo->findBy(['page' => $pageId, 'isActive' => true]);
        self::assertGreaterThanOrEqual(2, count($items));

        $menuKeys = [];
        foreach ($items as $item) {
            self::assertInstanceOf(NavigationMenuItem::class, $item);
            $code = $item->getNavigationMenu()?->getMenuKey()?->getLookupCode();
            if (is_string($code)) {
                $menuKeys[] = $code;
            }
        }

        self::assertContains(LookupService::NAVIGATION_MENU_KEY_WEB_HEADER, $menuKeys);
        self::assertContains(LookupService::NAVIGATION_MENU_KEY_MOBILE_DRAWER, $menuKeys);
        $itemTexts = self::getContainer()->get(NavigationItemTexts::class);
        self::assertInstanceOf(NavigationItemTexts::class, $itemTexts);
        $labels = $itemTexts->labels(array_values(array_filter(array_map(static fn ($item): ?int => $item->getId(), $items))));
        self::assertSame([], $labels, 'Page menu items take the page title; no free-form label (F270).');

        // The admin pages list must surface the membership badges so the
        // admin navbar can group pages by menu instead of listing them as
        // content-only pages.
        $pagesEnvelope = $this->jsonRequest('GET', '/cms-api/v1/admin/pages', null, $admin);
        $pagesData = $this->assertEnvelopeSuccess($pagesEnvelope);
        $created = null;
        foreach ($pagesData as $row) {
            if (is_array($row) && ($row['keyword'] ?? null) === self::KEYWORD) {
                $created = $row;
                break;
            }
        }
        self::assertNotNull($created, 'Created page missing from admin pages list');
        self::assertArrayHasKey('navigationMembership', $created);
        $badges = $created['navigationMembership'];
        self::assertIsArray($badges);
        $badgeMenuKeys = [];
        foreach ($badges as $badge) {
            if (is_array($badge) && is_string($badge['menu_key'] ?? null)) {
                $badgeMenuKeys[] = $badge['menu_key'];
            }
        }
        self::assertContains(LookupService::NAVIGATION_MENU_KEY_WEB_HEADER, $badgeMenuKeys);
        self::assertContains(LookupService::NAVIGATION_MENU_KEY_MOBILE_DRAWER, $badgeMenuKeys);
    }

    public function testChildPageWithoutMenuAssignmentHasNoMembershipBadge(): void
    {
        $admin = $this->loginAsQaAdmin();

        $parent = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::KEYWORD . '_parent',
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . self::KEYWORD . '_parent',
            'navigationAssignments' => [
                ['menuKey' => LookupService::NAVIGATION_MENU_KEY_WEB_HEADER],
            ],
        ], $admin);
        $parentData = $this->assertEnvelopeSuccess($parent, Response::HTTP_CREATED);
        $parentId = $parentData['id'] ?? null;
        self::assertIsInt($parentId);

        $child = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::KEYWORD,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . self::KEYWORD . '_parent/' . self::KEYWORD,
            'parent' => $parentId,
        ], $admin);
        $childData = $this->assertEnvelopeSuccess($child, Response::HTTP_CREATED);
        $childId = $childData['id'] ?? null;
        self::assertIsInt($childId);

        /** @var NavigationAssignmentService $assignmentService */
        $assignmentService = self::getContainer()->get(NavigationAssignmentService::class);
        $badges = $assignmentService->getMembershipBadgesForPage($childId);
        self::assertSame([], $badges);
    }
}

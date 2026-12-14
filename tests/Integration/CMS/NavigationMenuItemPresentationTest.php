<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\Navigation\NavigationItemTexts;
use App\Entity\NavigationMenu;
use App\Entity\NavigationMenuItem;
use App\Entity\Page;
use App\Repository\LanguageRepository;
use App\Repository\LookupCodeSql;
use App\Repository\NavigationMenuRepository;
use App\Repository\PageRepository;
use App\Service\CMS\NavigationMenuService;
use App\Service\Core\LookupService;
use App\Tests\Support\SavesCmsDefaultLanguageAsAdmin;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class NavigationMenuItemPresentationTest extends QaWebTestCase
{
    use SavesCmsDefaultLanguageAsAdmin;

    private const PAGE_KEYWORD = 'qa_nav_page_icons';

    /** The languages of the test CMS: de-CH is 1, en-GB is 2. */
    private const GERMAN = 1;
    private const ENGLISH = 2;

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        $admin = $this->loginAsQaAdmin();
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);
        $page = $pageRepo->findOneBy(['keyword' => self::PAGE_KEYWORD]);
        if ($page instanceof Page) {
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $page->getId(), null, $admin);
        }
        parent::tearDown();
    }

    public function testPublicPayloadUsesPageTitleAndMenuItemIcons(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::PAGE_KEYWORD,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . self::PAGE_KEYWORD,
        ], $admin);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $lookup = self::getContainer()->get(LookupService::class);
        self::assertInstanceOf(LookupService::class, $lookup);

        /** @var NavigationMenuRepository $menuRepo */
        $menuRepo = self::getContainer()->get(NavigationMenuRepository::class);
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);

        $menu = $menuRepo->findByMenuKeyLookupId(
            (int) $lookup->getLookupIdByCode(
                LookupService::NAVIGATION_MENU_KEYS,
                LookupService::NAVIGATION_MENU_KEY_WEB_HEADER,
            ),
        );
        self::assertInstanceOf(NavigationMenu::class, $menu);

        $page = $pageRepo->findOneBy(['keyword' => self::PAGE_KEYWORD]);
        self::assertInstanceOf(Page::class, $page);

        $pageItem = (new NavigationMenuItem())
            ->setNavigationMenu($menu)
            ->setPage($page)
            ->setItemType($em->getReference(\App\Entity\Lookup::class, (int) $lookup->getLookupIdByCode(
                LookupService::NAVIGATION_MENU_ITEM_TYPES,
                LookupService::NAVIGATION_ITEM_TYPE_PAGE,
            )))
            ->setIcon('IconHome')
            ->setMobileIcon('House')
            ->setPosition(9910)
            ->setIsActive(true);
        $em->persist($pageItem);

        $externalItem = (new NavigationMenuItem())
            ->setNavigationMenu($menu)
            ->setExternalUrl('https://example.test/support')
            ->setItemType($em->getReference(\App\Entity\Lookup::class, (int) $lookup->getLookupIdByCode(
                LookupService::NAVIGATION_MENU_ITEM_TYPES,
                LookupService::NAVIGATION_ITEM_TYPE_EXTERNAL_URL,
            )))
            ->setPosition(9920)
            ->setIsActive(true);
        $em->persist($externalItem);
        $em->flush();
        // The label of an external link is a text of the item (owner `navigation_item`)
        $itemTexts = self::getContainer()->get(NavigationItemTexts::class);
        self::assertInstanceOf(NavigationItemTexts::class, $itemTexts);
        $itemTexts->write((int) $externalItem->getId(), 1, 'label', 'External help');

        /** @var NavigationMenuService $navigationMenuService */
        $navigationMenuService = self::getContainer()->get(NavigationMenuService::class);
        $navigationMenuService->invalidateNavigationCaches();

        $payload = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, 1);
        /** @var array<string, mixed> $menus */
        $menus = $payload['menus'];
        /** @var array<string, mixed> $webHeader */
        $webHeader = $menus['web_header'];
        $rawItems = $webHeader['items'];
        self::assertIsArray($rawItems);
        /** @var list<array<string, mixed>> $itemList */
        $itemList = array_values(array_filter($rawItems, 'is_array'));

        $pagePayload = $this->findItemById($itemList, $pageItem->getId() ?? 0);
        self::assertNotNull($pagePayload);
        self::assertSame('IconHome', $pagePayload['icon']);
        self::assertSame('House', $pagePayload['mobile_icon']);
        // Strict contract: presentation keys are always present, null when unset.
        self::assertArrayHasKey('description', $pagePayload);
        self::assertNull($pagePayload['description']);
        self::assertArrayHasKey('aria_label', $pagePayload);
        self::assertNull($pagePayload['aria_label']);
        self::assertArrayHasKey('layer', $pagePayload);
        self::assertNull($pagePayload['layer']);
        $pageRef = $pagePayload['page'] ?? null;
        self::assertIsArray($pageRef);
        self::assertArrayNotHasKey('icon', $pageRef);
        self::assertArrayNotHasKey('mobile_icon', $pageRef);

        $externalPayload = $this->findItemById($itemList, $externalItem->getId() ?? 0);
        self::assertNotNull($externalPayload);
        self::assertSame('External help', $externalPayload['label']);
    }

    public function testPublicPayloadUsesTranslatedGroupLabelForLanguage(): void
    {
        $admin = $this->loginAsQaAdmin();

        $createGroup = $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items',
            [
                'item_type' => 'group',
                'translations' => [
                    ['language_id' => self::ENGLISH, 'label' => 'QA Legal EN'],
                    ['language_id' => self::GERMAN, 'label' => 'QA Rechtliches'],
                ],
            ],
            $admin,
        );
        $groupData = $this->assertEnvelopeSuccess($createGroup, Response::HTTP_CREATED);
        /** @var array<string, mixed> $itemPayload */
        $itemPayload = $groupData['item'];
        $groupItemId = $itemPayload['id'] ?? null;
        self::assertIsInt($groupItemId);

        $createPage = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => 'qa_nav_group_child',
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/qa_nav_group_child',
        ], $admin);
        $pageData = $this->assertEnvelopeSuccess($createPage, Response::HTTP_CREATED);
        $pageId = $pageData['id'] ?? null;
        self::assertIsInt($pageId);

        $createChild = $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items',
            [
                'item_type' => 'page',
                'page_id' => $pageId,
                'parent_item_id' => $groupItemId,
            ],
            $admin,
        );
        $this->assertEnvelopeSuccess($createChild, Response::HTTP_CREATED);

        /** @var NavigationMenuService $navigationMenuService */
        $navigationMenuService = self::getContainer()->get(NavigationMenuService::class);
        $navigationMenuService->invalidateNavigationCaches();

        $payloadEn = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, self::ENGLISH);
        $groupEn = $this->findItemById($this->footerItems($payloadEn), $groupItemId);
        self::assertNotNull($groupEn);
        self::assertSame('QA Legal EN', $groupEn['label']);

        $payloadDe = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, self::GERMAN);
        $groupDe = $this->findItemById($this->footerItems($payloadDe), $groupItemId);
        self::assertNotNull($groupDe);
        self::assertSame('QA Rechtliches', $groupDe['label']);

        $this->jsonRequest('DELETE', '/cms-api/v1/admin/navigation/items/' . $groupItemId, null, $admin);
        $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $pageId, null, $admin);
    }

    /**
     * With no CMS default language, a read without a language uses the language
     * with the lowest id.
     */
    public function testPublicPayloadWithoutCmsDefaultUsesLowestLanguage(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->saveCmsDefaultLanguageAsAdmin(null, $admin);

        $languages = self::getContainer()->get(LanguageRepository::class);
        self::assertInstanceOf(LanguageRepository::class, $languages);
        $lowest = $languages->findLowestLiveLanguageId();
        self::assertSame(1, $lowest, 'The seeded languages are numbered from 1.');

        $createGroup = $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items',
            [
                'item_type' => 'group',
                'translations' => [
                    ['language_id' => $lowest, 'label' => 'QA Real label'],
                ],
            ],
            $admin,
        );
        $groupData = $this->assertEnvelopeSuccess($createGroup, Response::HTTP_CREATED);
        /** @var array<string, mixed> $itemPayload */
        $itemPayload = $groupData['item'];
        $groupItemId = $itemPayload['id'] ?? null;
        self::assertIsInt($groupItemId);

        // A label in the other language is there too: the lowest language decides, not the order the labels were written.
        $connection = $this->service(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            'INSERT INTO texts (id_text_owner_kinds, owner_id, text_key, id_languages, content, updated_at) VALUES (' . LookupCodeSql::textOwnerKindId("'navigation_item'") . ", ?, 'label', ?, ?, UTC_TIMESTAMP())",
            [$groupItemId, self::ENGLISH, 'QA English label'],
        );

        $createPage = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => 'qa_nav_group_child_lang',
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/qa_nav_group_child_lang',
        ], $admin);
        $pageData = $this->assertEnvelopeSuccess($createPage, Response::HTTP_CREATED);
        $pageId = $pageData['id'] ?? null;
        self::assertIsInt($pageId);

        $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items',
            ['item_type' => 'page', 'page_id' => $pageId, 'parent_item_id' => $groupItemId],
            $admin,
        ), Response::HTTP_CREATED);

        /** @var NavigationMenuService $navigationMenuService */
        $navigationMenuService = self::getContainer()->get(NavigationMenuService::class);
        $navigationMenuService->invalidateNavigationCaches();

        $payload = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB);
        $group = $this->findItemById($this->footerItems($payload), $groupItemId);
        self::assertNotNull($group);
        self::assertSame('QA Real label', $group['label'], 'No CMS default: the lowest language');

        $this->jsonRequest('DELETE', '/cms-api/v1/admin/navigation/items/' . $groupItemId, null, $admin);
        $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $pageId, null, $admin);
    }

    /**
     * P1-A7: a menu label follows the translation chain (requested language, then the effective default language, then
     * the item's own stored label); an empty stored label counts as missing; the default is part of the cache key, so a
     * new default never serves the labels of the old one.
     */
    public function testAMenuLabelFollowsTheTranslationChainAndAnEmptyLabelFallsThrough(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->saveCmsDefaultLanguageAsAdmin(self::GERMAN, $admin);

        $onlyGerman = $this->createFooterGroupWithChild($admin, 'only_de', [['language_id' => self::GERMAN, 'label' => 'QA Chain nur Deutsch']]);
        $both = $this->createFooterGroupWithChild($admin, 'both', [
            ['language_id' => self::GERMAN, 'label' => 'QA Chain beide DE'],
            ['language_id' => self::ENGLISH, 'label' => 'QA Chain both EN'],
        ]);
        $onlyEnglish = $this->createFooterGroupWithChild($admin, 'only_en', [['language_id' => self::ENGLISH, 'label' => 'QA Chain only EN']]);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $em->clear();

        $this->navigation()->invalidateNavigationCaches();
        // German is the default: the requested language wins, a missing one reads the default.
        self::assertSame('QA Chain both EN', $this->footerLabel($both['item'], self::ENGLISH));
        self::assertSame('QA Chain beide DE', $this->footerLabel($both['item'], self::GERMAN));
        self::assertSame('QA Chain nur Deutsch', $this->footerLabel($onlyGerman['item'], self::ENGLISH), 'Missing in English: the default (German) label.');
        self::assertNull($this->footerLabel($onlyEnglish['item'], self::GERMAN), 'No label in the requested language or the default: none (there is no stored label any more).');

        // An empty stored label counts as missing.
        $connection->executeStatement(
            "UPDATE texts SET content = :empty WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'navigation_item'") . " AND text_key = 'label' AND owner_id = :item AND id_languages = :language",
            ['empty' => '', 'item' => $both['item'], 'language' => self::ENGLISH],
        );
        $em->clear();
        $this->navigation()->invalidateNavigationCaches();
        self::assertSame('QA Chain beide DE', $this->footerLabel($both['item'], self::ENGLISH), 'An empty English label falls through to the default.');

        // English becomes the default. Only the preference cache is cleared: the labels cached for the former default must
        // not be served, because the default is part of the cache key.
        $this->writeCmsDefaultLanguage(self::ENGLISH, keepResults: true);
        self::assertSame('QA Chain only EN', $this->footerLabel($onlyEnglish['item'], self::GERMAN), 'Missing in German: the new default (English).');
        self::assertSame('QA Chain nur Deutsch', $this->footerLabel($onlyGerman['item'], self::GERMAN));

        foreach ([$onlyGerman, $both, $onlyEnglish] as $created) {
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/navigation/items/' . $created['item'], null, $admin);
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $created['page'], null, $admin);
        }
    }

    private function navigation(): NavigationMenuService
    {
        $service = self::getContainer()->get(NavigationMenuService::class);
        self::assertInstanceOf(NavigationMenuService::class, $service);

        return $service;
    }

    /**
     * The label the public payload gives a footer item in a language; null when the item is not in the payload.
     */
    private function footerLabel(int $itemId, int $languageId): ?string
    {
        $payload = $this->navigation()->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, $languageId);
        $label = $this->findItemById($this->footerItems($payload), $itemId)['label'] ?? null;

        return is_string($label) ? $label : null;
    }

    /**
     * A footer group with one page below it (a group without a visible child is not in the public payload).
     *
     * @param list<array{language_id: int, label: string}> $translations
     *
     * @return array{item: int, page: int} the ids of the group item and the page
     */
    private function createFooterGroupWithChild(string $adminToken, string $name, array $translations): array
    {
        $group = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items',
            ['item_type' => 'group', 'translations' => $translations],
            $adminToken,
        ), Response::HTTP_CREATED);
        /** @var array<string, mixed> $groupItem */
        $groupItem = $group['item'];
        $groupItemId = $groupItem['id'] ?? null;
        self::assertIsInt($groupItemId, $name);

        $page = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => 'qa_nav_chain_' . $name,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/qa_nav_chain_' . $name,
        ], $adminToken), Response::HTTP_CREATED);
        $pageId = $page['id'] ?? null;
        self::assertIsInt($pageId, $name);

        $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER . '/items',
            ['item_type' => 'page', 'page_id' => $pageId, 'parent_item_id' => $groupItemId],
            $adminToken,
        ), Response::HTTP_CREATED);

        return ['item' => $groupItemId, 'page' => $pageId];
    }

    public function testPageItemPresentationOnlyTranslationsSurfaceDescriptionInPublicPayload(): void
    {
        $admin = $this->loginAsQaAdmin();
        $keyword = 'qa_nav_page_mega_desc';
        $createPage = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => $keyword,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . $keyword,
        ], $admin);
        $pageData = $this->assertEnvelopeSuccess($createPage, Response::HTTP_CREATED);
        $pageId = $pageData['id'] ?? null;
        self::assertIsInt($pageId);

        $createItem = $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/navigation/menus/' . LookupService::NAVIGATION_MENU_KEY_WEB_HEADER . '/items',
            [
                'item_type' => 'page',
                'page_id' => $pageId,
            ],
            $admin,
        );
        $itemData = $this->assertEnvelopeSuccess($createItem, Response::HTTP_CREATED);
        /** @var array<string, mixed> $itemPayload */
        $itemPayload = $itemData['item'];
        $itemId = $itemPayload['id'] ?? null;
        self::assertIsInt($itemId);

        // Presentation-only rows: no label (the page title stays the menu
        // label), but per-language mega-menu descriptions + ARIA labels.
        $update = $this->jsonRequest(
            'PUT',
            '/cms-api/v1/admin/navigation/items/' . $itemId,
            [
                'translations' => [
                    ['language_id' => self::ENGLISH, 'label' => null, 'description' => 'QA mega description EN', 'aria_label' => 'QA aria EN'],
                    ['language_id' => self::GERMAN, 'label' => null, 'description' => 'QA Mega-Beschreibung DE', 'aria_label' => 'QA aria DE'],
                ],
            ],
            $admin,
        );
        $updated = $this->assertEnvelopeSuccess($update, Response::HTTP_OK);
        self::assertArrayHasKey('label', $updated);
        self::assertNull($updated['label'], 'Stored label must stay NULL for page items');

        /** @var NavigationMenuService $navigationMenuService */
        $navigationMenuService = self::getContainer()->get(NavigationMenuService::class);
        $navigationMenuService->invalidateNavigationCaches();

        $payloadEn = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, self::ENGLISH);
        /** @var array<string, mixed> $menusEn */
        $menusEn = $payloadEn['menus'];
        /** @var array<string, mixed> $webHeaderEn */
        $webHeaderEn = $menusEn['web_header'];
        $rawItemsEn = $webHeaderEn['items'];
        self::assertIsArray($rawItemsEn);
        /** @var list<array<string, mixed>> $itemListEn */
        $itemListEn = array_values(array_filter($rawItemsEn, 'is_array'));
        $itemEn = $this->findItemById($itemListEn, $itemId);
        self::assertNotNull($itemEn);
        self::assertSame('QA mega description EN', $itemEn['description']);
        self::assertSame('QA aria EN', $itemEn['aria_label']);
        // Label still resolves from the page (keyword fallback — no title set).
        self::assertSame($keyword, $itemEn['label']);

        $payloadDe = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, self::GERMAN);
        /** @var array<string, mixed> $menusDe */
        $menusDe = $payloadDe['menus'];
        /** @var array<string, mixed> $webHeaderDe */
        $webHeaderDe = $menusDe['web_header'];
        $rawItemsDe = $webHeaderDe['items'];
        self::assertIsArray($rawItemsDe);
        /** @var list<array<string, mixed>> $itemListDe */
        $itemListDe = array_values(array_filter($rawItemsDe, 'is_array'));
        $itemDe = $this->findItemById($itemListDe, $itemId);
        self::assertNotNull($itemDe);
        self::assertSame('QA Mega-Beschreibung DE', $itemDe['description']);
        self::assertSame('QA aria DE', $itemDe['aria_label']);

        $this->jsonRequest('DELETE', '/cms-api/v1/admin/navigation/items/' . $itemId, null, $admin);
        $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $pageId, null, $admin);
    }

    public function testPublicPayloadFallsBackToKeywordWhenPageHasNoTitle(): void
    {
        $admin = $this->loginAsQaAdmin();
        $keyword = 'qa_nav_no_title_page';
        $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => $keyword,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . $keyword,
        ], $admin);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $lookup = self::getContainer()->get(LookupService::class);
        self::assertInstanceOf(LookupService::class, $lookup);

        /** @var NavigationMenuRepository $menuRepo */
        $menuRepo = self::getContainer()->get(NavigationMenuRepository::class);
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);

        $menu = $menuRepo->findByMenuKeyLookupId(
            (int) $lookup->getLookupIdByCode(
                LookupService::NAVIGATION_MENU_KEYS,
                LookupService::NAVIGATION_MENU_KEY_WEB_HEADER,
            ),
        );
        self::assertInstanceOf(NavigationMenu::class, $menu);

        $page = $pageRepo->findOneBy(['keyword' => $keyword]);
        self::assertInstanceOf(Page::class, $page);

        $pageItem = (new NavigationMenuItem())
            ->setNavigationMenu($menu)
            ->setPage($page)
            ->setItemType($em->getReference(\App\Entity\Lookup::class, (int) $lookup->getLookupIdByCode(
                LookupService::NAVIGATION_MENU_ITEM_TYPES,
                LookupService::NAVIGATION_ITEM_TYPE_PAGE,
            )))
            ->setPosition(9930)
            ->setIsActive(true);
        $em->persist($pageItem);
        $em->flush();

        /** @var NavigationMenuService $navigationMenuService */
        $navigationMenuService = self::getContainer()->get(NavigationMenuService::class);
        $navigationMenuService->invalidateNavigationCaches();

        $payload = $navigationMenuService->getPublicNavigationPayload(LookupService::PAGE_ACCESS_TYPES_WEB, 1);
        /** @var array<string, mixed> $menus */
        $menus = $payload['menus'];
        /** @var array<string, mixed> $webHeader */
        $webHeader = $menus['web_header'];
        $rawItems = $webHeader['items'];
        self::assertIsArray($rawItems);
        /** @var list<array<string, mixed>> $itemList */
        $itemList = array_values(array_filter($rawItems, 'is_array'));

        $pagePayload = $this->findItemById($itemList, $pageItem->getId() ?? 0);
        self::assertNotNull($pagePayload);
        self::assertSame($keyword, $pagePayload['label']);

        $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $page->getId(), null, $admin);
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>|null
     */
    private function findItemById(array $items, int $itemId): ?array
    {
        foreach ($items as $item) {
            if (isset($item['id']) && is_numeric($item['id']) && (int) $item['id'] === $itemId) {
                return $item;
            }
            $children = $item['children'] ?? [];
            if (is_array($children)) {
                /** @var list<array<string, mixed>> $childList */
                $childList = array_values(array_filter($children, 'is_array'));
                $found = $this->findItemById($childList, $itemId);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<array<string, mixed>>
     */
    private function footerItems(array $payload): array
    {
        /** @var array<string, mixed> $menus */
        $menus = $payload['menus'];
        /** @var array<string, mixed> $footer */
        $footer = $menus['web_footer'];
        $rawItems = $footer['items'];
        self::assertIsArray($rawItems);
        /** @var list<array<string, mixed>> $items */
        $items = array_values(array_filter($rawItems, 'is_array'));

        return $items;
    }
}

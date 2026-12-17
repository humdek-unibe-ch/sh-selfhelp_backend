<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Asset;
use App\Entity\Language;
use App\Entity\Lookup;
use App\Entity\NavigationMenu;
use App\Entity\NavigationMenuItem;
use App\Entity\User;
use App\Navigation\NavigationItemTexts;
use App\Navigation\NavigationSettingsTexts;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\AssetTexts;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\LanguageService;
use App\Service\Core\LookupService;
use App\Service\Text\TextStore;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Replace-all text writers keep texts of a marked language (D278, F3-P2-A1, F3-P2-A2).
 */
#[Group('integration')]
final class MarkedLanguageTextsTest extends QaKernelTestCase
{
    /**
     * @return array{defaultId: int, markedId: int, itemId: int, assetId: int}
     */
    private function world(): array
    {
        $prefs = $this->service(CmsPreferenceService::class);
        $defaultId = $prefs->getEffectiveDefaultLanguageId();
        self::assertSame(1, $defaultId, 'Language 1 is the live default in the QA baseline.');

        $language = (new Language())
            ->setLocale('qdbf')
            ->setLanguage('QA DBF Marked')
            ->setCsvSeparator(',');
        $this->em->persist($language);
        $this->em->flush();
        $markedId = (int) $language->getId();

        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(LanguageService::class)->deleteLanguage((int) $admin->getId(), $markedId);
        $this->clearLanguageCaches();

        $itemId = $this->createQaMenuItem();
        $assetId = $this->createQaAsset();

        $itemTexts = $this->service(NavigationItemTexts::class);
        $itemTexts->write($itemId, $defaultId, 'label', 'One');
        $itemTexts->write($itemId, $markedId, 'label', 'Qa');

        $settings = $this->service(NavigationSettingsTexts::class);
        $settings->write($defaultId, 'Logo');
        $settings->write($markedId, 'Logo qa');

        $assetTexts = $this->service(AssetTexts::class);
        $assetTexts->write($assetId, $defaultId, 'Alt');
        $assetTexts->write($assetId, $markedId, 'Alt qa');

        return [
            'defaultId' => $defaultId,
            'markedId' => $markedId,
            'itemId' => $itemId,
            'assetId' => $assetId,
        ];
    }

    public function testAReplaceWithoutAMarkedLanguageKeepsItsTexts(): void
    {
        $w = $this->world();
        $defaultId = $w['defaultId'];
        $markedId = $w['markedId'];

        $this->service(NavigationItemTexts::class)->replace($w['itemId'], [$defaultId => ['label' => 'Eins']]);
        $this->service(NavigationSettingsTexts::class)->replace([
            ['language_id' => $defaultId, 'logo_alt' => 'Logo neu'],
        ]);
        $this->service(AssetTexts::class)->replace($w['assetId'], [$defaultId => 'Alt neu']);

        $store = $this->service(TextStore::class);
        self::assertSame(
            'Eins',
            $store->all(TextStore::OWNER_NAVIGATION_ITEM, [$w['itemId']], null, ['label'])[$w['itemId']]['label'][$defaultId] ?? null
        );
        self::assertSame(
            'Qa',
            $store->all(TextStore::OWNER_NAVIGATION_ITEM, [$w['itemId']], null, ['label'])[$w['itemId']]['label'][$markedId] ?? null
        );
        self::assertSame(
            'Logo neu',
            $store->all(TextStore::OWNER_NAVIGATION_SETTINGS, [0], null, ['logo_alt'])[0]['logo_alt'][$defaultId] ?? null
        );
        self::assertSame(
            'Logo qa',
            $store->all(TextStore::OWNER_NAVIGATION_SETTINGS, [0], null, ['logo_alt'])[0]['logo_alt'][$markedId] ?? null
        );
        self::assertSame(
            'Alt neu',
            $store->all(TextStore::OWNER_ASSET, [$w['assetId']], null, ['alt'])[$w['assetId']]['alt'][$defaultId] ?? null
        );
        self::assertSame(
            'Alt qa',
            $store->all(TextStore::OWNER_ASSET, [$w['assetId']], null, ['alt'])[$w['assetId']]['alt'][$markedId] ?? null
        );
    }

    public function testARowInAMarkedLanguageIsIgnoredAndNotListed(): void
    {
        $w = $this->world();
        $defaultId = $w['defaultId'];
        $markedId = $w['markedId'];

        $this->service(NavigationItemTexts::class)->replace($w['itemId'], [
            $defaultId => ['label' => 'Eins'],
            $markedId => ['label' => 'Changed'],
        ]);
        $this->service(NavigationSettingsTexts::class)->replace([
            ['language_id' => $defaultId, 'logo_alt' => 'Logo neu'],
            ['language_id' => $markedId, 'logo_alt' => 'Changed'],
        ]);
        $this->service(AssetTexts::class)->replace($w['assetId'], [
            $defaultId => 'Alt neu',
            $markedId => 'Changed',
        ]);

        $store = $this->service(TextStore::class);
        self::assertSame(
            'Qa',
            $store->all(TextStore::OWNER_NAVIGATION_ITEM, [$w['itemId']], null, ['label'])[$w['itemId']]['label'][$markedId] ?? null
        );
        self::assertSame(
            'Logo qa',
            $store->all(TextStore::OWNER_NAVIGATION_SETTINGS, [0], null, ['logo_alt'])[0]['logo_alt'][$markedId] ?? null
        );
        self::assertSame(
            'Alt qa',
            $store->all(TextStore::OWNER_ASSET, [$w['assetId']], null, ['alt'])[$w['assetId']]['alt'][$markedId] ?? null
        );

        foreach ($this->service(NavigationItemTexts::class)->rows([$w['itemId']])[$w['itemId']] ?? [] as $row) {
            self::assertNotSame($markedId, $row['language_id']);
            self::assertNotSame('', $row['locale']);
        }
        foreach ($this->service(NavigationSettingsTexts::class)->rows() as $row) {
            self::assertNotSame($markedId, $row['language_id']);
            self::assertNotSame('', $row['locale']);
        }
        foreach ($this->service(AssetTexts::class)->rows([$w['assetId']])[$w['assetId']] ?? [] as $row) {
            self::assertNotSame($markedId, $row['language_id']);
            self::assertNotSame('', $row['locale']);
        }
    }

    private function createQaMenuItem(): int
    {
        $lookups = $this->service(LookupService::class);
        $menuKeyId = $lookups->getLookupIdByCode(LookupService::NAVIGATION_MENU_KEYS, LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER);
        self::assertNotNull($menuKeyId);
        $menu = $this->em->getRepository(NavigationMenu::class)->findOneBy(['menuKey' => $menuKeyId]);
        self::assertInstanceOf(NavigationMenu::class, $menu);
        $type = $lookups->findByTypeAndCode(LookupService::NAVIGATION_MENU_ITEM_TYPES, 'group');
        self::assertInstanceOf(Lookup::class, $type);

        $item = (new NavigationMenuItem())
            ->setNavigationMenu($menu)
            ->setItemType($type)
            ->setPosition(9000)
            ->setIsActive(true);
        $this->em->persist($item);
        $this->em->flush();

        return (int) $item->getId();
    }

    private function createQaAsset(): int
    {
        $type = $this->service(LookupService::class)->findByTypeAndCode(
            LookupService::ASSET_TYPES,
            LookupService::ASSET_TYPES_ASSET
        );
        self::assertInstanceOf(Lookup::class, $type);

        $asset = (new Asset(new \DateTimeImmutable('now')))
            ->setUuid(sprintf('00000000-0000-4000-8000-%012d', random_int(1, 999999)))
            ->setAssetType($type)
            ->setName('qa_dbf_marked_alt.png')
            ->setMimeType('image/png');
        $this->em->persist($asset);
        $this->em->flush();

        return (int) $asset->getId();
    }

    private function clearLanguageCaches(): void
    {
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_LANGUAGES)
            ->invalidateAllListsInCategory();
    }
}

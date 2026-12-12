<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS;

use App\Entity\Page;
use App\Repository\LanguageRepository;
use App\Repository\PagePropertyRepository;
use App\Repository\PageRepository;
use App\Repository\SectionPropertyRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Text\PropertyStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

/**
 * The effective default is checked against the cached live list (F3-P2-A3).
 */
final class CmsPreferenceServiceLiveDefaultTest extends TestCase
{
    public function testTheDefaultIsCheckedAgainstTheCachedLiveList(): void
    {
        $languageRepository = $this->createMock(LanguageRepository::class);
        $languageRepository->expects(self::once())->method('findLiveIds')->willReturn([1, 2]);
        $languageRepository->expects(self::never())->method('findLive');

        $service = $this->service($languageRepository, defaultLanguageId: 2);

        self::assertSame(2, $service->getEffectiveDefaultLanguageId());
        self::assertSame(2, $service->getEffectiveDefaultLanguageId());
        self::assertSame(2, $service->getEffectiveDefaultLanguageId());
    }

    public function testAMarkedDefaultFallsToTheLowestLiveLanguage(): void
    {
        $languageRepository = $this->createMock(LanguageRepository::class);
        $languageRepository->method('findLiveIds')->willReturn([1]);
        $languageRepository->method('findLowestLiveLanguageId')->willReturn(1);
        $languageRepository->expects(self::never())->method('findLive');

        $service = $this->service($languageRepository, defaultLanguageId: 2);

        self::assertSame(1, $service->getEffectiveDefaultLanguageId());
    }

    private function service(LanguageRepository $languageRepository, int $defaultLanguageId): CmsPreferenceService
    {
        $page = $this->createStub(Page::class);
        $page->method('getId')->willReturn(9);

        $pageRepository = $this->createStub(PageRepository::class);
        $pageRepository->method('findOneBy')->willReturn($page);

        $pageProperties = $this->createStub(PagePropertyRepository::class);
        $pageProperties->method('fetchForPages')->willReturn([
            9 => [
                'default_language_id' => ['content' => (string) $defaultLanguageId],
                // Avoids LookupService (final) during getCmsPreferences
                'default_timezone' => ['content' => '1'],
            ],
        ]);
        $sectionProperties = $this->createStub(SectionPropertyRepository::class);
        $properties = new PropertyStore($sectionProperties, $pageProperties);

        // LookupService is final; this path never calls it when default_timezone is set.
        $service = (new \ReflectionClass(CmsPreferenceService::class))->newInstanceWithoutConstructor();
        foreach ([
            'pageRepository' => $pageRepository,
            'cache' => new CacheService(new TagAwareAdapter(new ArrayAdapter())),
            'languageRepository' => $languageRepository,
            'properties' => $properties,
        ] as $name => $value) {
            $prop = new \ReflectionProperty(CmsPreferenceService::class, $name);
            $prop->setValue($service, $value);
        }

        return $service;
    }
}

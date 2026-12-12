<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Frontend;

use App\Repository\LanguageRepository;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Frontend\PageService;
use App\Tests\Support\InteractsWithCmsDefaultLanguage;
use App\Tests\Support\QaKernelTestCase;

/**
 * "Default language" always means the CMS setting; with none set (or a stored 0) it
 * is the language with the lowest id. Never a literal id (P1-A5).
 */
final class PageServiceDetermineLanguageIdTest extends QaKernelTestCase
{
    use InteractsWithCmsDefaultLanguage;

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testFallsBackToLowestLanguageWhenNothingElseIsSet(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 5) . '/src/Service/CMS/Frontend/PageService.php'
        );
        foreach (['return 1;', 'return 2;'] as $literal) {
            self::assertStringNotContainsString(
                $literal,
                $this->determineLanguageIdBody($source),
                'determineLanguageId must not hard-code a language id'
            );
        }

        $this->writeCmsDefaultLanguage(null);

        $expected = $this->lowestLanguageId();
        $pageService = $this->service(PageService::class);
        self::assertInstanceOf(PageService::class, $pageService);

        self::assertSame($expected, $pageService->determineLanguageId(null));
        self::assertSame(2, $pageService->determineLanguageId(2));
        self::assertSame($expected, $pageService->determineLanguageId(0));
    }

    public function testEffectiveDefaultLanguageIsTheCmsSettingElseTheLowestLanguage(): void
    {
        $preferences = $this->service(CmsPreferenceService::class);
        self::assertInstanceOf(CmsPreferenceService::class, $preferences);
        $lowest = $this->lowestLanguageId();

        $this->writeCmsDefaultLanguage(null);
        self::assertSame($lowest, $preferences->getEffectiveDefaultLanguageId(), 'Unset: the lowest language');

        $this->writeCmsDefaultLanguage(0);
        self::assertSame($lowest, $preferences->getEffectiveDefaultLanguageId(), 'A stored 0 is no language: the lowest language');

        $this->writeCmsDefaultLanguage(2);
        self::assertSame(2, $preferences->getEffectiveDefaultLanguageId(), 'Set: the CMS setting');
    }

    private function lowestLanguageId(): int
    {
        $languages = $this->service(LanguageRepository::class);
        self::assertInstanceOf(LanguageRepository::class, $languages);

        return $languages->findLowestLiveLanguageId();
    }

    private function determineLanguageIdBody(string $source): string
    {
        self::assertMatchesRegularExpression(
            '/public function determineLanguageId\([^)]*\): int\s*\{/',
            $source
        );
        $start = strpos($source, 'public function determineLanguageId');
        self::assertNotFalse($start);
        $brace = strpos($source, '{', $start);
        self::assertNotFalse($brace);
        $depth = 0;
        for ($i = $brace; $i < strlen($source); ++$i) {
            $char = $source[$i];
            if ($char === '{') {
                ++$depth;
            } elseif ($char === '}') {
                --$depth;
                if ($depth === 0) {
                    return substr($source, $brace, $i - $brace + 1);
                }
            }
        }
        self::fail('Could not isolate determineLanguageId body');
    }
}

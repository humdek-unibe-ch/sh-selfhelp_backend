<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation;

use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\LiveLanguages;
use App\Service\CMS\Translation\TranslationResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract C1 of the translation-fallback work: one chain (the requested language, then the effective default) and one
 * meaning of "missing". There is no step for a value of every language: that is a property or a cell without a language.
 */
final class TranslationResolverTest extends TestCase
{
    /**
     * @param int $effectiveDefault what the preference service resolves (the CMS setting, else the lowest language id)
     */
    private function resolver(int $effectiveDefault = 1, ?LiveLanguages $live = null): TranslationResolver
    {
        return new TranslationResolver($this->preferences($effectiveDefault), $live ?? $this->allLive());
    }

    private function preferences(int $effectiveDefault): CmsPreferenceService
    {
        $preferences = $this->createStub(CmsPreferenceService::class);
        $preferences->method('getEffectiveDefaultLanguageId')->willReturn($effectiveDefault);

        return $preferences;
    }

    private function allLive(): LiveLanguages
    {
        return $this->liveLanguages(range(1, 20));
    }

    /**
     * @param list<int> $liveIds
     */
    private function liveLanguages(array $liveIds): LiveLanguages
    {
        $preferences = $this->createStub(CmsPreferenceService::class);
        $preferences->method('getEffectiveDefaultLanguageId')->willReturn(1);
        $preferences->method('liveLanguageIds')->willReturn($liveIds);

        return new LiveLanguages($preferences);
    }

    // ------------------------------------------------------------------
    // chain()
    // ------------------------------------------------------------------

    public function testChainStartsWithTheRequestedLanguageThenTheEffectiveDefault(): void
    {
        self::assertSame([2, 1], $this->resolver(1)->chain(2));
    }

    public function testChainRemovesTheDuplicateWhenTheRequestedLanguageIsTheDefault(): void
    {
        self::assertSame([1], $this->resolver(1)->chain(1));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function noLanguageRequested(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-4];
    }

    #[DataProvider('noLanguageRequested')]
    public function testARequestedIdBelowOneCountsAsNoLanguage(int $requested): void
    {
        self::assertSame([1], $this->resolver(1)->chain($requested));
    }

    public function testChainNeverContainsAValueWithoutALanguage(): void
    {
        foreach ([0, 1, 2, 3, 9] as $requested) {
            self::assertNotContains(0, $this->resolver(1)->chain($requested), 'requested ' . $requested);
        }
    }

    public function testChainUsesTheEffectiveDefaultThePreferenceServiceResolves(): void
    {
        // CMS setting unset: the preference service answers with the lowest language.
        $preferences = $this->createMock(CmsPreferenceService::class);
        $preferences->method('getEffectiveDefaultLanguageId')->willReturn(1);
        // The raw (nullable) setting is not the resolver's business.
        $preferences->expects(self::never())->method('getDefaultLanguageId');
        $resolver = new TranslationResolver($preferences, $this->allLive());

        self::assertSame([3, 1], $resolver->chain(3));
        self::assertSame(1, $resolver->effectiveDefaultLanguageId());

        // CMS setting set to another language.
        $setting = $this->resolver(4);
        self::assertSame([3, 4], $setting->chain(3));
        self::assertSame(4, $setting->effectiveDefaultLanguageId());
    }

    public function testAnInstallWithoutAnyLanguageHasNoDefaultLinkInTheChain(): void
    {
        // findLowestLiveLanguageId() answers 0 when there is no live language.
        self::assertSame([3], $this->resolver(0)->chain(3));
        self::assertSame([], $this->resolver(0)->chain(0));
    }

    public function testChainDropsAMarkedRequestedLanguage(): void
    {
        self::assertSame(
            [1],
            $this->resolver(1, $this->liveLanguages([1]))->chain(3),
            'A marked request falls to the effective default only.'
        );
    }

    public function testChainForTakesAnEffectiveDefaultTheCallerAlreadyHolds(): void
    {
        self::assertSame([3, 1], TranslationResolver::chainFor(3, 1));
        self::assertSame([1], TranslationResolver::chainFor(1, 1));
        self::assertSame([1], TranslationResolver::chainFor(0, 1));
    }

    // ------------------------------------------------------------------
    // pick()
    // ------------------------------------------------------------------

    public function testPickReturnsTheRequestedLanguageWhenItHasAValue(): void
    {
        self::assertSame('Hallo', $this->resolver(1)->pick([1 => 'Hello', 2 => 'Hallo'], 2));
    }

    public function testPickFallsBackToTheEffectiveDefaultWhenTheRequestedLanguageHasNoValue(): void
    {
        self::assertSame('Hello', $this->resolver(1)->pick([1 => 'Hello'], 2));
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function missingValues(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'spaces' => ['   '];
        yield 'non-breaking space entity' => ['&nbsp;'];
        yield 'empty paragraph' => ['<p></p>'];
        yield 'paragraph with break' => ['<p><br></p>'];
        yield 'paragraph with class' => ['<p class="single-line-paragraph"></p>'];
        yield 'paragraph with a non-breaking space' => ["<p>\u{00A0}</p>"];
    }

    #[DataProvider('missingValues')]
    public function testAMissingRequestedValueFallsThroughToTheDefault(?string $requestedValue): void
    {
        self::assertSame(
            'Hello',
            $this->resolver(1)->pick([2 => $requestedValue, 1 => 'Hello'], 2),
        );
    }

    #[DataProvider('missingValues')]
    public function testIsMissingIsTrueForEveryMissingForm(?string $value): void
    {
        self::assertTrue($this->resolver()->isMissing($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function presentValues(): iterable
    {
        yield 'text' => ['x'];
        yield 'zero' => ['0'];
        yield 'rich text with text' => ['<p>Hi</p>'];
        yield 'image only' => ['<p><img src="a.png"></p>'];
        yield 'json' => ['{"a":1}'];
    }

    #[DataProvider('presentValues')]
    public function testIsMissingIsFalseForRealContent(string $value): void
    {
        self::assertFalse($this->resolver()->isMissing($value));
        self::assertSame($value, $this->resolver(1)->pick([2 => $value, 1 => 'Hello'], 2));
    }

    public function testPickReturnsNullWhenEveryLinkOfTheChainIsMissing(): void
    {
        self::assertNull($this->resolver(1)->pick([], 2));
        self::assertNull($this->resolver(1)->pick([2 => '', 1 => '<p></p>'], 2));
        // A third language is never read: it is not in the chain.
        self::assertNull($this->resolver(1)->pick([4 => 'Bonjour'], 2));
    }

    public function testPickNeverReadsAValueWithoutALanguage(): void
    {
        self::assertSame('Hello', $this->resolver(1)->pick([0 => 'same', 1 => 'Hello'], 2));
        self::assertNull($this->resolver(1)->pick([0 => 'same'], 2));
    }

    public function testPickWhenTheRequestedLanguageIsTheDefaultReadsItOnce(): void
    {
        self::assertSame('Hello', $this->resolver(1)->pick([1 => 'Hello'], 1));
        self::assertNull($this->resolver(1)->pick([1 => ''], 1));
    }

    public function testPickForNoLanguageReadsTheDefault(): void
    {
        self::assertSame('Hello', $this->resolver(1)->pick([1 => 'Hello', 2 => 'Hallo'], 0));
    }

    // ------------------------------------------------------------------
    // the pure helpers readers use in loops
    // ------------------------------------------------------------------

    public function testPickAlongFollowsTheGivenChainInOrder(): void
    {
        $values = [1 => 'one', 2 => 'two', 3 => 'three'];

        self::assertSame('two', TranslationResolver::pickAlong($values, [2, 1]));
        self::assertSame('one', TranslationResolver::pickAlong($values, [5, 1]));
        self::assertNull(TranslationResolver::pickAlong($values, [5, 6]));
        self::assertNull(TranslationResolver::pickAlong($values, []));
    }

    public function testPickEntryAlongJudgesTheContentAndReturnsTheWholeEntry(): void
    {
        $entries = [
            2 => ['content' => '<p></p>'],
            1 => ['content' => 'Hello'],
        ];

        self::assertSame(['content' => 'Hello'], TranslationResolver::pickEntryAlong($entries, [2, 1]));

        $entries[2]['content'] = 'Hallo';
        self::assertSame(['content' => 'Hallo'], TranslationResolver::pickEntryAlong($entries, [2, 1]));

        self::assertNull(TranslationResolver::pickEntryAlong([2 => ['content' => null]], [2, 1]));
    }
}
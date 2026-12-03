<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation;

use App\Entity\Language;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Translation\TranslationResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract C1 of the translation-fallback work: one chain (requested real
 * language, then the language-independent row for data cells, then the
 * effective default) and one meaning of "missing".
 */
final class TranslationResolverTest extends TestCase
{
    /**
     * @param int $effectiveDefault what the preference service resolves (the CMS setting,
     *                              else the lowest real language: never 1)
     */
    private function resolver(int $effectiveDefault = 2): TranslationResolver
    {
        return new TranslationResolver($this->preferences($effectiveDefault));
    }

    private function preferences(int $effectiveDefault): CmsPreferenceService
    {
        $preferences = $this->createStub(CmsPreferenceService::class);
        $preferences->method('getEffectiveDefaultLanguageId')->willReturn($effectiveDefault);

        return $preferences;
    }

    // ------------------------------------------------------------------
    // chain()
    // ------------------------------------------------------------------

    public function testChainStartsWithTheRequestedRealLanguageThenTheEffectiveDefault(): void
    {
        self::assertSame([3, 2], $this->resolver(2)->chain(3));
    }

    public function testChainPutsTheIndependentRowBetweenRequestedAndDefaultWhenAsked(): void
    {
        self::assertSame([3, Language::INDEPENDENT_ID, 2], $this->resolver(2)->chain(3, true));
    }

    public function testChainRemovesTheDuplicateWhenTheRequestedLanguageIsTheDefault(): void
    {
        self::assertSame([2], $this->resolver(2)->chain(2));
        self::assertSame([2, Language::INDEPENDENT_ID], $this->resolver(2)->chain(2, true));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function noRealLanguageRequested(): iterable
    {
        yield 'the independent row itself' => [Language::INDEPENDENT_ID];
        yield 'zero' => [0];
        yield 'negative' => [-4];
    }

    #[DataProvider('noRealLanguageRequested')]
    public function testARequestedIdOfOneOrBelowCountsAsNoLanguage(int $requested): void
    {
        $resolver = $this->resolver(2);

        self::assertSame([2], $resolver->chain($requested));
        self::assertSame([Language::INDEPENDENT_ID, 2], $resolver->chain($requested, true));
    }

    public function testChainNeverContainsTheIndependentRowUnlessAsked(): void
    {
        foreach ([0, 1, 2, 3, 9] as $requested) {
            self::assertNotContains(Language::INDEPENDENT_ID, $this->resolver(2)->chain($requested), 'requested ' . $requested);
        }
    }

    public function testChainUsesTheEffectiveDefaultThePreferenceServiceResolves(): void
    {
        // CMS setting unset: the preference service answers with the lowest real language.
        $preferences = $this->createMock(CmsPreferenceService::class);
        $preferences->method('getEffectiveDefaultLanguageId')->willReturn(2);
        // The raw (nullable) setting is not the resolver's business.
        $preferences->expects(self::never())->method('getDefaultLanguageId');
        $resolver = new TranslationResolver($preferences);

        self::assertSame([3, 2], $resolver->chain(3));
        self::assertSame(2, $resolver->effectiveDefaultLanguageId());

        // CMS setting set to another real language.
        $setting = $this->resolver(4);
        self::assertSame([3, 4], $setting->chain(3));
        self::assertSame(4, $setting->effectiveDefaultLanguageId());
    }

    public function testAnInstallWithoutAnyRealLanguageHasNoDefaultLinkInTheChain(): void
    {
        // findLowestRealLanguageId() answers 0 when there is no real language.
        self::assertSame([3], $this->resolver(0)->chain(3));
        self::assertSame([], $this->resolver(0)->chain(0));
        self::assertSame([Language::INDEPENDENT_ID], $this->resolver(0)->chain(0, true));
    }

    public function testChainForTakesAnEffectiveDefaultTheCallerAlreadyHolds(): void
    {
        self::assertSame([3, Language::INDEPENDENT_ID, 2], TranslationResolver::chainFor(3, 2, true));
        self::assertSame([2], TranslationResolver::chainFor(1, 2));
    }

    // ------------------------------------------------------------------
    // pick()
    // ------------------------------------------------------------------

    public function testPickReturnsTheRequestedLanguageWhenItHasAValue(): void
    {
        self::assertSame('Hallo', $this->resolver(2)->pick([2 => 'Hello', 3 => 'Hallo'], 3));
    }

    public function testPickFallsBackToTheEffectiveDefaultWhenTheRequestedLanguageHasNoValue(): void
    {
        self::assertSame('Hello', $this->resolver(2)->pick([2 => 'Hello'], 3));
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
            $this->resolver(2)->pick([3 => $requestedValue, 2 => 'Hello'], 3),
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
        self::assertSame($value, $this->resolver(2)->pick([3 => $value, 2 => 'Hello'], 3));
    }

    public function testPickReturnsNullWhenEveryLinkOfTheChainIsMissing(): void
    {
        self::assertNull($this->resolver(2)->pick([], 3));
        self::assertNull($this->resolver(2)->pick([3 => '', 2 => '<p></p>'], 3));
        // A third language is never read: it is not in the chain.
        self::assertNull($this->resolver(2)->pick([4 => 'Bonjour'], 3));
    }

    public function testPickDoesNotReadTheIndependentRowByDefault(): void
    {
        self::assertSame('Hello', $this->resolver(2)->pick([Language::INDEPENDENT_ID => 'same', 2 => 'Hello'], 3));
        self::assertNull($this->resolver(2)->pick([Language::INDEPENDENT_ID => 'same'], 3));
    }

    public function testPickReadsTheIndependentRowBeforeTheDefaultWhenAsked(): void
    {
        $values = [Language::INDEPENDENT_ID => 'same', 2 => 'Hello', 3 => 'Hallo'];

        // The requested language still wins.
        self::assertSame('Hallo', $this->resolver(2)->pick($values, 3, true));
        // Missing in the requested language: the independent value comes before the default.
        unset($values[3]);
        self::assertSame('same', $this->resolver(2)->pick($values, 3, true));
        // Missing in the independent row too: the default.
        unset($values[Language::INDEPENDENT_ID]);
        self::assertSame('Hello', $this->resolver(2)->pick($values, 3, true));
    }

    public function testPickWhenTheRequestedLanguageIsTheDefaultReadsItOnce(): void
    {
        self::assertSame('Hello', $this->resolver(2)->pick([2 => 'Hello'], 2));
        self::assertNull($this->resolver(2)->pick([2 => ''], 2));
    }

    public function testPickForNoRealLanguageReadsTheDefault(): void
    {
        self::assertSame('Hello', $this->resolver(2)->pick([2 => 'Hello', 3 => 'Hallo'], Language::INDEPENDENT_ID));
        self::assertSame('Hello', $this->resolver(2)->pick([2 => 'Hello', 3 => 'Hallo'], 0));
    }

    // ------------------------------------------------------------------
    // the pure helpers readers use in loops
    // ------------------------------------------------------------------

    public function testPickAlongFollowsTheGivenChainInOrder(): void
    {
        $values = [2 => 'two', 3 => 'three', 4 => 'four'];

        self::assertSame('three', TranslationResolver::pickAlong($values, [3, 2]));
        self::assertSame('two', TranslationResolver::pickAlong($values, [5, 2]));
        self::assertNull(TranslationResolver::pickAlong($values, [5, 6]));
        self::assertNull(TranslationResolver::pickAlong($values, []));
    }

    public function testPickEntryAlongJudgesTheContentAndReturnsTheWholeEntry(): void
    {
        $entries = [
            3 => ['content' => '<p></p>', 'meta' => '{"x":1}'],
            2 => ['content' => 'Hello', 'meta' => '{"y":2}'],
        ];

        self::assertSame(['content' => 'Hello', 'meta' => '{"y":2}'], TranslationResolver::pickEntryAlong($entries, [3, 2]));

        $entries[3]['content'] = 'Hallo';
        self::assertSame(['content' => 'Hallo', 'meta' => '{"x":1}'], TranslationResolver::pickEntryAlong($entries, [3, 2]));

        self::assertNull(TranslationResolver::pickEntryAlong([3 => ['content' => null, 'meta' => null]], [3, 2]));
    }
}

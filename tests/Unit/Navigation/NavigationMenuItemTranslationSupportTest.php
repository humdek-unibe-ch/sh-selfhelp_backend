<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Navigation;

use App\Navigation\NavigationMenuItemTranslationSupport;
use App\Navigation\NavigationItemTexts;
use App\Repository\LanguageRepository;
use App\Repository\TextRepository;
use App\Service\Text\TextStore;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\LookupService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class NavigationMenuItemTranslationSupportTest extends TestCase
{
    private NavigationMenuItemTranslationSupport $support;

    protected function setUp(): void
    {
        // resolveLabel/resolveText read nothing: the store behind the texts is never reached
        $this->support = new NavigationMenuItemTranslationSupport(
            new NavigationItemTexts(new TextStore($this->createStub(TextRepository::class), new \Symfony\Component\Clock\NativeClock()), $this->createStub(LanguageRepository::class)),
        );
    }

    private const REQUESTED = 2;
    private const DEFAULT = 1;

    /** @return list<int> the chain a reader passes: requested language, then the effective default */
    private function chain(): array
    {
        return TranslationResolver::chainFor(self::REQUESTED, self::DEFAULT);
    }

    public function testResolveLabelPrefersRequestedLanguageThenDefault(): void
    {
        self::assertSame(
            'Legal',
            $this->support->resolveLabel(
                [self::DEFAULT => 'Rechtliches', self::REQUESTED => 'Legal'],
                $this->chain(),
            ),
            'The requested language wins.',
        );

        self::assertSame(
            'Rechtliches',
            $this->support->resolveLabel(
                [self::DEFAULT => 'Rechtliches'],
                $this->chain(),
            ),
            'A label missing in the requested language reads the effective default.',
        );

        self::assertNull($this->support->resolveLabel([], $this->chain()), 'No label along the chain: none (the stored label column is gone).');

    }

    public function testAnEmptyStoredTextFallsThrough(): void
    {
        self::assertSame(
            'Rechtliches',
            $this->support->resolveLabel(
                [self::REQUESTED => '', self::DEFAULT => 'Rechtliches'],
                $this->chain(),
            ),
        );
        self::assertSame(
            'Rechtliches',
            $this->support->resolveLabel(
                [self::REQUESTED => '<p></p>', self::DEFAULT => 'Rechtliches'],
                $this->chain(),
            ),
            'An empty rich-text wrapper counts as missing.',
        );
        self::assertNull($this->support->resolveLabel([self::REQUESTED => '  ', self::DEFAULT => ''], $this->chain()), 'Nothing usable along the chain: no label.');
    }

    public function testResolveTextFollowsTheChain(): void
    {
        self::assertSame(
            'Beschreibung',
            $this->support->resolveText([self::REQUESTED => '', self::DEFAULT => 'Beschreibung'], $this->chain()),
        );
        self::assertSame(
            'Description',
            $this->support->resolveText([self::REQUESTED => 'Description', self::DEFAULT => 'Beschreibung'], $this->chain()),
        );
        self::assertNull($this->support->resolveText([self::REQUESTED => null, self::DEFAULT => null], $this->chain()));
        self::assertNull(
            $this->support->resolveText([3 => 'A third language'], $this->chain()),
            'A language that is not part of the chain never stands in for a menu text.',
        );
    }

    public function testIsTranslatableItemTypeOnlyForGroupAndExternal(): void
    {
        self::assertTrue($this->support->isTranslatableItemType(LookupService::NAVIGATION_ITEM_TYPE_GROUP));
        self::assertTrue($this->support->isTranslatableItemType(LookupService::NAVIGATION_ITEM_TYPE_EXTERNAL_URL));
        self::assertFalse($this->support->isTranslatableItemType(LookupService::NAVIGATION_ITEM_TYPE_PAGE));
    }
}

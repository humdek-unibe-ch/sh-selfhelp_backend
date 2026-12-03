<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Navigation;

use App\Entity\Language;
use App\Navigation\NavigationMenuItemTranslationSupport;
use App\Repository\NavigationMenuItemTranslationRepository;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\LookupService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class NavigationMenuItemTranslationSupportTest extends TestCase
{
    private NavigationMenuItemTranslationSupport $support;

    protected function setUp(): void
    {
        $this->support = new NavigationMenuItemTranslationSupport(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(NavigationMenuItemTranslationRepository::class),
        );
    }

    private const REQUESTED = 3;
    private const DEFAULT = 2;

    /** @return list<int> the chain a reader passes: requested language, then the effective default */
    private function chain(): array
    {
        return TranslationResolver::chainFor(self::REQUESTED, self::DEFAULT);
    }

    public function testResolveLabelPrefersRequestedLanguageThenDefaultThenStored(): void
    {
        self::assertSame(
            'Legal',
            $this->support->resolveLabel(
                [self::DEFAULT => 'Rechtliches', self::REQUESTED => 'Legal'],
                'Fallback',
                $this->chain(),
            ),
            'The requested language wins.',
        );

        self::assertSame(
            'Rechtliches',
            $this->support->resolveLabel(
                [self::DEFAULT => 'Rechtliches'],
                'Fallback',
                $this->chain(),
            ),
            'A label missing in the requested language reads the effective default.',
        );

        self::assertSame(
            'Fallback',
            $this->support->resolveLabel([], 'Fallback', $this->chain()),
            'The item\'s own label is the last step.',
        );

        self::assertNull($this->support->resolveLabel([], null, $this->chain()));
        self::assertNull($this->support->resolveLabel([], '', $this->chain()));
    }

    public function testAnEmptyStoredTextFallsThrough(): void
    {
        self::assertSame(
            'Rechtliches',
            $this->support->resolveLabel(
                [self::REQUESTED => '', self::DEFAULT => 'Rechtliches'],
                'Fallback',
                $this->chain(),
            ),
        );
        self::assertSame(
            'Rechtliches',
            $this->support->resolveLabel(
                [self::REQUESTED => '<p></p>', self::DEFAULT => 'Rechtliches'],
                'Fallback',
                $this->chain(),
            ),
            'An empty rich-text wrapper counts as missing.',
        );
        self::assertSame(
            'Fallback',
            $this->support->resolveLabel([self::REQUESTED => '  ', self::DEFAULT => ''], 'Fallback', $this->chain()),
            'Nothing usable along the chain: the item\'s own label.',
        );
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
            $this->support->resolveText([Language::INDEPENDENT_ID => 'Language independent'], $this->chain()),
            'The language-independent row is not part of the chain of a menu text.',
        );
    }

    public function testIsTranslatableItemTypeOnlyForGroupAndExternal(): void
    {
        self::assertTrue($this->support->isTranslatableItemType(LookupService::NAVIGATION_ITEM_TYPE_GROUP));
        self::assertTrue($this->support->isTranslatableItemType(LookupService::NAVIGATION_ITEM_TYPE_EXTERNAL_URL));
        self::assertFalse($this->support->isTranslatableItemType(LookupService::NAVIGATION_ITEM_TYPE_PAGE));
    }
}

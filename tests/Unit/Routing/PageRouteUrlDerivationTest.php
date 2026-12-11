<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Routing;

use App\Exception\ServiceException;
use App\Service\CMS\Admin\PageRouteService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unit coverage for the create-page auto-route derivation
 * ({@see PageRouteService::buildCanonicalRouteFromUrl()}).
 *
 * Behaviour under test (the fix for "new pages have no active route"): the
 * create-page modal generates a URL pattern, and the backend must turn that URL
 * into a canonical, active `page_route` so the page is reachable immediately. The
 * derivation reads the Symfony `{param}` syntax only: a URL written with the
 * SelfHelp 1 (AltoRouter) tokens is refused with a 400 that names `{param}`.
 */
final class PageRouteUrlDerivationTest extends TestCase
{
    public function testStaticUrlBecomesCanonicalActiveRouteWithNoRequirements(): void
    {
        $route = PageRouteService::buildCanonicalRouteFromUrl('/about-us');

        self::assertNotNull($route);
        self::assertSame('/about-us', $route['path_pattern']);
        self::assertNull($route['requirements']);
        self::assertTrue($route['is_canonical']);
        self::assertTrue($route['is_active']);
        self::assertSame(0, $route['priority']);
    }

    public function testEmptyOrWhitespaceUrlYieldsNoRoute(): void
    {
        self::assertNull(PageRouteService::buildCanonicalRouteFromUrl(''));
        self::assertNull(PageRouteService::buildCanonicalRouteFromUrl('   '));
    }

    public function testParamsNamedNavOrIdGetANumericRequirement(): void
    {
        $route = PageRouteService::buildCanonicalRouteFromUrl('/menu/{nav}');

        self::assertNotNull($route);
        self::assertSame('/menu/{nav}', $route['path_pattern']);
        self::assertSame(['nav' => '\\d+'], $route['requirements']);

        $route = PageRouteService::buildCanonicalRouteFromUrl('/item/{id}');

        self::assertNotNull($route);
        self::assertSame('/item/{id}', $route['path_pattern']);
        self::assertSame(['id' => '\\d+'], $route['requirements']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function selfHelpOneTokens(): iterable
    {
        yield 'integer token' => ['/menu/[i:nav]', '[i:nav]'];
        yield 'integer token named id' => ['/item/[i:id]', '[i:id]'];
        yield 'alpha token' => ['/p/[a:slug]', '[a:slug]'];
        yield 'hex token' => ['/p/[h:hash]', '[h:hash]'];
        yield 'wildcard token' => ['/docs/[*:path]', '[*:path]'];
        yield 'bare name token' => ['/team/[name]', '[name]'];
    }

    #[DataProvider('selfHelpOneTokens')]
    public function testSelfHelpOneTokenIsRefusedWith400NamingTheParamSyntax(string $url, string $token): void
    {
        try {
            PageRouteService::buildCanonicalRouteFromUrl($url);
            self::fail('A URL with a SelfHelp 1 token must be refused.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
            self::assertSame('invalid_route_pattern', $e->getMessage());
            self::assertStringContainsString('{param}', $e->displayText());
            self::assertStringContainsString($token, $e->displayText());
        }
    }

    public function testSymfonyStyleIdParamGetsNumericRequirementByConvention(): void
    {
        // Already-Symfony URL (e.g. wizard / hand-edited): a `*_id` param is
        // numeric by convention so it does not shadow a sibling static route.
        $route = PageRouteService::buildCanonicalRouteFromUrl('/team/{record_id}');

        self::assertNotNull($route);
        self::assertSame('/team/{record_id}', $route['path_pattern']);
        self::assertSame(['record_id' => '\\d+'], $route['requirements']);
    }

    public function testNonIdSymfonyParamKeepsDefaultMatcher(): void
    {
        // A non-id named param keeps Symfony's default `[^/]+` matcher (no
        // explicit requirement emitted).
        $route = PageRouteService::buildCanonicalRouteFromUrl('/blog/{slug}');

        self::assertNotNull($route);
        self::assertSame('/blog/{slug}', $route['path_pattern']);
        self::assertNull($route['requirements']);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Exception\ServiceException;
use App\Service\CMS\Admin\PageRouteService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page route names its parameters `{param}`. The SelfHelp 1 tokens (`[i:id]`, `[a:slug]`, ...) are
 * not read any more: creating a page whose URL carries one is refused with 400 and the message names
 * `{param}`; a route set that carries one is refused the same way; `{id}` works.
 *
 * Task 2026-12-04-sh1-leftovers, P2 acceptance A7. Every row is `qa_`-prefixed and rolled back by the
 * DAMA transaction.
 */
#[Group('admin')]
final class PageRouteParamSyntaxTest extends QaWebTestCase
{
    private const PAGES = '/cms-api/v1/admin/pages';

    public function testAPageUrlWithAnAltoRouterTokenIsRefusedNamingTheParamSyntax(): void
    {
        $admin = $this->loginAsQaAdmin();

        $envelope = $this->jsonRequest('POST', self::PAGES, [
            'keyword' => 'qa_route_token_old',
            'pageAccessTypeCode' => 'web',
            'url' => '/qa-route-token/[i:id]',
        ], $admin);

        $this->assertEnvelope400($envelope);
        self::assertStringContainsString('{param}', json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        self::assertFalse(
            $this->db()->fetchOne('SELECT id FROM pages WHERE keyword = :k', ['k' => 'qa_route_token_old']),
            'The refused create rolled back: no page row.',
        );
    }

    public function testAPageUrlWithTheParamSyntaxCreatesTheRouteWithANumericRequirement(): void
    {
        $admin = $this->loginAsQaAdmin();

        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::PAGES, [
            'keyword' => 'qa_route_token_param',
            'pageAccessTypeCode' => 'web',
            'url' => '/qa-route-token-param/{id}',
        ], $admin), Response::HTTP_CREATED);
        $pageId = self::coerceInt($created['id'] ?? null);

        $route = $this->db()->fetchAssociative(
            'SELECT path_pattern, requirements, is_canonical FROM page_routes WHERE id_pages = :id',
            ['id' => $pageId],
        );
        self::assertIsArray($route);
        self::assertSame('/qa-route-token-param/{id}', $route['path_pattern']);
        self::assertSame(['id' => '\\d+'], json_decode(self::coerceString($route['requirements']), true));
        self::assertSame(1, self::coerceInt($route['is_canonical']));
    }

    public function testARouteSetWithAnAltoRouterTokenIsRefused(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::PAGES, [
            'keyword' => 'qa_route_token_set',
            'pageAccessTypeCode' => 'web',
            'url' => '/qa-route-token-set',
        ], $admin), Response::HTTP_CREATED);
        $pageId = self::coerceInt($created['id'] ?? null);

        try {
            $this->service(PageRouteService::class)->syncRoutes($pageId, [
                ['path_pattern' => '/qa-route-token-set/[a:slug]'],
            ]);
            self::fail('A route pattern with a token must be refused.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
            self::assertSame('invalid_route_pattern', $e->getMessage());
            self::assertStringContainsString('{param}', $e->displayText());
            self::assertStringContainsString('[a:slug]', $e->displayText());
        }

        $patterns = $this->db()->fetchFirstColumn('SELECT path_pattern FROM page_routes WHERE id_pages = :id', ['id' => $pageId]);
        self::assertSame(['/qa-route-token-set'], $patterns, 'The refused set changed nothing.');
    }

    private function db(): Connection
    {
        return $this->service(EntityManagerInterface::class)->getConnection();
    }
}

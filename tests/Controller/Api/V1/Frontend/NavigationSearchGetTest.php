<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class NavigationSearchGetTest extends QaWebTestCase
{
    private const MOBILE_ONLY_KEYWORD = 'qa_search_mobile_only';

    public function testSearchReturnsEmptyForShortQuery(): void
    {
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/search?query=a&language_id=1');
        $data = $this->assertEnvelopeSuccess($envelope);
        self::assertIsArray($data['results'] ?? null);
        self::assertSame([], $data['results']);
    }

    public function testSearchPagesEndpointReturnsArray(): void
    {
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/search/pages?query=home&language_id=1');
        $data = $this->assertEnvelopeSuccess($envelope);
        self::assertIsArray($data['results'] ?? null);
    }

    public function testNavigationStartupIncludesLastVisitedKeys(): void
    {
        $user = $this->loginAsQaAdmin();
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/navigation?language_id=1', null, $user);
        $data = $this->assertEnvelopeSuccess($envelope);
        $startup = $data['startup'] ?? null;
        self::assertIsArray($startup);
        self::assertArrayHasKey('web_user_last_visited_page', $startup);
        self::assertArrayHasKey('mobile_user_last_visited_page', $startup);
    }

    /**
     * A `?platform=mobile` query without `X-Client-Type` is answered as web (fix-1 F1-P1-A2).
     * Observable difference: a mobile-only page is absent from search for web and present with the header.
     */
    public function testPlatformQueryWithoutHeaderSearchesAsWeb(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::MOBILE_ONLY_KEYWORD,
            'pageAccessTypeCode' => 'mobile',
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . self::MOBILE_ONLY_KEYWORD,
        ], $admin), Response::HTTP_CREATED);
        $pageId = $created['id'] ?? null;
        self::assertIsInt($pageId);

        try {
            $queryOnly = $this->assertEnvelopeSuccess(
                $this->jsonRequest(
                    'GET',
                    '/cms-api/v1/search/pages?query=' . self::MOBILE_ONLY_KEYWORD . '&language_id=1&platform=mobile',
                    null,
                    $admin,
                )
            );
            $queryKeywords = $this->resultKeywords($queryOnly['results'] ?? null);
            self::assertNotContains(
                self::MOBILE_ONLY_KEYWORD,
                $queryKeywords,
                '`?platform=mobile` without X-Client-Type must search as web and omit a mobile-only page.',
            );

            $withHeader = $this->assertEnvelopeSuccess(
                $this->jsonRequest(
                    'GET',
                    '/cms-api/v1/search/pages?query=' . self::MOBILE_ONLY_KEYWORD . '&language_id=1',
                    null,
                    $admin,
                    [
                        'HTTP_X-Client-Type' => 'mobile',
                        'HTTP_X-Client-Version' => '0.2.0',
                    ],
                )
            );
            $headerKeywords = $this->resultKeywords($withHeader['results'] ?? null);
            self::assertContains(
                self::MOBILE_ONLY_KEYWORD,
                $headerKeywords,
                'X-Client-Type: mobile must include the mobile-only page in search.',
            );
        } finally {
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $pageId, null, $admin);
        }
    }

    /**
     * @param mixed $results
     *
     * @return list<string>
     */
    private function resultKeywords(mixed $results): array
    {
        self::assertIsArray($results);
        $keywords = [];
        foreach ($results as $hit) {
            if (!is_array($hit)) {
                continue;
            }
            $keyword = $hit['keyword'] ?? null;
            if (is_string($keyword) && $keyword !== '') {
                $keywords[] = $keyword;
            }
        }

        return $keywords;
    }
}

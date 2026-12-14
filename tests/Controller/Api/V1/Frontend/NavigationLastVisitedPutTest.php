<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Page;
use App\Repository\PageRepository;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('integration')]
final class NavigationLastVisitedPutTest extends QaWebTestCase
{
    private const KEYWORD = 'qa_last_visited_page';

    protected function tearDown(): void
    {
        $admin = $this->loginAsQaAdmin();
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);
        $page = $pageRepo->findOneBy(['keyword' => self::KEYWORD]);
        if ($page instanceof Page) {
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $page->getId(), null, $admin);
        }

        parent::tearDown();
    }

    public function testAuthenticatedUserCanRecordLastVisitedPage(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::KEYWORD,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . self::KEYWORD,
        ], $admin);
        $pageData = $this->assertEnvelopeSuccess($created, Response::HTTP_CREATED);
        $pageId = $pageData['id'] ?? null;
        self::assertIsInt($pageId);

        $put = $this->jsonRequest('PUT', '/cms-api/v1/navigation/last-visited', [
            'page_id' => $pageId,
            'keyword' => self::KEYWORD,
            'url' => '/' . self::KEYWORD,
        ], $admin, ['HTTP_X-Client-Type' => 'web']);

        $recorded = $this->assertEnvelopeSuccess($put, Response::HTTP_OK);
        self::assertSame($pageId, $recorded['page_id'] ?? null);

        $navigation = $this->jsonRequest('GET', '/cms-api/v1/navigation?language_id=1', null, $admin);
        $payload = $this->assertEnvelopeSuccess($navigation);
        $startup = $payload['startup'] ?? null;
        self::assertIsArray($startup);
        $lastVisited = $startup['web_user_last_visited_page'] ?? null;
        self::assertIsArray($lastVisited);
        self::assertSame($pageId, $lastVisited['id'] ?? null);
    }

    public function testGuestCannotRecordLastVisitedPage(): void
    {
        $envelope = $this->jsonRequest('PUT', '/cms-api/v1/navigation/last-visited', [
            'page_id' => 1,
        ], null);
        $this->assertEnvelope401($envelope);
    }

    /**
     * A `?platform=mobile` query without `X-Client-Type` is stored as web (fix-1 F1-P1-A2).
     */
    public function testPlatformQueryWithoutHeaderIsStoredAsWeb(): void
    {
        $admin = $this->loginAsQaAdmin();
        $pageId = $this->createPage(self::KEYWORD, $admin);

        $put = $this->jsonRequest(
            'PUT',
            '/cms-api/v1/navigation/last-visited?platform=mobile',
            [
                'page_id' => $pageId,
                'keyword' => self::KEYWORD,
                'url' => '/' . self::KEYWORD,
            ],
            $admin,
        );

        $recorded = $this->assertEnvelopeSuccess($put, Response::HTTP_OK);
        self::assertSame('web', $recorded['platform'] ?? null, '`?platform=mobile` without the header must store web');
        self::assertTrue($recorded['recorded'] ?? null);

        $navigation = $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', '/cms-api/v1/navigation?language_id=1', null, $admin)
        );
        $startup = $navigation['startup'] ?? null;
        self::assertIsArray($startup);
        $webLast = $startup['web_user_last_visited_page'] ?? null;
        self::assertIsArray($webLast);
        self::assertSame($pageId, $webLast['id'] ?? null);
        self::assertNull($startup['mobile_user_last_visited_page'] ?? null, 'must not write the mobile last-visited slot');
    }

    /**
     * The web client reports every page it renders. A page the caller may open that is not public-navigable
     * (settings kind; here `tpfwb-cms-preferences`) is not a place to resume: the call succeeds with
     * `recorded: false` and the stored last-visited page is unchanged (decided 2026-12-01; the 403 it used to answer
     * failed the least-privilege walk). `qa-feedback` is content and must remain recordable.
     */
    public function testAPageTheCallerMayOpenButNotNavigateIsAcceptedButNotRecorded(): void
    {
        $admin = $this->loginAsQaAdmin();
        $pageId = $this->createPage(self::KEYWORD, $admin);
        $first = $this->jsonRequest('PUT', '/cms-api/v1/navigation/last-visited', ['page_id' => $pageId], $admin, ['HTTP_X-Client-Type' => 'web']);
        self::assertTrue($this->assertEnvelopeSuccess($first)['recorded'] ?? null);

        $put = $this->jsonRequest('PUT', '/cms-api/v1/navigation/last-visited', [
            'page_id' => $this->pageId('tpfwb-cms-preferences'),
        ], $admin, ['HTTP_X-Client-Type' => 'web']);

        $answer = $this->assertEnvelopeSuccess($put);
        self::assertFalse($answer['recorded'] ?? null, 'a settings page is not stored as last visited');
        $navigation = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/navigation?language_id=1', null, $admin));
        $startup = $navigation['startup'] ?? null;
        self::assertIsArray($startup);
        $lastVisited = $startup['web_user_last_visited_page'] ?? null;
        self::assertIsArray($lastVisited);
        self::assertSame($pageId, $lastVisited['id'] ?? null, 'the content page stays the last visited page');
    }

    /** A page the caller may not see (the CMS preferences page, for a participant) is still refused. */
    public function testAPageTheCallerMayNotSeeIsRefused(): void
    {
        $user = $this->loginAsQaUser();

        $put = $this->jsonRequest('PUT', '/cms-api/v1/navigation/last-visited', ['page_id' => $this->pageId('tpfwb-cms-preferences')], $user, ['HTTP_X-Client-Type' => 'web']);

        $this->assertEnvelope403($put);
    }

    private function pageId(string $keyword): int
    {
        /** @var PageRepository $pageRepo */
        $pageRepo = self::getContainer()->get(PageRepository::class);
        $page = $pageRepo->findOneBy(['keyword' => $keyword]);
        self::assertInstanceOf(Page::class, $page, "the seeded page $keyword exists");

        return (int) $page->getId();
    }

    private function createPage(string $keyword, string $adminToken): int
    {
        $created = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => $keyword,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB,
            'headless' => false,
            'openAccess' => true,
            'url' => '/' . $keyword,
        ], $adminToken);
        $pageId = $this->assertEnvelopeSuccess($created, Response::HTTP_CREATED)['id'] ?? null;
        self::assertIsInt($pageId);

        return $pageId;
    }
}

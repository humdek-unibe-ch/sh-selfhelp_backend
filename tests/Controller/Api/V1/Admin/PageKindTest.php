<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\PageType;
use App\Service\JSON\JsonSchemaValidationService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\Response;

/**
 * Page type kinds (F35): delete refusal, list flags, and create always uses content.
 */
#[PhpUnitGroup('security')]
final class PageKindTest extends QaWebTestCase
{
    private const SETTINGS_KEYWORDS = [
        'tpfwb-cms-preferences',
        'tpfwb-global-values',
        'tpfwb-global-css',
        'tpfwb-mail-config',
        'tpfwb-mobile-config',
        'tpfwb-activity-tracking',
    ];

    public function testSettingsAndSystemPagesRefuseDeleteAsAdmin(): void
    {
        $admin = $this->loginAsQaAdmin();
        $em = $this->service(EntityManagerInterface::class);
        $db = $em->getConnection();

        foreach (['tpfwb-mail-config', 'tpfwb-cms-preferences'] as $keyword) {
            $pageId = self::coerceInt($db->fetchOne('SELECT id FROM pages WHERE keyword = :k AND deleted_at IS NULL', ['k' => $keyword]));
            self::assertGreaterThan(0, $pageId, "Missing settings page {$keyword}");

            $this->assertEnvelope403(
                $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $pageId, null, $admin),
            );
            self::assertNotFalse(
                $db->fetchOne('SELECT id FROM pages WHERE id = :id AND deleted_at IS NULL', ['id' => $pageId]),
                "{$keyword} must stay live after a refused delete",
            );
        }

        $loginId = self::coerceInt($db->fetchOne(
            "SELECT p.id FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types AND pt.kind = 'system'
             WHERE p.keyword = 'login' AND p.deleted_at IS NULL",
        ));
        self::assertGreaterThan(0, $loginId);
        $this->assertEnvelope403(
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $loginId, null, $admin),
        );

        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
                'keyword' => 'qa_kind_delete_ok',
                'pageAccessTypeCode' => 'web',
                'url' => '/qa-kind-delete-ok',
            ], $admin),
            Response::HTTP_CREATED,
        );
        $contentId = self::coerceInt($created['id'] ?? null);
        $this->assertEnvelopeSuccess(
            $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $contentId, null, $admin),
        );
    }

    public function testAdminPageListCarriesIsSystemAndIsSettings(): void
    {
        $admin = $this->loginAsQaAdmin();
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/admin/pages', null, $admin);
        $pages = $this->assertEnvelopeSuccess($envelope);

        $raw = json_decode((string) $this->client->getResponse()->getContent());
        self::assertIsObject($raw);
        $errors = $this->service(JsonSchemaValidationService::class)->validate($raw, 'responses/common/_admin_page_definition');
        self::assertSame([], $errors, "Admin pages list failed schema:\n" . implode("\n", $errors));

        $byKeyword = [];
        foreach ($pages as $page) {
            self::assertIsArray($page);
            self::assertArrayHasKey('is_system', $page);
            self::assertArrayHasKey('is_settings', $page);
            self::assertIsBool($page['is_system']);
            self::assertIsBool($page['is_settings']);
            self::assertFalse($page['is_system'] && $page['is_settings'], 'A page cannot be both system and settings');
            $keyword = $page['keyword'] ?? null;
            if (is_string($keyword)) {
                $byKeyword[$keyword] = $page;
            }
        }

        foreach (self::SETTINGS_KEYWORDS as $keyword) {
            self::assertArrayHasKey($keyword, $byKeyword);
            self::assertTrue($byKeyword[$keyword]['is_settings'], "{$keyword} must be is_settings");
            self::assertFalse($byKeyword[$keyword]['is_system'], "{$keyword} must not be is_system");
        }

        foreach (['login', 'home', 'missing', 'privacy', 'register'] as $keyword) {
            self::assertArrayHasKey($keyword, $byKeyword);
            self::assertTrue($byKeyword[$keyword]['is_system'], "{$keyword} must be is_system");
            self::assertFalse($byKeyword[$keyword]['is_settings'], "{$keyword} must not be is_settings");
        }

        $em = $this->service(EntityManagerInterface::class);
        $expectedSystem = self::coerceInt($em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM pages p
             JOIN page_types pt ON pt.id = p.id_page_types AND pt.kind = 'system'
             WHERE p.deleted_at IS NULL",
        ));
        $systemCount = count(array_filter($byKeyword, static fn (array $p): bool => $p['is_system'] === true));
        self::assertSame($expectedSystem, $systemCount, 'is_system matches every page of kind system');
        $settingsCount = count(array_filter($byKeyword, static fn (array $p): bool => $p['is_settings'] === true));
        self::assertSame(count(self::SETTINGS_KEYWORDS), $settingsCount, 'Exactly the settings pages of SETTINGS_KEYWORDS');
    }

    public function testNewPageIsAlwaysContentType(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
                'keyword' => 'qa_kind_create_content',
                'pageAccessTypeCode' => 'web',
                'url' => '/qa-kind-create-content',
            ], $admin),
            Response::HTTP_CREATED,
        );
        $pageId = self::coerceInt($created['id'] ?? null);

        $em = $this->service(EntityManagerInterface::class);
        $typeName = $em->getConnection()->fetchOne(
            'SELECT pt.name FROM pages p JOIN page_types pt ON pt.id = p.id_page_types WHERE p.id = :id',
            ['id' => $pageId],
        );
        self::assertSame(PageType::CONTENT, $typeName);

        $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $pageId, null, $admin);
    }

    /**
     * A caller with `admin.page.delete` but no delete grant on a settings page
     * gets the same refusal as on a content page without that grant (grant check
     * first; the kind refusal is never reached).
     */
    public function testNoGrantDeleteOnSettingsPageMatchesContentPageWithoutGrant(): void
    {
        $admin = $this->loginAsQaAdmin();
        $deleter = $this->loginAs(QaBaselineFixture::QA_PAGE_DELETE_EMAIL);
        $em = $this->service(EntityManagerInterface::class);
        $db = $em->getConnection();

        $content = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
                'keyword' => 'qa_kind_nogrant_content',
                'pageAccessTypeCode' => 'web',
                'url' => '/qa-kind-nogrant-content',
            ], $admin),
            Response::HTTP_CREATED,
        );
        $contentId = self::coerceInt($content['id'] ?? null);

        $mailId = self::coerceInt($db->fetchOne(
            "SELECT id FROM pages WHERE keyword = 'tpfwb-mail-config' AND deleted_at IS NULL",
        ));
        self::assertGreaterThan(0, $mailId);

        $contentRefused = $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $contentId, null, $deleter);
        $settingsRefused = $this->jsonRequest('DELETE', '/cms-api/v1/admin/pages/' . $mailId, null, $deleter);

        self::assertSame($contentRefused['status'] ?? null, $settingsRefused['status'] ?? null);
        self::assertSame($contentRefused['error'] ?? null, $settingsRefused['error'] ?? null);
        self::assertSame(Response::HTTP_FORBIDDEN, $settingsRefused['status'] ?? null);

        self::assertNotFalse(
            $db->fetchOne('SELECT id FROM pages WHERE id = :id AND deleted_at IS NULL', ['id' => $mailId]),
            'tpfwb-mail-config must stay live after a no-grant delete',
        );
        self::assertNotFalse(
            $db->fetchOne('SELECT id FROM pages WHERE id = :id AND deleted_at IS NULL', ['id' => $contentId]),
            'Content page without grant must stay live',
        );
    }
}

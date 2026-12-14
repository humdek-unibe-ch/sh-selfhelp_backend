<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Group;
use App\Entity\Page;
use App\Entity\User;
use App\Repository\AclRepository;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\JSON\JsonSchemaValidationService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * ACL page rows carry both kind flags (F35 / P1-A5): `is_system` and `is_settings`
 * from `page_types.kind`, on the user path (`get_user_acl`) and the admin path
 * (`getFullAccessToAllPages`). Route `GET /cms-api/v1/pages` validates against
 * `responses/common/_acl_page_definition` (settings pages are filtered out of
 * that public list; their flags are asserted on the repository rows).
 */
#[PhpUnitGroup('security')]
final class AclRepositoryKindFlagsTest extends QaWebTestCase
{
    private AclRepository $repository;
    private PageSectionFactory $pages;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->repository = $this->service(AclRepository::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    public function testUserAndAdminAclRowsCarryBothKindFlags(): void
    {
        $settings = $this->pageByKeyword('tpfwb-cms-preferences');
        $system = $this->pageByKeyword('login');
        $content = $this->pages->createPage('qa_acl_kind_flags_content', openAccess: false);

        $subject = $this->subjectGroup();
        // Seeded pages may already carry subject select; only grant when missing.
        $this->ensureGroupSelect($settings, $subject);
        $this->ensureGroupSelect($system, $subject);
        $this->ensureGroupSelect($content, $subject);

        $member = $this->user(QaBaselineFixture::QA_USER_EMAIL);
        $userRows = $this->byKeyword(
            $this->repository->getUserAcl((int) $member->getId(), -1),
        );
        $this->assertKindFlags($userRows, 'get_user_acl');

        $admin = $this->user(QaBaselineFixture::QA_ADMIN_EMAIL);
        $adminRows = $this->byKeyword(
            $this->repository->getFullAccessToAllPages((int) $admin->getId()),
        );
        $this->assertKindFlags($adminRows, 'getFullAccessToAllPages');

        // Public page list uses the ACL schema; settings pages are not listed there.
        $token = $this->loginAs(QaBaselineFixture::QA_USER_EMAIL);
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/pages', null, $token);
        $this->assertEnvelopeSuccess($envelope);

        $raw = json_decode((string) $this->client->getResponse()->getContent());
        self::assertIsObject($raw);
        $errors = $this->service(JsonSchemaValidationService::class)
            ->validate($raw, 'responses/common/_acl_page_definition');
        self::assertSame([], $errors, "GET /cms-api/v1/pages failed ACL schema:\n" . implode("\n", $errors));

        $data = $envelope['data'] ?? null;
        self::assertIsArray($data);
        $listed = $this->flattenKeywords(array_values($data));
        self::assertContains('login', $listed);
        self::assertContains('qa_acl_kind_flags_content', $listed);
        self::assertNotContains('tpfwb-cms-preferences', $listed, 'Settings pages stay out of the public page list');
    }

    /**
     * @param array<string, array<string, mixed>> $byKeyword
     */
    private function assertKindFlags(array $byKeyword, string $path): void
    {
        self::assertArrayHasKey('tpfwb-cms-preferences', $byKeyword, "{$path}: settings page row missing");
        self::assertSame(1, $this->flag($byKeyword['tpfwb-cms-preferences'], 'is_settings'), "{$path}: settings is_settings");
        self::assertSame(0, $this->flag($byKeyword['tpfwb-cms-preferences'], 'is_system'), "{$path}: settings is_system");

        self::assertArrayHasKey('login', $byKeyword, "{$path}: system page row missing");
        self::assertSame(1, $this->flag($byKeyword['login'], 'is_system'), "{$path}: login is_system");
        self::assertSame(0, $this->flag($byKeyword['login'], 'is_settings'), "{$path}: login is_settings");

        self::assertArrayHasKey('qa_acl_kind_flags_content', $byKeyword, "{$path}: content page row missing");
        self::assertSame(0, $this->flag($byKeyword['qa_acl_kind_flags_content'], 'is_system'), "{$path}: content is_system");
        self::assertSame(0, $this->flag($byKeyword['qa_acl_kind_flags_content'], 'is_settings'), "{$path}: content is_settings");
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function byKeyword(array $rows): array
    {
        $byKeyword = [];
        foreach ($rows as $row) {
            $keyword = $row['keyword'] ?? null;
            if (is_string($keyword)) {
                $byKeyword[$keyword] = $row;
            }
        }

        return $byKeyword;
    }

    /** @param array<string, mixed> $row */
    private function flag(array $row, string $key): int
    {
        self::assertArrayHasKey($key, $row);

        return $this->coerceInt($row[$key] ?? null);
    }

    /**
     * @param list<mixed> $nodes
     * @return list<string>
     */
    private function flattenKeywords(array $nodes): array
    {
        $keywords = [];
        $walk = function (mixed $items) use (&$walk, &$keywords): void {
            if (!is_array($items)) {
                return;
            }
            foreach ($items as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (is_string($node['keyword'] ?? null)) {
                    $keywords[] = $node['keyword'];
                }
                $walk($node['children'] ?? null);
            }
        };
        $walk($nodes);

        return $keywords;
    }

    private function ensureGroupSelect(Page $page, Group $group): void
    {
        $exists = $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM page_acl_groups WHERE id_pages = :p AND id_groups = :g',
            ['p' => $page->getId(), 'g' => $group->getId()],
        );
        if ($exists) {
            $this->pages->invalidatePageScopedCaches();

            return;
        }
        $this->pages->grantGroupAcl($page, $group);
    }

    private function pageByKeyword(string $keyword): Page
    {
        $page = $this->em->getRepository(Page::class)->findOneBy(['keyword' => $keyword]);
        self::assertInstanceOf(Page::class, $page, "Missing page {$keyword}. Run: composer test:reset-db");

        return $page;
    }

    private function subjectGroup(): Group
    {
        $group = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $group, 'The seeded "subject" group must exist.');

        return $group;
    }

    private function user(string $email): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user, "{$email} must be seeded. Run: composer test:reset-db");

        return $user;
    }
}

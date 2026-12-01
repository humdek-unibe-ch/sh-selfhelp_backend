<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Group;
use App\Entity\User;
use App\Repository\AclRepository;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaKernelTestCase;

/**
 * Integration coverage for {@see AclRepository::getUserAcl()} — the
 * `get_user_acl` stored-procedure wrapper behind {@see ACLService} (plan
 * Phase 9: repository integration tests).
 *
 * Each test uses a fresh qa page (a never-before-seen auto-increment id), so the
 * Redis-backed permissions cache cannot leak a previous run's result and the
 * stored-procedure output is what is asserted.
 */
final class AclRepositoryTest extends QaKernelTestCase
{
    private AclRepository $repository;
    private PageSectionFactory $pages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->service(AclRepository::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    public function testGetUserAclForGrantedPageReturnsSelectFlag(): void
    {
        $user = $this->user(QaBaselineFixture::QA_USER_EMAIL);
        $page = $this->pages->createPage('qa_acl_repo_granted', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup());

        $acl = $this->repository->getUserAcl((int) $user->getId(), (int) $page->getId());

        self::assertNotEmpty($acl, 'A group member must receive an ACL row for the granted page.');
        self::assertArrayHasKey('acl_select', $acl[0]);
        self::assertSame(1, $this->coerceInt($acl[0]['acl_select']), 'The granted select flag must be set.');
        self::assertArrayNotHasKey('acl_insert', $acl[0], 'get_user_acl returns no insert column (F03).');
        self::assertArrayNotHasKey('acl_update', $acl[0]);
        self::assertArrayNotHasKey('acl_delete', $acl[0]);
    }

    public function testGetUserAclDeniesNonMember(): void
    {
        $guest = $this->user(QaBaselineFixture::QA_GUEST_EMAIL);
        $page = $this->pages->createPage('qa_acl_repo_denied', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup());

        self::assertSame(
            [],
            $this->repository->getUserAcl((int) $guest->getId(), (int) $page->getId()),
            'A non-member (qa.guest is not in subject) must get no ACL row for a non-open page.',
        );
    }

    /**
     * A page that is marked deleted is gone for the menus, the search and the lists (rule 5.6c): the access list the
     * menus are built from has no row for it, for a group member, for a visitor of an open page and for the admin.
     */
    public function testAMarkedPageIsLeftOutOfEveryAccessList(): void
    {
        $member = $this->user(QaBaselineFixture::QA_USER_EMAIL);
        $guest = $this->user(QaBaselineFixture::QA_GUEST_EMAIL);
        $admin = $this->user(QaBaselineFixture::QA_ADMIN_EMAIL);
        $granted = $this->pages->createPage('qa_acl_repo_marked_granted', openAccess: false);
        $this->pages->grantGroupAcl($granted, $this->subjectGroup());
        $open = $this->pages->createPage('qa_acl_repo_marked_open', openAccess: true);
        $stays = $this->pages->createPage('qa_acl_repo_not_marked', openAccess: true);
        $this->em->getConnection()->executeStatement(
            'UPDATE pages SET deleted_at = NOW() WHERE id IN (:granted, :open)',
            ['granted' => $granted->getId(), 'open' => $open->getId()],
        );

        self::assertSame([], $this->repository->getUserAcl((int) $member->getId(), (int) $granted->getId()), 'A marked page gives its group no ACL row.');
        self::assertSame([], $this->repository->getUserAcl((int) $guest->getId(), (int) $open->getId()), 'A marked open page is no longer open to a visitor.');
        self::assertNotEmpty($this->repository->getUserAcl((int) $guest->getId(), (int) $stays->getId()), 'A page that is not marked stays open.');

        $adminPageIds = array_map(
            fn (array $row): int => $this->coerceInt($row['id_pages'] ?? null),
            $this->repository->getFullAccessToAllPages((int) $admin->getId()),
        );
        self::assertNotContains((int) $granted->getId(), $adminPageIds, 'The admin list leaves a marked page out.');
        self::assertNotContains((int) $open->getId(), $adminPageIds);
        self::assertContains((int) $stays->getId(), $adminPageIds);
    }

    public function testRepeatedReadsAreStable(): void
    {
        $user = $this->user(QaBaselineFixture::QA_USER_EMAIL);
        $page = $this->pages->createPage('qa_acl_repo_stable', openAccess: false);
        $this->pages->grantGroupAcl($page, $this->subjectGroup());

        self::assertSame(
            $this->repository->getUserAcl((int) $user->getId(), (int) $page->getId()),
            $this->repository->getUserAcl((int) $user->getId(), (int) $page->getId()),
            'Repeated reads (cache hit) must return identical ACL data.',
        );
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

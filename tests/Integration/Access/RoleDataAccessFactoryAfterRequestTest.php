<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Access;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Page;
use App\Entity\RoleDataAccess;
use App\Entity\User;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * F160: a grant made with {@see RoleDataAccessFactory} after the test made requests through the client. The test
 * kernel is rebooted between requests, so the services of the new container hold a second entity manager; the factory
 * must read its lookup through its own manager, or the flush stops with "A new entity was found through the
 * relationship RoleDataAccess#resourceType". The page is published first (as the form-list test that found it does).
 */
#[PhpUnitGroup('security')]
final class RoleDataAccessFactoryAfterRequestTest extends QaWebTestCase
{
    public function testAGrantMadeAfterPublishingAndAfterRequestsIsStored(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $page = $em->getRepository(Page::class)->findOneBy(['keyword' => 'home']);
        self::assertInstanceOf(Page::class, $page);
        $admin = $em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);

        $tokens = $this->service(TokenStorageInterface::class);
        $tokens->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        try {
            $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        } finally {
            $tokens->setToken(null);
        }

        // Two requests: the kernel boots a new container, so this test's entity manager is no longer the one the
        // container's services use.
        $this->jsonRequest('GET', '/cms-api/v1/pages/by-keyword/home', null, null);
        $this->loginAsQaUser();
        self::assertNotSame($em, $this->service(EntityManagerInterface::class), 'The premise: a second entity manager after the requests.');

        $role = (new RoleFactory($em))->createRole('qa_f160_role');
        $grant = (new RoleDataAccessFactory(
            $em,
            $this->service(LookupService::class),
            $this->service(DataAccessSecurityService::class),
        ))->grantPageAccess($role, (int) $page->getId(), DataAccessSecurityService::PERMISSION_UPDATE);

        self::assertNotNull($grant->getId());
        $stored = $em->getRepository(RoleDataAccess::class)->find($grant->getId());
        self::assertInstanceOf(RoleDataAccess::class, $stored);
        self::assertSame((int) $role->getId(), $stored->getIdRoles(), 'F80: the ids come from the associations, also on a grant made in this request.');
        self::assertSame((int) $page->getId(), $stored->getResourceId());
    }
}

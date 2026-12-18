<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Plugin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Permission;
use App\Entity\User;
use App\Plugin\Access\PluginCallerInterface;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * C33, the caller of a plugin endpoint: who is signed in, and whether they hold one of the plugin's own
 * permissions, so a plugin draws only the buttons whose route will answer. The QA items plugin
 * ({@see QaItemPluginFixture}) declares `qa_plugin.items.*`.
 */
#[PhpUnitGroup('security')]
final class PluginCallerTest extends QaKernelTestCase
{
    private PluginCallerInterface $caller;
    private PluginCacheInvalidator $invalidator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->caller = $this->service(PluginCallerInterface::class);
        $this->invalidator = $this->service(PluginCacheInvalidator::class);
        QaItemPluginFixture::install($this->em, $this->service(PluginCatalogueSynchronizer::class), $this->invalidator);
    }

    protected function tearDown(): void
    {
        $this->signInAs(null);
        QaItemPluginFixture::forgetCaches($this->service(CacheService::class), $this->invalidator);
        parent::tearDown();
    }

    public function testAVisitorIsNobodyAndHoldsNothing(): void
    {
        $this->signInAs(null);

        self::assertNull($this->caller->userId());
        self::assertNull($this->caller->userPublicId());
        self::assertFalse($this->caller->holds(QaItemPluginFixture::PLUGIN_ID, QaItemPluginFixture::PERMISSION_READ));
    }

    public function testTheCallersPublicId(): void
    {
        $this->signInAs(null);
        self::assertNull($this->caller->userPublicId());

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $this->signInAs((int) $user->getId());
        self::assertSame($user->getPublicId(), $this->caller->userPublicId());
    }

    public function testAUserHoldsThePluginPermissionsOfTheirRolesOnly(): void
    {
        $access = new RoleDataAccessFactory($this->em, $this->service(LookupService::class), $this->service(DataAccessSecurityService::class));
        $role = $access->createRole('qa_p33_items_editor');
        $permission = $this->em->getRepository(Permission::class)->findOneBy(['name' => QaItemPluginFixture::PERMISSION_UPDATE]);
        self::assertInstanceOf(Permission::class, $permission);
        $role->addPermission($permission);
        $this->em->flush();
        $users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
        $user = (int) $users->createUser('qa.p33.editor@tpfwb.test', 'QA P33', roles: [$role])->getId();

        $this->signInAs($user);

        self::assertSame($user, $this->caller->userId());
        self::assertTrue($this->caller->holds(QaItemPluginFixture::PLUGIN_ID, QaItemPluginFixture::PERMISSION_UPDATE));
        self::assertFalse($this->caller->holds(QaItemPluginFixture::PLUGIN_ID, QaItemPluginFixture::PERMISSION_DELETE));
    }

    public function testTheSuperuserHoldsEveryPluginPermission(): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->signInAs((int) $admin->getId());

        self::assertTrue($this->caller->holds(QaItemPluginFixture::PLUGIN_ID, QaItemPluginFixture::PERMISSION_DELETE));
    }

    public function testAVisitorsTimezoneIsTheCmsDefaultOrUtc(): void
    {
        $this->signInAs(null);

        $expected = $this->service(\App\Service\CMS\CmsPreferenceService::class)->getDefaultTimezone()?->getLookupCode() ?? 'UTC';
        self::assertSame($expected, $this->caller->timezone()->getName());
    }

    public function testAPermissionThePluginDoesNotDeclareIsAProgrammingError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->caller->holds(QaItemPluginFixture::PLUGIN_ID, 'admin.page.read');
    }

    private function signInAs(?int $userId): void
    {
        $tokens = $this->service(TokenStorageInterface::class);
        if ($userId === null) {
            $tokens->setToken(null);
        } else {
            $user = $this->em->getRepository(User::class)->find($userId);
            self::assertInstanceOf(User::class, $user);
            $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }
        $this->service(UserContextService::class)->reset();
    }
}

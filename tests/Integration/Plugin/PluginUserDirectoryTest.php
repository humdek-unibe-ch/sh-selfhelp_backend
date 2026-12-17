<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Plugin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Plugin\Users\PluginUserDirectoryInterface;
use App\Service\Auth\UserContextService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * C34, who a user id is: the name for every user found, the email only for a caller who holds
 * `admin.user.read` (or is the superuser), unknown ids left out.
 */
#[PhpUnitGroup('security')]
final class PluginUserDirectoryTest extends QaKernelTestCase
{
    private PluginUserDirectoryInterface $directory;
    private int $author;
    private int $nameless;
    private int $reader;
    private int $outsider;
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = $this->service(PluginUserDirectoryInterface::class);

        $users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(\Psr\Clock\ClockInterface::class));
        $roles = new RoleFactory($this->em);
        $readerRole = $roles->grantPermission($roles->createRole('qa_p34_user_reader'), 'admin.user.read');

        $this->author = (int) $users->createUser('qa.p34.author@tpfwb.test', 'QA P34 Author')->getId();
        $nameless = $users->createUser('qa.p34.nameless@tpfwb.test', 'QA P34 Nameless');
        $nameless->setName(null);
        $this->em->flush();
        $this->nameless = (int) $nameless->getId();
        $this->reader = (int) $users->createUser('qa.p34.reader@tpfwb.test', 'QA P34 Reader', roles: [$readerRole])->getId();
        $this->outsider = (int) $users->createUser('qa.p34.outsider@tpfwb.test', 'QA P34 Outsider')->getId();

        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->adminId = (int) $admin->getId();
    }

    protected function tearDown(): void
    {
        $this->signInAs(null);
        parent::tearDown();
    }

    public function testACallerWhoMayReadUsersGetsNameAndEmail(): void
    {
        $this->signInAs($this->reader);

        self::assertSame(
            [$this->author => ['id' => $this->author, 'name' => 'QA P34 Author', 'email' => 'qa.p34.author@tpfwb.test']],
            $this->directory->describe([$this->author]),
        );
    }

    public function testTheSuperuserGetsNameAndEmail(): void
    {
        $this->signInAs($this->adminId);

        self::assertSame('qa.p34.author@tpfwb.test', $this->directory->describe([$this->author])[$this->author]['email'] ?? null);
    }

    public function testACallerWithoutTheUserReadPermissionGetsTheNameButNoEmail(): void
    {
        $this->signInAs($this->outsider);

        self::assertSame(
            [$this->author => ['id' => $this->author, 'name' => 'QA P34 Author', 'email' => null]],
            $this->directory->describe([$this->author]),
        );
    }

    public function testAVisitorGetsTheNameButNoEmail(): void
    {
        $this->signInAs(null);

        self::assertSame(
            [$this->author => ['id' => $this->author, 'name' => 'QA P34 Author', 'email' => null]],
            $this->directory->describe([$this->author]),
        );
    }

    public function testUnknownNonPositiveAndDuplicateIdsAreLeftOutOrMergedAndOneEntryPerUserIsReturned(): void
    {
        $this->signInAs($this->reader);

        $people = $this->directory->describe([$this->author, $this->author, 0, -4, 2_000_000_000, $this->outsider]);

        self::assertSame([$this->author, $this->outsider], array_keys($people));
        self::assertSame($this->outsider, $people[$this->outsider]['id']);
    }

    public function testAUserWithoutANameHasAnEmptyName(): void
    {
        $this->signInAs($this->outsider);

        self::assertSame('', $this->directory->describe([$this->nameless])[$this->nameless]['name'] ?? null);
    }

    public function testNoIdsGiveNoPeople(): void
    {
        self::assertSame([], $this->directory->describe([]));
        self::assertSame([], $this->directory->describe([0, -1]));
    }

    public function testMoreThanTheCapOfIdsIsAProgrammingError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->directory->describe(range(1, PluginUserDirectoryInterface::MAX_IDS + 1));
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

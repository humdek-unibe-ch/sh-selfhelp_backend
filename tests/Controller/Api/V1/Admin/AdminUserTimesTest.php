<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The admin user list sorts by registration time and carries the public id and the times (D314).
 */
final class AdminUserTimesTest extends QaWebTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();
    }

    public function testSortByCreatedAt(): void
    {
        static::mockTime('2027-03-01 10:00:00');
        $older = $this->users()->createUser('qa.pid.times.older@tpfwb.test', 'Older Times');
        static::mockTime()->sleep(86400);
        $newer = $this->users()->createUser('qa.pid.times.newer@tpfwb.test', 'Newer Times');
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();

        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/users?sort=created_at&direction=desc&search=qa.pid.times&pageSize=100',
            null,
            $this->loginAsQaAdmin(),
        ));
        $users = $data['users'] ?? null;
        self::assertIsArray($users);
        self::assertGreaterThanOrEqual(2, count($users));
        $first = $users[0];
        self::assertIsArray($first);
        self::assertArrayHasKey('email', $first);
        self::assertSame($newer->getEmail(), $first['email']);
        $second = $users[1];
        self::assertIsArray($second);
        self::assertArrayHasKey('email', $second);
        self::assertSame($older->getEmail(), $second['email']);
    }

    public function testItemsCarryTimes(): void
    {
        static::mockTime('2027-03-01 10:00:00');
        $user = $this->users()->createUser('qa.pid.times.item@tpfwb.test', 'Item Times');
        $this->service(CacheService::class)
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();

        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/users?search=qa.pid.times.item&pageSize=20',
            null,
            $this->loginAsQaAdmin(),
        ));
        $users = $data['users'] ?? null;
        self::assertIsArray($users);
        self::assertNotSame([], $users);
        $item = $users[0];
        self::assertIsArray($item);
        self::assertSame($user->getEmail(), $item['email'] ?? null);
        self::assertArrayHasKey('public_id', $item);
        self::assertArrayHasKey('created_at', $item);
        self::assertArrayHasKey('activated_at', $item);
        self::assertArrayHasKey('last_login', $item);
        self::assertIsString($item['public_id']);
        self::assertTrue(PublicId::isValid($item['public_id']));
        self::assertSame($user->getPublicId(), $item['public_id']);
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->service(EntityManagerInterface::class),
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Sync;

use App\Entity\User;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Service\Core\ConditionService;
use App\Service\Core\LookupService;
use App\Service\Sync\ClockBoundaries;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\Plugin\QaTomorrowJsonLogicOperation;
use App\Tests\Support\Plugin\QaUsersPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * A plugin operation inside a clock comparison bounds `valid_until` (F331),
 * and a page condition on the current date uses the viewer's clock.
 */
final class ClockBoundariesPluginOperationTest extends QaKernelTestCase
{
    use ClockSensitiveTrait;

    private PluginCacheInvalidator $invalidator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->invalidator = $this->service(PluginCacheInvalidator::class);
    }

    protected function tearDown(): void
    {
        QaUsersPluginFixture::forget($this->invalidator);
        parent::tearDown();
    }

    public function testAPluginOperationPeerIsEvaluated(): void
    {
        static::mockTime('2027-03-01 12:00');
        QaUsersPluginFixture::install($this->em, $this->invalidator, [], [QaTomorrowJsonLogicOperation::NAME]);

        $boundaries = $this->service(ClockBoundaries::class);
        $boundaries->begin();
        $this->service(ConditionService::class)->evaluateCondition(
            '{"<":[{"var":"current_date"},{"qa.tomorrow":[]}]}',
            0,
        );
        $until = $boundaries->end();

        self::assertSame(
            (new \DateTimeImmutable('2027-03-02 00:00:00', new \DateTimeZone('UTC')))->getTimestamp(),
            $until,
        );
    }

    public function testATestUsersPageSeesTheirClock(): void
    {
        static::mockTime('2027-03-01 12:00');
        $normal = $this->user('qa.clock.cond.real@tpfwb.test', false, 0);
        $test = $this->user('qa.clock.cond.test@tpfwb.test', true, 86400);
        $condition = '{"<":[{"var":"current_date"},"2027-03-02"]}';
        $conditions = $this->service(ConditionService::class);

        $normalResult = $conditions->evaluateCondition($condition, (int) $normal->getId());
        $testResult = $conditions->evaluateCondition($condition, (int) $test->getId());

        self::assertTrue($normalResult['result']);
        self::assertFalse($testResult['result']);
    }

    private function user(string $email, bool $test, int $offsetSeconds): User
    {
        $factory = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $user = $factory->createUser($email);
        $user->setIsTest($test);
        $user->setTestClockOffsetSeconds($offsetSeconds);
        $this->em->flush();

        return $user;
    }
}

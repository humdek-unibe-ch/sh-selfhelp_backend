<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Frontend;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A test participant's page `valid_until` is real UTC, once, on a cold and a warm read.
 */
final class PageValidUntilRealTimeTest extends QaWebTestCase
{
    use ClockSensitiveTrait;

    private const LANGUAGE_ID = 1;
    private const CONDITION_MARCH_9 = '{"<":[{"var":"current_date"},"2027-03-09"]}';
    private const CONDITION_MARCH_12 = '{"<":[{"var":"current_date"},"2027-03-12"]}';

    private PageSectionFactory $pages;
    private User $testUser;
    private string $testToken;
    private string $normalToken;

    protected function setUp(): void
    {
        parent::setUp();
        static::mockTime('2027-03-01 10:00');
        $em = $this->service(\Doctrine\ORM\EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $factory = new UserFactory(
            $em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $this->testUser = $factory->createUser('qa.clock.page.test@tpfwb.test');
        $this->testUser->setIsTest(true);
        $this->testUser->setTestClockOffsetSeconds(604800);
        $factory->createUser('qa.clock.page.real@tpfwb.test');
        $em->flush();
        $this->testToken = $this->loginAs('qa.clock.page.test@tpfwb.test');
        $this->normalToken = $this->loginAs('qa.clock.page.real@tpfwb.test');
    }

    public function testColdBuild(): void
    {
        $page = $this->publishedPage('cold');

        $until = $this->validUntil($page, $this->testToken);

        self::assertSame('2027-03-02T00:00:00Z', $until);
        self::assertNotSame('2027-03-09T00:00:00Z', $until);
        self::assertNotSame('2027-02-23T00:00:00Z', $until);
    }

    public function testWarmCacheGivesTheSameDeadline(): void
    {
        $page = $this->publishedPage('warm');

        $first = $this->validUntil($page, $this->testToken);
        $second = $this->validUntil($page, $this->testToken);

        self::assertSame($first, $second);
        self::assertSame('2027-03-02T00:00:00Z', $second);
    }

    public function testNestedSectionCacheAppliesTheOffsetOnce(): void
    {
        $page = $this->pages->createPage('qa_clock_page_nested', true);
        $container = $this->pages->createSection('qa_clock_page_nested_box', 'container');
        $this->pages->linkSectionToPage($page, $container, 10);
        $text = $this->textSection($page, 'qa_clock_page_nested_text', self::CONDITION_MARCH_9);
        $this->pages->linkSectionToParent($container, $text, 10);
        $this->publish($page);

        self::assertSame('2027-03-02T00:00:00Z', $this->validUntil($page, $this->testToken));
    }

    public function testNormalUserIsUnchanged(): void
    {
        $page = $this->publishedPage('normal');

        self::assertSame('2027-03-09T00:00:00Z', $this->validUntil($page, $this->normalToken));
    }

    public function testEarliestDeadlineWins(): void
    {
        $page = $this->pages->createPage('qa_clock_page_earliest', true);
        $later = $this->textSection($page, 'qa_clock_page_later', self::CONDITION_MARCH_12, 10);
        $sooner = $this->textSection($page, 'qa_clock_page_sooner', self::CONDITION_MARCH_9, 20);
        unset($later, $sooner);
        $this->publish($page);

        self::assertSame('2027-03-02T00:00:00Z', $this->validUntil($page, $this->testToken));
    }

    private function publishedPage(string $name): Page
    {
        $page = $this->pages->createPage('qa_clock_page_' . $name, true);
        $this->textSection($page, 'qa_clock_page_' . $name . '_text', self::CONDITION_MARCH_9);
        $this->publish($page);

        return $page;
    }

    private function textSection(Page $page, string $name, string $condition, int $position = 10): Section
    {
        $section = $this->pages->createSection($name, 'text');
        $this->pages->linkSectionToPage($page, $section, $position);
        $this->pages->setSectionField($section, 'text', 'Hello', self::LANGUAGE_ID);
        $this->pages->setSectionField($section, 'condition', $condition);
        $this->service(\Doctrine\ORM\EntityManagerInterface::class)->flush();
        $this->pages->invalidatePageScopedCaches();

        return $section;
    }

    private function publish(Page $page): void
    {
        $this->actAsAdmin();
        $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        $this->pages->invalidatePageScopedCaches();
    }

    private function validUntil(Page $page, string $token): ?string
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/by-keyword/' . $page->getKeyword() . '?language_id=' . self::LANGUAGE_ID,
            null,
            $token,
        ));
        $sync = $data['sync'] ?? null;
        self::assertIsArray($sync);

        return is_string($sync['valid_until'] ?? null) ? $sync['valid_until'] : null;
    }

    private function actAsAdmin(): void
    {
        $em = $this->service(\Doctrine\ORM\EntityManagerInterface::class);
        $admin = $em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Activity;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Page;
use App\Entity\PageRoute;
use App\Entity\Section;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Activity\ActivitySettings;
use App\Service\Activity\ActivitySettingsService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * What a page payload tells a tracked caller about activity (P7-A2).
 */
final class ActivityPayloadTest extends QaWebTestCase
{
    private const KEYWORD_PREFIX = 'qa_activity_payload_';

    private PageSectionFactory $pages;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $cache = $this->service(CacheService::class);
        $cache->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)->invalidateCategory();
        $cache->withCategory(CacheService::CATEGORY_USERS)->invalidateCategory();
    }

    public function testTrackedPage(): void
    {
        $this->enableTracking(['activity_pages_mode' => ActivitySettings::PAGES_ALL_EXCEPT, 'activity_pages' => []]);
        [$page, $section] = $this->publishedPage('tracked', true);
        unset($section);

        $activity = $this->activityOf($page, $this->loginAsQaUser());

        self::assertTrue($activity['track']);
        self::assertSame('page:' . $page->getId() . '@v' . $page->getPublishedVersion(), $activity['page_ref']);
    }

    public function testUntrackedPageAllExcept(): void
    {
        $this->enableTracking(['activity_pages_mode' => ActivitySettings::PAGES_ALL_EXCEPT]);
        [$page] = $this->publishedPage('all_except', true);
        $this->enableTracking([
            'activity_pages_mode' => ActivitySettings::PAGES_ALL_EXCEPT,
            'activity_pages' => [(int) $page->getId()],
        ]);

        $activity = $this->activityOf($page, $this->loginAsQaUser());

        self::assertFalse($activity['track']);
        self::assertSame('page:' . $page->getId() . '@v' . $page->getPublishedVersion(), $activity['page_ref']);
    }

    public function testOnlySelected(): void
    {
        [$tracked] = $this->publishedPage('only_on', true);
        [$other] = $this->publishedPage('only_off', true);
        $this->enableTracking([
            'activity_pages_mode' => ActivitySettings::PAGES_ONLY_SELECTED,
            'activity_pages' => [(int) $tracked->getId()],
        ]);

        $token = $this->loginAsQaUser();
        self::assertTrue($this->activityOf($tracked, $token)['track']);
        self::assertFalse($this->activityOf($other, $token)['track']);
        self::assertSame('page:' . $tracked->getId() . '@v' . $tracked->getPublishedVersion(), $this->activityOf($tracked, $token)['page_ref']);
    }

    public function testTrackClicksOnlyWhenOn(): void
    {
        $this->enableTracking(['activity_track_clicks' => true]);
        [$page, $section] = $this->publishedPage('clicks_on', true);
        unset($section);
        $token = $this->loginAsQaUser();

        $on = $this->resolve($page, $token);
        self::assertTrue($this->firstSection($on)['track_clicks'] ?? false);

        $this->enableTracking(['activity_track_clicks' => false]);
        $off = $this->resolve($page, $token);
        self::assertArrayNotHasKey('track_clicks', $this->firstSection($off));
    }

    public function testPreviewIsNotTracked(): void
    {
        $this->enableTracking([]);
        [$page] = $this->publishedPage('preview', true);
        $token = $this->loginAsQaAdmin();

        $activity = $this->activityOf($page, $token, true);

        self::assertFalse($activity['track']);
        self::assertSame('page:' . $page->getId() . '@draft', $activity['page_ref']);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function enableTracking(array $extra): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $user->setActivityChoice(1);
        $this->em->flush();

        $this->service(ActivitySettingsService::class)->update(array_merge([
            'activity_enabled' => true,
            'activity_track_page_time' => true,
            'activity_track_clicks' => false,
            'activity_audience' => ActivitySettings::AUDIENCE_ALL_USERS,
            'activity_personal_choice' => ActivitySettings::CHOICE_OPT_IN,
            'activity_pages_mode' => ActivitySettings::PAGES_ALL_EXCEPT,
            'activity_pages' => [],
        ], $extra), (int) $admin->getId());
    }

    /**
     * @return array{0: Page, 1: Section}
     */
    private function publishedPage(string $name, bool $markClicks): array
    {
        $keyword = self::KEYWORD_PREFIX . $name . '_' . bin2hex(random_bytes(3));
        $page = $this->pages->createPage($keyword, true);
        $section = $this->pages->createSection($keyword . '_text', 'text');
        $this->pages->linkSectionToPage($page, $section, 10);
        $this->pages->setSectionField($section, 'text', 'Hello', 1);
        if ($markClicks) {
            $this->pages->setSectionField($section, 'track_clicks', '1');
        }
        $this->routeFor($page, (string) $page->getUrl());

        $this->actAsAdmin();
        $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        $this->pages->invalidatePageScopedCaches();
        $this->em->refresh($page);

        return [$page, $section];
    }

    private function routeFor(Page $page, string $pattern): void
    {
        $route = new PageRoute(new \DateTimeImmutable('now'));
        $route->setPage($page);
        $route->setPathPattern($pattern);
        $route->setRequirements([]);
        $route->setIsCanonical(true);
        $route->setIsActive(true);
        $this->em->persist($route);
        $this->em->flush();
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_PAGES)->invalidateCategory();
        $this->pages->invalidatePageScopedCaches();
    }

    /**
     * @return array{track: bool, page_ref: string}
     */
    private function activityOf(Page $page, string $token, bool $preview = false): array
    {
        $data = $this->resolve($page, $token, $preview);
        $activity = $data['activity'] ?? null;
        self::assertIsArray($activity);
        self::assertIsBool($activity['track'] ?? null);
        self::assertIsString($activity['page_ref'] ?? null);

        return [
            'track' => $activity['track'],
            'page_ref' => $activity['page_ref'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolve(Page $page, string $token, bool $preview = false): array
    {
        $path = (string) $page->getUrl();
        $query = '/cms-api/v1/pages/resolve?path=' . rawurlencode($path);
        if ($preview) {
            $query .= '&preview=true';
        }

        return $this->assertEnvelopeSuccess($this->jsonRequest('GET', $query, null, $token));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function firstSection(array $data): array
    {
        $page = $data['page'] ?? null;
        self::assertIsArray($page);
        $sections = $page['sections'] ?? null;
        self::assertIsArray($sections);
        $section = $sections[0] ?? null;
        self::assertIsArray($section);
        $keyed = [];
        foreach ($section as $key => $value) {
            if (is_string($key)) {
                $keyed[$key] = $value;
            }
        }

        return $keyed;
    }

    private function actAsAdmin(): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
    }
}

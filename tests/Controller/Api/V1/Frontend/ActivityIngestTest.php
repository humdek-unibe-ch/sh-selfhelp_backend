<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Activity\ActivitySettings;
use App\Service\Activity\ActivitySettingsService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Receiving participant activity events (P7-A3).
 */
final class ActivityIngestTest extends QaWebTestCase
{
    use ClockSensitiveTrait;

    private const INGEST = '/cms-api/v1/activity/events';
    private const FROZEN = '2027-03-01 12:00:00';
    private const KEYWORD_PREFIX = 'qa_activity_ingest_';

    /** @var array<string, string> */
    private const MOBILE_HEADERS = [
        'HTTP_X_CLIENT_TYPE' => 'mobile',
        'HTTP_X_CLIENT_VERSION' => '0.1.0',
    ];

    private PageSectionFactory $pages;
    private EntityManagerInterface $em;
    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        static::mockTime(self::FROZEN);
        $this->em = $this->service(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $cache = $this->service(CacheService::class);
        $cache->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)->invalidateCategory();
        $cache->withCategory(CacheService::CATEGORY_USERS)->invalidateCategory();
        $this->enableTracking([]);
    }

    public function testStoresAPageView(): void
    {
        [$page] = $this->publishedPage('view', true);
        $sessionId = PublicId::generate();
        $event = $this->pageView($page, $sessionId);

        $data = $this->ingest([$event]);

        self::assertSame(1, $data['accepted']);
        self::assertSame(0, $data['dropped']);
        $row = $this->rowOf($this->eventId($event));
        self::assertSame('mobile', $this->coerceString($row['client_type'] ?? null));
        self::assertSame('0.1.0', $this->coerceString($row['client_version'] ?? null));
        self::assertSame($sessionId, $this->coerceString($row['session_id'] ?? null));
        self::assertSame('page_view', $this->coerceString($row['kind'] ?? null));
        self::assertSame((int) $page->getId(), $this->coerceInt($row['id_pages'] ?? null));
    }

    public function testDropsUntrackedPage(): void
    {
        [$page] = $this->publishedPage('untracked', true);
        $this->enableTracking([
            'activity_pages_mode' => ActivitySettings::PAGES_ALL_EXCEPT,
            'activity_pages' => [(int) $page->getId()],
        ]);
        $event = $this->pageView($page, PublicId::generate());

        $data = $this->ingest([$event]);

        self::assertSame(0, $data['accepted']);
        self::assertSame(1, $data['dropped']);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testDropsInvisiblePage(): void
    {
        [$page] = $this->publishedPage('hidden', true, false);
        $event = $this->pageView($page, PublicId::generate());

        $data = $this->ingest([$event]);

        self::assertSame(0, $data['accepted']);
        self::assertSame(1, $data['dropped']);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testDropsForeignSection(): void
    {
        [$page] = $this->publishedPage('own', true);
        [, $foreign] = $this->publishedPage('other', true);
        $event = $this->pageView($page, PublicId::generate());
        $event['section_id'] = (int) $foreign->getId();

        $data = $this->ingest([$event]);

        self::assertSame(0, $data['accepted']);
        self::assertSame(1, $data['dropped']);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testDropsDuplicate(): void
    {
        [$page] = $this->publishedPage('dup', true);
        $event = $this->pageView($page, PublicId::generate());
        $first = $this->ingest([$event]);
        self::assertSame(1, $first['accepted']);

        $second = $this->ingest([$event]);

        self::assertSame(0, $second['accepted']);
        self::assertSame(1, $second['dropped']);
        self::assertSame(1, $this->storedCount($this->eventId($event)));
    }

    public function testDropsOldStart(): void
    {
        [$page] = $this->publishedPage('old', true);
        $event = $this->pageView($page, PublicId::generate());
        $event['started_at'] = '2027-02-21T12:00:00Z';

        $data = $this->ingest([$event]);

        self::assertSame(0, $data['accepted']);
        self::assertSame(1, $data['dropped']);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testStoresTheJob(): void
    {
        [$page] = $this->publishedPage('job', true);
        $user = $this->qaUser();
        $job = (new ScheduledJobFactory($this->em))->create(
            LookupService::JOB_TYPES_NOTIFICATION,
            LookupService::SCHEDULED_JOBS_STATUS_DONE,
            $user,
            new \DateTime(self::FROZEN, new \DateTimeZone('UTC')),
            'qa_activity_ingest_job',
            ['notification' => ['subject' => 'QA title', 'body' => 'QA body', 'url' => '/qa']],
        );
        $event = $this->pageView($page, PublicId::generate());
        $event['job'] = $job->getPublicId();

        $data = $this->ingest([$event]);

        self::assertSame(1, $data['accepted']);
        self::assertSame(0, $data['dropped']);
        $row = $this->rowOf($this->eventId($event));
        self::assertSame((int) $job->getId(), $this->coerceInt($row['id_scheduled_jobs'] ?? null));
    }

    public function testDropsClickWithoutSection(): void
    {
        $this->enableTracking(['activity_track_clicks' => true]);
        [$page] = $this->publishedPage('click_none', true);
        $event = $this->click($page, null, PublicId::generate());

        $data = $this->ingest([$event]);

        self::assertSame(0, $data['accepted']);
        self::assertSame(1, $data['dropped']);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testDropsClickOnUnmarkedSection(): void
    {
        $this->enableTracking(['activity_track_clicks' => true]);
        [$page, $section] = $this->publishedPage('click_plain', false);
        $event = $this->click($page, (int) $section->getId(), PublicId::generate());

        $data = $this->ingest([$event]);

        self::assertSame(0, $data['accepted']);
        self::assertSame(1, $data['dropped']);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testStoresAClickOnAnOlderVersion(): void
    {
        $this->enableTracking(['activity_track_clicks' => true]);
        [$page, $section] = $this->publishedPage('click_v1', true);
        self::assertSame(1, $page->getPublishedVersion());

        $this->pages->setSectionField($section, 'track_clicks', '0');
        $this->actAsAdmin();
        $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        $this->em->refresh($page);
        self::assertSame(2, $page->getPublishedVersion());

        $event = $this->click($page, (int) $section->getId(), PublicId::generate());
        $event['page_ref'] = 'page:' . $page->getId() . '@v1';

        $data = $this->ingest([$event]);

        self::assertSame(1, $data['accepted']);
        self::assertSame(0, $data['dropped']);
        $row = $this->rowOf($this->eventId($event));
        self::assertSame('click', $this->coerceString($row['kind'] ?? null));
        self::assertSame('page:' . $page->getId() . '@v1', $this->coerceString($row['page_ref'] ?? null));
        self::assertSame((int) $section->getId(), $this->coerceInt($row['id_sections'] ?? null));
    }

    public function testDropsPageRefOfAnotherPage(): void
    {
        [$page] = $this->publishedPage('ref_a', true);
        [$other] = $this->publishedPage('ref_b', true);
        $event = $this->pageView($page, PublicId::generate());
        $event['page_ref'] = 'page:' . $other->getId() . '@v' . $other->getPublishedVersion();

        $data = $this->ingest([$event]);

        self::assertSame(0, $data['accepted']);
        self::assertSame(1, $data['dropped']);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testDropsDraftRef(): void
    {
        [$page] = $this->publishedPage('draft', true);
        $event = $this->pageView($page, PublicId::generate());
        $event['page_ref'] = 'page:' . $page->getId() . '@draft';

        $data = $this->ingest([$event]);

        self::assertSame(0, $data['accepted']);
        self::assertSame(1, $data['dropped']);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testImpersonationStoresNothing(): void
    {
        [$page] = $this->publishedPage('impersonate', true);
        $user = $this->qaUser();
        $started = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            sprintf('/cms-api/v1/admin/users/%d/impersonate', (int) $user->getId()),
            null,
            $this->loginAsQaAdmin(),
        ));
        self::assertIsString($started['impersonation_token'] ?? null);
        $event = $this->pageView($page, PublicId::generate());

        $data = $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::INGEST,
            ['events' => [$event]],
            (string) $started['impersonation_token'],
            self::MOBILE_HEADERS,
        ));

        self::assertSame(0, $data['accepted'] ?? null);
        self::assertSame(1, $data['dropped'] ?? null);
        self::assertSame(0, $this->storedCount($this->eventId($event)));
    }

    public function testBodyIsNotInTheRequestLog(): void
    {
        [$page] = $this->publishedPage('log', true);
        $event = $this->pageView($page, PublicId::generate());

        $this->ingest([$event]);

        $params = $this->db->fetchOne(
            "SELECT request_params FROM api_request_logs WHERE path = '/cms-api/v1/activity/events' ORDER BY id DESC",
        );
        self::assertSame('{"omitted":true}', $this->coerceString($params));
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private function ingest(array $events): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest(
            'POST',
            self::INGEST,
            ['events' => $events],
            $this->loginAsQaUser(),
            self::MOBILE_HEADERS,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function pageView(Page $page, string $sessionId): array
    {
        return [
            'client_event_id' => PublicId::generate(),
            'session_id' => $sessionId,
            'kind' => 'page_view',
            'page_id' => (int) $page->getId(),
            'page_ref' => 'page:' . $page->getId() . '@v' . $page->getPublishedVersion(),
            'started_at' => '2027-03-01T12:00:00Z',
            'ended_at' => '2027-03-01T12:00:02Z',
            'visible_ms' => 1500,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function click(Page $page, ?int $sectionId, string $sessionId): array
    {
        $event = [
            'client_event_id' => PublicId::generate(),
            'session_id' => $sessionId,
            'kind' => 'click',
            'page_id' => (int) $page->getId(),
            'page_ref' => 'page:' . $page->getId() . '@v' . $page->getPublishedVersion(),
            'started_at' => '2027-03-01T12:00:00Z',
        ];
        if ($sectionId !== null) {
            $event['section_id'] = $sectionId;
        }

        return $event;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function enableTracking(array $extra): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $user = $this->qaUser();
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
    private function publishedPage(string $name, bool $markClicks, bool $openAccess = true): array
    {
        $keyword = self::KEYWORD_PREFIX . $name . '_' . bin2hex(random_bytes(3));
        $page = $this->pages->createPage($keyword, $openAccess);
        $section = $this->pages->createSection($keyword . '_text', 'text');
        $this->pages->linkSectionToPage($page, $section, 10);
        $this->pages->setSectionField($section, 'text', 'Hello', 1);
        if ($markClicks) {
            $this->pages->setSectionField($section, 'track_clicks', '1');
        }

        $this->actAsAdmin();
        $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        $this->pages->invalidatePageScopedCaches();
        $this->em->refresh($page);

        return [$page, $section];
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOf(string $clientEventId): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM activity_events WHERE client_event_id = ?',
            [$clientEventId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function eventId(array $event): string
    {
        return $this->coerceString($event['client_event_id'] ?? null);
    }

    private function storedCount(string $clientEventId): int
    {
        return $this->coerceInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM activity_events WHERE client_event_id = ?',
            [$clientEventId],
        ));
    }

    private function qaUser(): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function actAsAdmin(): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
    }
}

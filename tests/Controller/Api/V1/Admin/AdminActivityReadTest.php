<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Entity\Page;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Activity\ActivityReadService;
use App\Service\Activity\ActivitySettingsService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\RoleFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Admin reading of participant activity (P7-A4).
 */
final class AdminActivityReadTest extends QaWebTestCase
{
    private EntityManagerInterface $em;
    private Connection $db;
    private Page $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $cache = $this->service(CacheService::class);
        $cache->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)->invalidateCategory();
        $cache->withCategory(CacheService::CATEGORY_USERS)->invalidateCategory();
        $pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $cache,
        );
        $this->page = $pages->createPage('qa_activity_read_page', true);
    }

    public function testScopeByGroups(): void
    {
        $groups = new GroupFactory($this->em);
        $groupA = $groups->createGroup('qa_activity_group_a');
        $groupB = $groups->createGroup('qa_activity_group_b');
        $users = $this->users();
        $userA = $users->createUser('qa.activity.a@tpfwb.test', 'qa_activity_a', [$groupA]);
        $userB = $users->createUser('qa.activity.b@tpfwb.test', 'qa_activity_b', [$groupB]);
        $this->insertEvent($userA, false);
        $this->insertEvent($userB, false);

        $roles = new RoleFactory($this->em);
        $role = $roles->createRole('qa_activity_scope');
        $roles->grantPermission($role, 'admin.activity.read');
        (new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(\App\Service\Security\DataAccessSecurityService::class),
        ))->grantGroupAccess($role, (int) $groupA->getId());
        $caller = $users->createUser('qa.activity.caller@tpfwb.test', 'qa_activity_caller', [], [$role]);

        $token = $this->loginAs((string) $caller->getEmail());
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/admin/activity/events', null, $token);
        $data = self::asArray($envelope['data'] ?? null);
        $events = self::asList($data['events'] ?? null);
        $userIds = [];
        foreach ($events as $event) {
            $row = self::asArray($event);
            $user = self::asArray($row['user'] ?? null);
            $userIds[] = self::coerceInt($user['id'] ?? 0);
        }

        self::assertContains((int) $userA->getId(), $userIds);
        self::assertNotContains((int) $userB->getId(), $userIds);

        $byOther = $this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/activity/events?user_id=' . (int) $userB->getId(),
            null,
            $token,
        );
        $otherData = self::asArray($byOther['data'] ?? null);
        self::assertSame([], self::asList($otherData['events'] ?? null));
    }

    public function testTestUsersHidden(): void
    {
        $users = $this->users();
        $real = $users->createUser('qa.activity.real@tpfwb.test', 'qa_activity_real');
        $test = $users->createUser('qa.activity.test@tpfwb.test', 'qa_activity_test');
        $test->setIsTest(true);
        $this->em->flush();
        $this->insertEvent($real, false);
        $this->insertEvent($test, true);

        $token = $this->loginAsQaAdmin();
        $hidden = $this->jsonRequest('GET', '/cms-api/v1/admin/activity/events?user_id=' . (int) $test->getId(), null, $token);
        self::assertSame([], self::asList(self::asArray($hidden['data'] ?? null)['events'] ?? null));

        $shown = $this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/activity/events?user_id=' . (int) $test->getId() . '&include_test=1',
            null,
            $token,
        );
        self::assertNotSame([], self::asList(self::asArray($shown['data'] ?? null)['events'] ?? null));
    }

    public function testExportHeader(): void
    {
        $token = $this->loginAsQaAdmin();
        $this->client->request(
            'GET',
            '/cms-api/v1/admin/activity/export',
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode(), (string) $response->headers->get('Content-Type'));
        $body = (string) $this->client->getInternalResponse()->getContent();
        $first = strtok($body, "\n");
        self::assertIsString($first);
        self::assertSame(ActivityReadService::CSV_HEADER, rtrim($first, "\r"));
    }

    public function testSettingsRoundTrip(): void
    {
        $token = $this->loginAsQaAdmin();
        $put = $this->jsonRequest('PUT', '/cms-api/v1/admin/activity/settings', [
            'activity_enabled' => true,
            'activity_track_clicks' => true,
        ], $token);
        self::assertSame(200, $put['status'] ?? null);

        $get = $this->jsonRequest('GET', '/cms-api/v1/admin/activity/settings', null, $token);
        $data = self::asArray($get['data'] ?? null);
        self::assertTrue($data['activity_enabled'] ?? null);
        self::assertTrue($data['activity_track_clicks'] ?? null);
        self::assertIsArray($data['pages'] ?? null);

        $admin = $this->em->getRepository(\App\Entity\User::class)->findOneBy([
            'email' => \App\DataFixtures\Test\QaBaselineFixture::QA_ADMIN_EMAIL,
        ]);
        self::assertInstanceOf(\App\Entity\User::class, $admin);
        $this->service(ActivitySettingsService::class)->update([
            'activity_enabled' => false,
            'activity_track_clicks' => false,
        ], (int) $admin->getId());
    }

    public function testSettingsHistory(): void
    {
        $roles = new RoleFactory($this->em);
        $role = $roles->createRole('qa_activity_history');
        $roles->grantPermission($role, 'admin.activity.read');
        $caller = $this->users()->createUser('qa.activity.history@tpfwb.test', 'qa_activity_history', [], [$role]);

        $adminToken = $this->loginAsQaAdmin();
        $saved = $this->jsonRequest('PUT', '/cms-api/v1/admin/activity/settings', [
            'activity_retention_days' => 100,
        ], $adminToken);
        self::assertSame(200, $saved['status'] ?? null);

        $token = $this->loginAs((string) $caller->getEmail());
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/admin/activity/settings/history?page=1&page_size=20', null, $token);
        self::assertSame(200, $envelope['status'] ?? null);
        $data = self::asArray($envelope['data'] ?? null);
        self::assertGreaterThanOrEqual(1, self::coerceInt($data['total'] ?? 0));
        $items = self::asList($data['items'] ?? null);
        self::assertNotSame([], $items);
        $first = self::asArray($items[0]);
        $actor = self::asArray($first['actor'] ?? null);
        self::assertSame('QA Admin', $actor['name'] ?? null);
    }

    private function users(): UserFactory
    {
        return new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
    }

    private function insertEvent(User $user, bool $isTest): void
    {
        $now = '2027-03-01 12:00:00.000';
        $this->db->insert('activity_events', [
            'id_users' => (int) $user->getId(),
            'client_event_id' => PublicId::generate(),
            'session_id' => PublicId::generate(),
            'kind' => 'page_view',
            'client_type' => 'web',
            'client_version' => null,
            'id_pages' => (int) $this->page->getId(),
            'page_ref' => 'page:' . (int) $this->page->getId() . '@v1',
            'id_sections' => null,
            'started_at' => $now,
            'ended_at' => $now,
            'visible_ms' => 1000,
            'is_test' => $isTest ? 1 : 0,
            'id_scheduled_jobs' => null,
            'created_at' => $now,
        ]);
    }
}

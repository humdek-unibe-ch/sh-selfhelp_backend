<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Activity;

use App\Entity\Page;
use App\Entity\User;
use App\Service\ACL\ACLService;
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
 * Activity lines on the participant timeline (P7-A5).
 */
final class ActivityTimelineTest extends QaWebTestCase
{
    private EntityManagerInterface $em;
    private Connection $db;
    private Page $page;
    private User $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $cache = $this->service(CacheService::class);
        $pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $cache,
        );
        $this->page = $pages->createPage('qa_activity_timeline_page', true);
        $groups = new GroupFactory($this->em);
        $group = $groups->createGroup('qa_activity_timeline_group');
        $this->subject = (new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        ))->createUser('qa.activity.timeline@tpfwb.test', 'qa_activity_timeline', [$group]);
        $now = '2027-03-01 12:00:00.000';
        $this->db->insert('activity_events', [
            'id_users' => (int) $this->subject->getId(),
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
            'visible_ms' => 2000,
            'is_test' => 0,
            'id_scheduled_jobs' => null,
            'created_at' => $now,
        ]);
        $this->db->insert('activity_events', [
            'id_users' => (int) $this->subject->getId(),
            'client_event_id' => PublicId::generate(),
            'session_id' => PublicId::generate(),
            'kind' => 'click',
            'client_type' => 'web',
            'client_version' => null,
            'id_pages' => (int) $this->page->getId(),
            'page_ref' => 'page:' . (int) $this->page->getId() . '@v1',
            'id_sections' => 12,
            'started_at' => $now,
            'ended_at' => null,
            'visible_ms' => null,
            'is_test' => 0,
            'id_scheduled_jobs' => null,
            'created_at' => $now,
        ]);
    }

    public function testShownWithRight(): void
    {
        $token = $this->loginAsQaAdmin();
        $envelope = $this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/users/' . (int) $this->subject->getId() . '/timeline?kinds=activity',
            null,
            $token,
        );
        $events = self::asList(self::asArray($envelope['data'] ?? null)['events'] ?? null);
        $titles = [];
        foreach ($events as $event) {
            $row = self::asArray($event);
            self::assertSame('activity', $row['kind'] ?? null);
            $titles[] = self::coerceString($row['title'] ?? '');
        }

        $keyword = (string) $this->page->getKeyword();
        self::assertContains('Viewed ' . $keyword . ' (2 s)', $titles);
        self::assertContains('Clicked section 12 on ' . $keyword, $titles);
    }

    public function testHiddenWithoutRight(): void
    {
        $groups = new GroupFactory($this->em);
        $group = $groups->createGroup('qa_activity_timeline_group');
        $roles = new RoleFactory($this->em);
        $role = $roles->createRole('qa_activity_timeline_reader');
        $roles->grantPermission($role, 'admin.user.read');
        (new RoleDataAccessFactory(
            $this->em,
            $this->service(LookupService::class),
            $this->service(\App\Service\Security\DataAccessSecurityService::class),
        ))->grantGroupAccess($role, (int) $group->getId());
        $caller = (new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        ))->createUser('qa.activity.timeline.caller@tpfwb.test', 'qa_activity_timeline_caller', [], [$role]);

        $token = $this->loginAs((string) $caller->getEmail());
        $envelope = $this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/users/' . (int) $this->subject->getId() . '/timeline',
            null,
            $token,
        );
        self::assertSame(200, $envelope['status'] ?? null);
        foreach (self::asList(self::asArray($envelope['data'] ?? null)['events'] ?? null) as $event) {
            $row = self::asArray($event);
            self::assertNotSame('activity', $row['kind'] ?? null);
        }
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Activity;

use App\Service\ACL\ACLService;
use App\Service\Activity\ActivitySettingsService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Service\Core\Retention\RetentionCleanupService;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Activity retention (P7-A6).
 */
final class ActivityRetentionTest extends QaKernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->em->getConnection();
        static::mockTime('2027-03-01');
        $cache = $this->service(CacheService::class);
        $cache->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)->invalidateCategory();
        $cache->withCategory(CacheService::CATEGORY_USERS)->invalidateCategory();
    }

    public function testOldEventsGo(): void
    {
        $this->service(ActivitySettingsService::class)->update(['activity_retention_days' => 30], 1);

        $user = (new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        ))->createUser('qa.activity.retention@tpfwb.test', 'qa_activity_retention');
        $page = (new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        ))->createPage('qa_activity_retention_page', true);

        $oldId = $this->insertEvent((int) $user->getId(), (int) $page->getId(), '2027-01-29 00:00:00.000');
        $keptId = $this->insertEvent((int) $user->getId(), (int) $page->getId(), '2027-01-31 00:00:00.000');

        $this->service(RetentionCleanupService::class)->run(
            new \DateTimeImmutable('2027-03-01 00:00:00', new \DateTimeZone('UTC')),
        );

        self::assertFalse($this->db->fetchOne('SELECT id FROM activity_events WHERE id = :id', ['id' => $oldId]));
        self::assertNotFalse($this->db->fetchOne('SELECT id FROM activity_events WHERE id = :id', ['id' => $keptId]));
    }

    private function insertEvent(int $userId, int $pageId, string $startedAt): int
    {
        $this->db->insert('activity_events', [
            'id_users' => $userId,
            'client_event_id' => PublicId::generate(),
            'session_id' => PublicId::generate(),
            'kind' => 'page_view',
            'client_type' => 'web',
            'client_version' => null,
            'id_pages' => $pageId,
            'page_ref' => 'page:' . $pageId . '@v1',
            'id_sections' => null,
            'started_at' => $startedAt,
            'ended_at' => $startedAt,
            'visible_ms' => 1000,
            'is_test' => 0,
            'id_scheduled_jobs' => null,
            'created_at' => $startedAt,
        ]);

        return (int) $this->db->lastInsertId();
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Activity;

use App\Entity\Page;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Service\ACL\ACLService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\CMS\Common\SectionSettings;
use App\Service\Core\PublicId;
use App\Service\Push\PushOpenService;
use Doctrine\DBAL\Connection;

/**
 * Receives a batch of client-reported activity events (D321). A layer that
 * refuses an event drops it; the batch still answers 2xx.
 */
final class ActivityEventService
{
    private const PAGE_REF = '/^page:(\d+)@v(\d+)$/';

    public function __construct(
        private readonly ActivityPolicy $policy,
        private readonly ActivitySettingsService $settings,
        private readonly PageRepository $pages,
        private readonly ACLService $acl,
        private readonly PageVersionService $versions,
        private readonly PushOpenService $opens,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array{accepted: int, dropped: int}
     */
    public function ingest(
        User $user,
        array $events,
        string $clientType,
        ?string $clientVersion,
        bool $impersonated,
        \DateTimeImmutable $now,
    ): array {
        if ($impersonated) {
            return ['accepted' => 0, 'dropped' => count($events)];
        }

        $decision = $this->policy->decide($user, false);
        $settings = $this->settings->current();
        $userId = (int) $user->getId();
        $clientType = $clientType === 'mobile' ? 'mobile' : 'web';
        $version = $clientVersion !== null && $clientVersion !== '' ? substr($clientVersion, 0, 32) : null;

        $accepted = 0;
        $dropped = 0;
        /** @var array<string, array<int, bool>|null> $snapshots pageId:version => section id => track_clicks */
        $snapshots = [];

        $this->connection->beginTransaction();
        try {
            foreach ($events as $event) {
                if ($this->storeOne($user, $userId, $event, $clientType, $version, $decision, $settings, $now, $snapshots)) {
                    ++$accepted;
                } else {
                    ++$dropped;
                }
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $e;
        }

        return ['accepted' => $accepted, 'dropped' => $dropped];
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, array<int, bool>|null> $snapshots
     */
    private function storeOne(
        User $user,
        int $userId,
        array $event,
        string $clientType,
        ?string $clientVersion,
        ActivityDecision $decision,
        ActivitySettings $settings,
        \DateTimeImmutable $now,
        array &$snapshots,
    ): bool {
        if (!$decision->tracked) {
            return false;
        }

        $kind = is_string($event['kind'] ?? null) ? $event['kind'] : '';
        if ($kind === 'page_view' && !$decision->pageView) {
            return false;
        }
        if ($kind === 'click' && !$decision->click) {
            return false;
        }
        if ($kind !== 'page_view' && $kind !== 'click') {
            return false;
        }

        $pageId = is_numeric($event['page_id'] ?? null) ? (int) $event['page_id'] : 0;
        $page = $pageId > 0 ? $this->pages->find($pageId) : null;
        if (!$page instanceof Page) {
            return false;
        }
        if (!$this->acl->hasAccess($userId, $pageId)) {
            return false;
        }
        if (!$this->policy->pageTracked($pageId, $settings)) {
            return false;
        }

        $pageRef = is_string($event['page_ref'] ?? null) ? $event['page_ref'] : '';
        if (preg_match(self::PAGE_REF, $pageRef, $match) !== 1 || (int) $match[1] !== $pageId) {
            return false;
        }
        $versionNumber = (int) $match[2];
        $sections = $this->sectionsOf($pageId, $versionNumber, $snapshots);
        if ($sections === null) {
            return false;
        }

        $sectionId = null;
        if (array_key_exists('section_id', $event) && $event['section_id'] !== null) {
            if (!is_numeric($event['section_id'])) {
                return false;
            }
            $sectionId = (int) $event['section_id'];
            if (!array_key_exists($sectionId, $sections)) {
                return false;
            }
        }
        if ($kind === 'click' && ($sectionId === null || $sections[$sectionId] !== true)) {
            return false;
        }

        $clientEventId = is_string($event['client_event_id'] ?? null) ? $event['client_event_id'] : '';
        $sessionId = is_string($event['session_id'] ?? null) ? $event['session_id'] : '';
        if (!PublicId::isValid($clientEventId) || !PublicId::isValid($sessionId)) {
            return false;
        }

        $startedAt = $this->parseTime($event['started_at'] ?? null);
        if ($startedAt === null) {
            return false;
        }
        $nowUtc = $now->setTimezone(new \DateTimeZone('UTC'));
        if ($startedAt > $nowUtc->modify('+5 minutes') || $startedAt < $nowUtc->modify('-7 days')) {
            return false;
        }

        $endedAt = null;
        if (array_key_exists('ended_at', $event) && $event['ended_at'] !== null && $event['ended_at'] !== '') {
            $endedAt = $this->parseTime($event['ended_at']);
            if ($endedAt === null || $endedAt < $startedAt) {
                return false;
            }
        }

        $visibleMs = null;
        if (array_key_exists('visible_ms', $event) && $event['visible_ms'] !== null) {
            if (!is_numeric($event['visible_ms']) || (int) $event['visible_ms'] < 0) {
                return false;
            }
            $visibleMs = (int) $event['visible_ms'];
            $spanEnd = $endedAt ?? $nowUtc;
            $spanMs = (int) (($spanEnd->getTimestamp() - $startedAt->getTimestamp()) * 1000
                + ((int) $spanEnd->format('v') - (int) $startedAt->format('v')));
            if ($visibleMs > $spanMs) {
                return false;
            }
        }

        $jobId = null;
        if (isset($event['job']) && is_string($event['job']) && $event['job'] !== '') {
            $jobId = $this->jobIdFor($userId, $event['job']);
        }

        $inserted = $this->connection->executeStatement(
            'INSERT IGNORE INTO activity_events ('
            . 'id_users, client_event_id, session_id, kind, client_type, client_version, id_pages, page_ref, id_sections,'
            . ' started_at, ended_at, visible_ms, is_test, id_scheduled_jobs, created_at'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $userId,
                $clientEventId,
                $sessionId,
                $kind,
                $clientType,
                $clientVersion,
                $pageId,
                $pageRef,
                $sectionId,
                $startedAt->format('Y-m-d H:i:s.v'),
                $endedAt?->format('Y-m-d H:i:s.v'),
                $visibleMs,
                $user->isTest() ? 1 : 0,
                $jobId,
                $nowUtc->format('Y-m-d H:i:s'),
            ],
        );

        return $inserted === 1;
    }

    /**
     * Section id => whether that version marked `track_clicks`. Null when the version was never published.
     *
     * @param array<string, array<int, bool>|null> $snapshots
     * @return array<int, bool>|null
     */
    private function sectionsOf(int $pageId, int $versionNumber, array &$snapshots): ?array
    {
        $key = $pageId . ':' . $versionNumber;
        if (array_key_exists($key, $snapshots)) {
            return $snapshots[$key];
        }

        try {
            $snapshot = $this->versions->getVersionSnapshot($pageId, $versionNumber);
        } catch (ServiceException) {
            $snapshots[$key] = null;

            return null;
        }

        $pagePart = $snapshot['page'] ?? null;
        $tree = is_array($pagePart) && is_array($pagePart['sections'] ?? null) ? $pagePart['sections'] : [];
        $map = [];
        $this->collectSections($tree, $map);
        $snapshots[$key] = $map;

        return $map;
    }

    /**
     * @param array<mixed> $nodes
     * @param array<int, bool> $map
     */
    private function collectSections(array $nodes, array &$map): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (is_numeric($node['id'] ?? null)) {
                $id = (int) $node['id'];
                $map[$id] = $this->clicksMarked($node[SectionSettings::TRACK_CLICKS] ?? null);
            }
            $children = $node['children'] ?? null;
            if (is_array($children)) {
                $this->collectSections($children, $map);
            }
        }
    }

    private function clicksMarked(mixed $flag): bool
    {
        return $flag === true || $flag === 1 || $flag === '1';
    }

    private function parseTime(mixed $raw): ?\DateTimeImmutable
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($raw))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private function jobIdFor(int $userId, string $jobPublicId): ?int
    {
        if (!PublicId::isValid($jobPublicId)) {
            return null;
        }
        $ref = $this->opens->promptRefFor($userId, $jobPublicId);
        if ($ref === null || preg_match('/^job:(\d+)$/', $ref, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }
}

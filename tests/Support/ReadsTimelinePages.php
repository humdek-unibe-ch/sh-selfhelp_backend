<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;
use App\Service\CMS\Admin\AdminUserTimelineService;
use App\Service\CMS\Admin\Timeline\TimelineWindow;

/**
 * Reading a page of the participant timeline in a kernel test, the way a client receives it, and picking events out of it.
 *
 * A page read from the service holds `stdClass` for an event without references (the answer must send `{}`); the page a
 * client reads has none. {@see self::timelinePage()} returns the JSON shape, so a test reads what the client reads.
 *
 * The using class must be a {@see QaKernelTestCase} that also uses {@see InteractsWithActionPlanning} (it makes the caller
 * of the service with `actAs()`).
 */
trait ReadsTimelinePages
{
    /**
     * The timeline of a participant, as the person (a user or an id) reads it, in the shape a client receives.
     *
     * @param array<string, string> $query the query of the request (`limit`, `kinds`, `cursor`, ...)
     *
     * @return array<string, mixed>
     */
    private function timelinePage(User|int $caller, User|int $participant, array $query = ['limit' => '200']): array
    {
        $callerId = $caller instanceof User ? (int) $caller->getId() : $caller;
        $this->actAs($callerId);
        $page = $this->service(AdminUserTimelineService::class)->timeline(
            $callerId,
            $participant instanceof User ? (int) $participant->getId() : $participant,
            TimelineWindow::fromQuery($query),
        );

        return self::asArray(json_decode(json_encode($page, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<array<string, mixed>>
     */
    private function events(array $page): array
    {
        return array_map(static fn (mixed $event): array => self::asArray($event), self::asList($page['events'] ?? null));
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<string>
     */
    private function ids(array $page): array
    {
        return array_map(static fn (array $event): string => self::asString($event['id'] ?? null), $this->events($page));
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return array<string, mixed>
     */
    private function event(array $page, string $id): array
    {
        foreach ($this->events($page) as $event) {
            if (($event['id'] ?? null) === $id) {
                return $event;
            }
        }
        self::fail(sprintf('The timeline has no event "%s"; it has: %s', $id, implode(', ', $this->ids($page))));
    }

    /** @param array<string, mixed> $page */
    private function assertNoEvent(array $page, string $id): void
    {
        self::assertNotContains($id, $this->ids($page), sprintf('The timeline must not have "%s"', $id));
    }

    /** @param array<string, mixed> $page */
    private function assertNewestFirst(array $page): void
    {
        $times = array_map(static fn (array $event): int => (int) strtotime(self::asString($event['at'] ?? null)), $this->events($page));
        $newestFirst = $times;
        rsort($newestFirst);
        self::assertSame($newestFirst, $times, 'The events are ordered newest first.');
    }

    /**
     * @param array<string, mixed> $page
     *
     * @return list<array<string, mixed>>
     */
    private function ofKind(array $page, string $kind): array
    {
        return array_values(array_filter($this->events($page), static fn (array $event): bool => ($event['kind'] ?? null) === $kind));
    }

    /**
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private function linksOf(array $event): array
    {
        return self::asArray($event['links'] ?? null);
    }

    /**
     * A key that is there and holds null (`$map[$key] ?? 'x'` cannot tell a null from a key that is missing).
     *
     * @param array<string, mixed> $map
     */
    private static function assertNullAt(array $map, string $key, string $message): void
    {
        self::assertArrayHasKey($key, $map, $message . ' (the key must be there)');
        self::assertNull($map[$key], $message);
    }

    /**
     * What an event holds under a key of its `detail`.
     *
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private function detailOf(array $event, string $key): array
    {
        return self::asArray(self::asArray($event['detail'] ?? null)[$key] ?? null);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The part of the timeline one request asks for: a time range (`from`, `to`), the kinds of event (`kinds`), one action
 * (`action_id`), the place to continue from (`cursor`) and how many events fit on a page (`limit`). Newest first, always.
 *
 * Times are UTC. A date without a time means the whole day: `from` starts at its first second, `to` ends at its last.
 * An offset (`+01:00`, `Z`) is honoured; in a URL the plus sign must be written `%2B`.
 *
 * `action_id` narrows the timeline to the events that name that action, whatever version of it: its jobs and the skips of
 * its triggers. The filter is part of the request, not of the cursor: a client sends it again with every page.
 */
final readonly class TimelineWindow
{
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 200;

    /** The largest id a row of `actions` can have (a signed 32-bit integer). */
    private const MAX_ACTION_ID = 2147483647;

    private const MOMENT_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d{1,6})?(Z|[+-]\d{2}:?\d{2})?)?$/';

    /**
     * @param int|null $from first second to show (inclusive), as a Unix time; null: no lower bound
     * @param int|null $to last second to show (inclusive), as a Unix time; null: no upper bound
     * @param list<TimelineKind> $kinds the kinds to show; empty: every kind
     * @param int|null $actionId only the events that name this action (its jobs and trigger skips); null: every event
     */
    public function __construct(
        public ?int $from,
        public ?int $to,
        public array $kinds,
        public ?int $actionId,
        public ?TimelinePosition $cursor,
        public int $limit,
    ) {
    }

    /**
     * Reads the query string of the timeline route.
     *
     * @param array<string, mixed> $query the query parameters (`from`, `to`, `kinds`, `action_id`, `cursor`, `limit`)
     *
     * @throws ServiceException 400 when a parameter cannot be understood; the `field` of the data names it
     */
    public static function fromQuery(array $query): self
    {
        $from = self::moment($query, 'from', false);
        $to = self::moment($query, 'to', true);
        if ($from !== null && $to !== null && $from > $to) {
            throw self::invalid('from', '"from" must not be later than "to".');
        }

        return new self($from, $to, self::kinds($query), self::actionId($query), self::cursor($query), self::limit($query));
    }

    /** True when the request wants this kind of event (no `kinds` filter wants all). */
    public function wants(TimelineKind $kind): bool
    {
        return $this->kinds === [] || in_array($kind, $this->kinds, true);
    }

    /** True when the request wants at least one of these kinds. */
    public function wantsAny(TimelineKind ...$kinds): bool
    {
        foreach ($kinds as $kind) {
            if ($this->wants($kind)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $query */
    private static function moment(array $query, string $field, bool $endOfDay): ?int
    {
        $raw = self::text($query, $field);
        if ($raw === null) {
            return null;
        }

        $raw = trim($raw);
        if (preg_match(self::MOMENT_PATTERN, $raw, $match) !== 1 || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            throw self::invalid($field, sprintf('"%s" must be a date (2026-11-01) or a date and time (2026-11-01T10:30:00Z).', $field));
        }

        $hour = $match[4] ?? '';
        $minute = $match[5] ?? '';
        $second = $match[6] ?? '';
        $dateOnly = $hour === '';
        if (!$dateOnly && ((int) $hour > 23 || (int) $minute > 59 || (int) $second > 59)) {
            throw self::invalid($field, sprintf('"%s" has an hour, minute or second that does not exist.', $field));
        }

        try {
            $moment = new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw self::invalid($field, sprintf('"%s" is not a date this timeline understands.', $field));
        }

        return $dateOnly && $endOfDay ? $moment->modify('+1 day')->getTimestamp() - 1 : $moment->getTimestamp();
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<TimelineKind>
     */
    private static function kinds(array $query): array
    {
        if (!array_key_exists('kinds', $query)) {
            return [];
        }

        $raw = $query['kinds'];
        $names = [];
        foreach (is_array($raw) ? $raw : [$raw] as $value) {
            if (!is_scalar($value)) {
                throw self::invalid('kinds', '"kinds" must be a comma separated list of event kinds.');
            }
            foreach (explode(',', (string) $value) as $name) {
                $name = trim($name);
                if ($name !== '') {
                    $names[$name] = $name;
                }
            }
        }

        $kinds = [];
        foreach ($names as $name) {
            $kind = TimelineKind::tryFrom($name);
            if ($kind === null) {
                throw self::invalid('kinds', sprintf('"%s" is not an event kind. Known kinds: %s.', $name, implode(', ', TimelineKind::values())));
            }
            $kinds[] = $kind;
        }

        return $kinds;
    }

    /**
     * The action the request is narrowed to. A blank value means no filter, as for `limit` and `cursor`; any other value
     * must be the number of an action (whether such an action exists, or may be seen, is not told here).
     *
     * @param array<string, mixed> $query
     */
    private static function actionId(array $query): ?int
    {
        $raw = self::text($query, 'action_id');
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $raw = trim($raw);
        if (preg_match('/^[1-9]\d{0,9}$/', $raw) !== 1 || (int) $raw > self::MAX_ACTION_ID) {
            throw self::invalid('action_id', '"action_id" must be the number of an action.');
        }

        return (int) $raw;
    }

    /** @param array<string, mixed> $query */
    private static function cursor(array $query): ?TimelinePosition
    {
        $raw = self::text($query, 'cursor');
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        try {
            return TimelinePosition::decode(trim($raw));
        } catch (\InvalidArgumentException) {
            throw self::invalid('cursor', '"cursor" is not one this timeline gave out. Start again without a cursor.');
        }
    }

    /** @param array<string, mixed> $query */
    private static function limit(array $query): int
    {
        $raw = self::text($query, 'limit');
        if ($raw === null || trim($raw) === '') {
            return self::DEFAULT_LIMIT;
        }

        if (preg_match('/^[1-9]\d{0,5}$/', trim($raw)) !== 1 || (int) trim($raw) > self::MAX_LIMIT) {
            throw self::invalid('limit', sprintf('"limit" must be a whole number from 1 to %d.', self::MAX_LIMIT));
        }

        return (int) trim($raw);
    }

    /** @param array<string, mixed> $query */
    private static function text(array $query, string $field): ?string
    {
        if (!array_key_exists($field, $query)) {
            return null;
        }
        $value = $query[$field];
        if (!is_scalar($value)) {
            throw self::invalid($field, sprintf('"%s" must be a single value.', $field));
        }

        return (string) $value;
    }

    private static function invalid(string $field, string $message): ServiceException
    {
        return ServiceException::withText('invalid_timeline_window', $message, Response::HTTP_BAD_REQUEST, ['field' => $field]);
    }
}

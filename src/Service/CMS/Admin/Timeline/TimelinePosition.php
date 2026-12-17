<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

/**
 * Where an event stands in the timeline: the second it happened, then the stream it comes from, then its number in
 * that stream, then its place among the events one row of the stream makes. The four numbers give every event one
 * fixed place, also among events of the same second, which is what makes the cursor exact: a page ends after an event,
 * the next one starts right behind it, and nothing is shown twice or skipped.
 *
 * Streams rank higher the later a thing happens in the chain a record starts (a record is saved, a trigger skips, a job
 * is planned, a job ends), so within one second the newest part of a chain is listed first.
 */
final readonly class TimelinePosition
{
    public const RANK_RECORD = 1;
    public const RANK_MEMBERSHIP = 2;
    public const RANK_TRIGGER = 3;
    public const RANK_JOB_PLANNED = 4;
    public const RANK_JOB_CONVERTED = 5;
    public const RANK_JOB_OUTCOME = 6;
    public const RANK_JOB_OPENED = 7;
    public const RANK_ACTIVITY = 8;

    private const CURSOR_PREFIX = 'v1';

    public function __construct(
        public int $seconds,
        public int $rank,
        public int $key,
        public int $sub = 0,
    ) {
    }

    /** Negative when this position is older than the other, positive when newer, 0 when it is the same place. */
    public function compare(self $other): int
    {
        return [$this->seconds, $this->rank, $this->key, $this->sub] <=> [$other->seconds, $other->rank, $other->key, $other->sub];
    }

    /** The moment as the API states it (UTC, ISO 8601). */
    public function at(): string
    {
        return (new \DateTimeImmutable('@' . $this->seconds))->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }

    /** The opaque cursor that names this place: the next page starts right behind it. */
    public function encode(): string
    {
        $raw = sprintf('%s.%d.%d.%d.%d', self::CURSOR_PREFIX, $this->seconds, $this->rank, $this->key, $this->sub);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * @throws \InvalidArgumentException when the text is not a cursor this class made
     */
    public static function decode(string $cursor): self
    {
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($raw === false
            || preg_match('/^' . self::CURSOR_PREFIX . '\.(\d{1,12})\.([1-9]\d?)\.(\d{1,18})\.(\d{1,6})$/', $raw, $match) !== 1
            || (int) $match[2] > self::RANK_ACTIVITY
        ) {
            throw new \InvalidArgumentException('The cursor is not one this timeline gave out.');
        }

        return new self((int) $match[1], (int) $match[2], (int) $match[3], (int) $match[4]);
    }
}

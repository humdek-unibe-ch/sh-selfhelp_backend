<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

/**
 * The small pieces every timeline stream shares: the time range and cursor of a request as a SQL condition, and the
 * conversion of what the database returns.
 */
final class TimelineSql
{
    /**
     * The condition that keeps what a request asks for: inside `from`..`to`, and strictly older than the cursor.
     *
     * The cursor names a place ({@see TimelinePosition}); a stream of rank R holds the events older than that place:
     * all of an older second, the earlier-ranked ones of the same second, and (in the same second and stream) those
     * with a smaller key. `$timeColumn` is compared as a UTC `DATETIME`; `$keyExpression` is the number of the row in
     * its stream.
     *
     * A stream whose row makes one event gets the exact condition: the event of the cursor itself is never read again.
     * A stream whose row can make several events (they share the key and differ in their `sub`) passes `$sharedKey`: the
     * row of the cursor is read again, because its remaining events are still to come, and the caller drops the events
     * that are not older than the cursor ({@see self::inside()}).
     *
     * @param array<string, mixed> $parameters receives the named parameters the condition uses
     * @param string $prefix prefix of those parameter names, unique per query
     * @param bool $sharedKey true when one row of the stream can make several events
     *
     * @return string a condition that starts with ` AND `, or an empty string when the request narrows nothing
     */
    public static function window(string $timeColumn, string $keyExpression, int $rank, TimelineWindow $window, string $prefix, array &$parameters, bool $sharedKey = false): string
    {
        $conditions = [];
        if ($window->from !== null) {
            $conditions[] = sprintf('%s >= :%s_from', $timeColumn, $prefix);
            $parameters[$prefix . '_from'] = self::utc($window->from);
        }
        if ($window->to !== null) {
            $conditions[] = sprintf('%s <= :%s_to', $timeColumn, $prefix);
            $parameters[$prefix . '_to'] = self::utc($window->to);
        }

        $cursor = $window->cursor;
        if ($cursor !== null) {
            $parameters[$prefix . '_cursor_at'] = self::utc($cursor->seconds);
            if ($rank < $cursor->rank) {
                $conditions[] = sprintf('%s <= :%s_cursor_at', $timeColumn, $prefix);
            } elseif ($rank === $cursor->rank) {
                $parameters[$prefix . '_cursor_key'] = $cursor->key;
                $conditions[] = sprintf(
                    '(%1$s < :%2$s_cursor_at OR (%1$s = :%2$s_cursor_at AND %3$s %4$s :%2$s_cursor_key))',
                    $timeColumn,
                    $prefix,
                    $keyExpression,
                    $sharedKey ? '<=' : '<',
                );
            } else {
                $conditions[] = sprintf('%s < :%s_cursor_at', $timeColumn, $prefix);
            }
        }

        return $conditions === [] ? '' : ' AND ' . implode(' AND ', $conditions);
    }

    /**
     * The condition that keeps the rows of the one action a request is narrowed to (`action_id`): the column holds the id of
     * the action, so a row of any version of it matches. A request that names no action narrows nothing.
     *
     * The condition is part of each stream's query, before its `LIMIT`, so a page and its cursor follow the filtered stream.
     *
     * @param string $actionColumn the column of the stream that holds the id of the action
     * @param array<string, mixed> $parameters receives the named parameter the condition uses
     * @param string $prefix prefix of that parameter name, unique per query
     *
     * @return string a condition that starts with ` AND `, or an empty string when the request names no action
     */
    public static function action(string $actionColumn, TimelineWindow $window, string $prefix, array &$parameters): string
    {
        if ($window->actionId === null) {
            return '';
        }

        $parameters[$prefix . '_action'] = $window->actionId;

        return sprintf(' AND %s = :%s_action', $actionColumn, $prefix);
    }

    /** Whether a position lies inside the request: in the range and strictly older than the cursor. Used where a stream is cut in PHP. */
    public static function inside(TimelinePosition $position, TimelineWindow $window): bool
    {
        if ($window->from !== null && $position->seconds < $window->from) {
            return false;
        }
        if ($window->to !== null && $position->seconds > $window->to) {
            return false;
        }

        return $window->cursor === null || $position->compare($window->cursor) < 0;
    }

    /** A Unix time as the UTC `DATETIME` text MySQL compares. */
    public static function utc(int $seconds): string
    {
        return (new \DateTimeImmutable('@' . $seconds))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** The Unix time of a UTC `DATETIME` the database returned (null or unreadable: null). */
    public static function seconds(mixed $value): ?int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (!is_string($value) || $value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));

        return $parsed === false ? null : $parsed->getTimestamp();
    }

    /** A UTC `DATETIME` the database returned as the API states a moment (ISO 8601, UTC); null when it is none. */
    public static function iso(mixed $value): ?string
    {
        $seconds = self::seconds($value);

        return $seconds === null ? null : (new \DateTimeImmutable('@' . $seconds))->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }

    /** A whole number from a database value; the fallback when it is none. */
    public static function int(mixed $value, int $fallback = 0): int
    {
        return is_numeric($value) ? (int) $value : $fallback;
    }

    /** A whole number from a database value, null when it is none. */
    public static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /** A text from a database value, null when it is none or empty. */
    public static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A JSON object or list from a database value, null when it is none.
     *
     * @return array<array-key, mixed>|null
     */
    public static function json(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Narrows a mixed row to the string-keyed map the sources read from it.
     *
     * @param array<array-key, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function keyed(array $row): array
    {
        $keyed = [];
        foreach ($row as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

/**
 * The draw of contract C9, algorithm `hmac-sha256-v1`: a pure function of (seed, sequence, position, candidates).
 *
 * The candidates are shuffled with Fisher-Yates. Every random number comes from the stream
 * `HMAC-SHA256(key = seed, message = "<sequence>:<position>:<counter>")`, eight bytes at a time (counter 0, 1, 2, ...),
 * reduced to the needed range by rejection sampling, so there is no modulo bias. The first `count` candidates of the
 * shuffle are the pick. Nothing here reads a clock, a database or `random_int`: the same inputs give the same pick on
 * any machine, which is what lets a paper reproduce the assignments of a study from its seed.
 */
final class SeededDraw
{
    /**
     * @param list<string> $candidates in the order of the blocks of the action
     * @return list<string>
     */
    public static function pick(string $seed, string $sequence, int $position, array $candidates, int $count): array
    {
        $items = $candidates;
        $size = count($items);
        $stream = new self($seed, $sequence . ':' . $position);

        for ($index = $size - 1; $index > 0; $index--) {
            $swap = $stream->below($index + 1);
            [$items[$index], $items[$swap]] = [$items[$swap], $items[$index]];
        }

        return array_slice($items, 0, max(0, $count));
    }

    private int $counter = 0;
    private string $buffer = '';

    private function __construct(
        private readonly string $seed,
        private readonly string $message,
    ) {
    }

    /** A number from 0 up to, not including, `$bound`. */
    private function below(int $bound): int
    {
        if ($bound <= 1) {
            return 0;
        }

        $limit = intdiv(PHP_INT_MAX, $bound) * $bound;
        do {
            $value = $this->next();
        } while ($value >= $limit);

        return $value % $bound;
    }

    /** The next 63 bit number of the stream. */
    private function next(): int
    {
        if (strlen($this->buffer) < 8) {
            $this->buffer .= hash_hmac('sha256', $this->message . ':' . $this->counter++, $this->seed, true);
        }
        $chunk = substr($this->buffer, 0, 8);
        $this->buffer = substr($this->buffer, 8);
        $unpacked = unpack('J', $chunk);

        $value = is_array($unpacked) ? ($unpacked[1] ?? 0) : 0;

        return is_int($value) ? $value & PHP_INT_MAX : 0;
    }
}

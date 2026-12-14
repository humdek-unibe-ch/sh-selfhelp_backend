<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Cache;

use App\Service\Cache\Core\CacheCounters;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Unit coverage for {@see CacheCounters}: atomic INCR (no get/set), first
 * increment is 1 (F458), missing key reads 0.
 */
final class CacheCountersTest extends TestCase
{
    public function testIncrementUsesTheAtomicCommand(): void
    {
        $recorder = new RedisCallRecorder();
        $client = new RecordingRedisClient($recorder);

        $counters = new CacheCounters(new NullLogger(), 't:', $client);
        self::assertSame(1, $counters->increment('k'));

        $commands = array_column($recorder->calls, 0);
        self::assertSame(['incr'], $commands);
        self::assertNotContains('get', $commands);
        self::assertNotContains('set', $commands);
        self::assertSame(['t:k'], $recorder->calls[0][1]);
    }

    public function testTheFirstIncrementIsOne(): void
    {
        $counters = CacheCounters::inMemory();
        self::assertSame(1, $counters->increment('first'));
    }

    public function testAMissingKeyReadsZero(): void
    {
        $counters = CacheCounters::inMemory();
        self::assertSame(0, $counters->get('missing'));
    }
}

/**
 * @internal
 */
final class RedisCallRecorder
{
    /** @var list<array{0: string, 1: list<mixed>}> */
    public array $calls = [];

    /** @param list<mixed> $args */
    public function record(string $command, array $args): void
    {
        $this->calls[] = [$command, $args];
    }
}

/**
 * @internal
 */
final class RecordingRedisClient
{
    public function __construct(private RedisCallRecorder $recorder)
    {
    }

    public function get(string $key): mixed
    {
        $this->recorder->record('get', [$key]);

        return false;
    }

    public function set(string $key, mixed $value): bool
    {
        $this->recorder->record('set', [$key, $value]);

        return true;
    }

    public function incr(string $key): int
    {
        $this->recorder->record('incr', [$key]);

        return 1;
    }

    public function del(string ...$keys): int
    {
        $this->recorder->record('del', array_values($keys));

        return count($keys);
    }
}

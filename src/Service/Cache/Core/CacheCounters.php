<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Cache\Core;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Atomic integer counters for {@see CacheService} generation bumps and statistics.
 *
 * Lives on the same Redis as the application cache (`cache.default_redis_provider`),
 * under {@see self::$prefix}. Not a second cache: only INCR/GET/DEL of integers.
 * There is no in-process fallback — a value kept in one PHP process would disagree
 * with the others about a generation.
 */
final class CacheCounters
{
    /**
     * @param object|null $redis the Redis connection the cache already uses (`\Redis`, a Predis client, ...)
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        #[Autowire(param: 'selfhelp.cache_counters.prefix')]
        private readonly string $prefix,
        #[Autowire(service: 'cache.default_redis_provider')]
        private readonly ?object $redis = null,
    ) {
    }

    /**
     * A counter store over a private array, for unit tests that build a {@see CacheService} with `new`.
     */
    public static function inMemory(): self
    {
        $store = new class {
            /** @var array<string, int> */
            public array $data = [];

            public function get(string $key): mixed
            {
                return array_key_exists($key, $this->data) ? (string) $this->data[$key] : false;
            }

            public function incr(string $key): int
            {
                $this->data[$key] = ($this->data[$key] ?? 0) + 1;

                return $this->data[$key];
            }

            public function del(string ...$keys): int
            {
                $removed = 0;
                foreach ($keys as $key) {
                    if (array_key_exists($key, $this->data)) {
                        unset($this->data[$key]);
                        ++$removed;
                    }
                }

                return $removed;
            }
        };

        return new self(new NullLogger(), '', $store);
    }

    /** Read a counter; a missing key is 0. */
    public function get(string $key): int
    {
        $value = $this->call('get', $this->fullKey($key));
        if ($value === null || $value === false) {
            return 0;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        return 0;
    }

    /**
     * Atomically add one (Redis INCR). The first increment of a key returns 1.
     *
     * @return int the new value
     */
    public function increment(string $key): int
    {
        $value = $this->call('incr', $this->fullKey($key));
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        throw new CacheCounterUnavailable('Redis INCR did not return an integer.');
    }

    /** Remove one or more counters. */
    public function delete(string ...$keys): void
    {
        if ($keys === []) {
            return;
        }
        $full = array_map(fn (string $key): string => $this->fullKey($key), $keys);
        $this->call('del', ...$full);
    }

    private function fullKey(string $key): string
    {
        return $this->prefix . $key;
    }

    /**
     * Run one Redis command on whichever client the cache uses (both name the commands alike, case-insensitively).
     */
    private function call(string $command, mixed ...$arguments): mixed
    {
        if ($this->redis === null) {
            throw new CacheCounterUnavailable('No Redis connection is configured for cache counters.');
        }

        $callable = [$this->redis, $command];
        if (!is_callable($callable)) {
            throw new CacheCounterUnavailable(sprintf('The Redis client has no "%s" command.', $command));
        }

        try {
            return $callable(...$arguments);
        } catch (\Throwable $e) {
            $this->logger->error('Cache counter Redis call failed.', [
                'command' => $command,
                'exception' => $e,
            ]);
            throw new CacheCounterUnavailable($e->getMessage(), 0, $e);
        }
    }
}

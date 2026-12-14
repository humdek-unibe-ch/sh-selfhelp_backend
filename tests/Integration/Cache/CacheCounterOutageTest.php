<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Cache;

use App\Service\Cache\Core\CacheCounters;
use App\Service\Cache\Core\CacheService;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

/**
 * While Redis counters are down: readers bypass the cache; a lost invalidation
 * is logged and does not throw (master decision, revision 2).
 */
final class CacheCounterOutageTest extends TestCase
{
    public function testAReaderBypassesTheCacheWhileCountersAreDown(): void
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $workerA = new CacheService($pool, null, null, null, CacheCounters::inMemory());
        $workerA->withCategory(CacheService::CATEGORY_PAGES)->getItem('k', static fn (): string => 'v1');

        $throwing = new CacheCounters(
            $this->recordingLogger(),
            'x:',
            $this->throwingRedisClient()
        );
        $workerB = new CacheService($pool, null, null, null, $throwing);

        $result = $workerB->withCategory(CacheService::CATEGORY_PAGES)->getItem('k', static fn (): string => 'v2');
        self::assertSame('v2', $result);

        // Pool still holds only v1 under A's generation key; B stored nothing.
        $still = $workerA->withCategory(CacheService::CATEGORY_PAGES)->getItem('k', static fn (): string => 'v3');
        self::assertSame('v1', $still, 'Worker A still hits the stored v1; B did not overwrite the pool.');
    }

    public function testALostInvalidationIsLoggedAndDoesNotThrow(): void
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $logger = $this->recordingLogger();
        $throwing = new CacheCounters(
            $logger,
            'x:',
            $this->throwingRedisClient()
        );
        $workerB = new CacheService($pool, $logger, null, null, $throwing);

        $workerB->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, 42);

        $found = false;
        foreach ($logger->records as $record) {
            if ($record['level'] === 'error' && $record['message'] === 'cache_invalidation_lost') {
                $found = true;
                self::assertArrayHasKey('key', $record['context']);
                break;
            }
        }
        self::assertTrue($found, 'Expected one error record cache_invalidation_lost with the key.');
    }

    private function throwingRedisClient(): object
    {
        return new class {
            public function get(string $key): never
            {
                throw new \RuntimeException('redis down');
            }

            public function incr(string $key): never
            {
                throw new \RuntimeException('redis down');
            }

            public function del(string ...$keys): never
            {
                throw new \RuntimeException('redis down');
            }
        };
    }

    /**
     * @return AbstractLogger&object{records: list<array{level: string, message: string, context: array<string, mixed>}>}
     */
    private function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $levelString = is_string($level) ? $level : (is_scalar($level) ? (string) $level : 'unknown');
                /** @var array<string, mixed> $safeContext */
                $safeContext = [];
                foreach ($context as $ctxKey => $ctxValue) {
                    if (is_string($ctxKey)) {
                        $safeContext[$ctxKey] = $ctxValue;
                    }
                }
                $this->records[] = [
                    'level' => $levelString,
                    'message' => is_string($message) ? $message : (string) $message,
                    'context' => $safeContext,
                ];
            }
        };
    }
}

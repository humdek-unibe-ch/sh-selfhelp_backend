<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Cache;

use App\Service\Cache\Core\CacheCounters;
use App\Service\Cache\Core\CacheService;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

/**
 * `cache_bypassed` is logged once per request and again after {@see CacheService::reset()} (F3-P3-A1).
 */
final class CacheBypassLogTest extends TestCase
{
    public function testABypassIsLoggedOncePerRequestAndAgainAfterReset(): void
    {
        $logger = $this->recordingLogger();
        $throwing = new CacheCounters($logger, 'x:', $this->throwingRedisClient());
        $cache = new CacheService(new TagAwareAdapter(new ArrayAdapter()), $logger, null, null, $throwing);
        $cache->reset();

        $cache->withCategory(CacheService::CATEGORY_PAGES)->getItem('a', static fn (): int => 1);
        $cache->withCategory(CacheService::CATEGORY_PAGES)->getItem('a', static fn (): int => 1);
        $cache->reset();
        $cache->withCategory(CacheService::CATEGORY_PAGES)->getItem('b', static fn (): int => 2);

        $bypassWarnings = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => $record['level'] === 'warning' && $record['message'] === 'cache_bypassed'
        ));
        self::assertCount(2, $bypassWarnings);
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

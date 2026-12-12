<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Cache;

use App\Service\Cache\Core\CacheCounters;
use App\Tests\Support\Cli\ChildProcessEnv;
use App\Tests\Support\QaKernelTestCase;
use Predis\Client;
use Psr\Log\NullLogger;

/**
 * Four overlapping processes must not lose increments (F654).
 */
final class CacheCountersRedisTest extends QaKernelTestCase
{
    public function testOverlappingIncrementsFromFourProcessesAreNotLost(): void
    {
        $prefixParam = self::getContainer()->getParameter('selfhelp.cache_counters.prefix');
        self::assertIsString($prefixParam);
        $prefix = $prefixParam;
        $key = 'qa_dbf_counter';

        $redisRaw = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL') ?: '';
        self::assertIsString($redisRaw);
        self::assertNotSame('', $redisRaw, 'REDIS_URL must be set for the Redis counter test.');
        $redisUrl = $redisRaw;

        $client = new Client($redisUrl);
        $counters = new CacheCounters(new NullLogger(), $prefix, $client);
        $counters->delete($key);

        $script = dirname(__DIR__, 2) . '/Support/Cli/increment-counter.php';
        $php = PHP_BINARY;
        $command = sprintf(
            '%s %s %s %s %d',
            escapeshellarg($php),
            escapeshellarg($script),
            escapeshellarg($prefix),
            escapeshellarg($key),
            500
        );

        $env = ChildProcessEnv::forTestKernel();
        $env['REDIS_URL'] = $redisUrl;

        /** @var list<resource> $processes */
        $processes = [];
        /** @var list<array{1?: resource, 2?: resource}> $pipesList */
        $pipesList = [];
        for ($i = 0; $i < 4; ++$i) {
            $pipes = [];
            $process = proc_open(
                $command,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env
            );
            self::assertIsResource($process, 'Failed to start child process ' . $i);
            $processes[] = $process;
            $pipesList[] = $pipes;
        }

        foreach ($processes as $i => $process) {
            $stdout = stream_get_contents($pipesList[$i][1]);
            $stderr = stream_get_contents($pipesList[$i][2]);
            fclose($pipesList[$i][1]);
            fclose($pipesList[$i][2]);
            $code = proc_close($process);
            self::assertSame(0, $code, "Child {$i} failed (stdout={$stdout}, stderr={$stderr})");
        }

        self::assertSame(2000, $counters->get($key));
        $counters->delete($key);
    }
}

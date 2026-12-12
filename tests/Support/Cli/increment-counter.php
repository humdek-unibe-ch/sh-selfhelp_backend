<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

/*
 * Child process for CacheCountersRedisTest: boot nothing but CacheCounters with
 * a Predis client and increment a key N times.
 *
 *   php increment-counter.php <prefix> <key> <times>
 */

use App\Service\Cache\Core\CacheCounters;
use Predis\Client;
use Psr\Log\NullLogger;

$prefix = $argv[1] ?? '';
$key = $argv[2] ?? '';
$times = (int) ($argv[3] ?? 0);

if ($prefix === '' || $key === '' || $times < 1) {
    fwrite(STDERR, "usage: increment-counter.php <prefix> <key> <times>\n");
    exit(1);
}

$redisUrl = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL') ?: '';
if (!is_string($redisUrl) || $redisUrl === '') {
    fwrite(STDERR, "REDIS_URL is required\n");
    exit(1);
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$client = new Client($redisUrl);
$counters = new CacheCounters(new NullLogger(), $prefix, $client);
for ($i = 0; $i < $times; ++$i) {
    $counters->increment($key);
}

echo "ok\n";

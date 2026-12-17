<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Config;

use App\Tests\Support\QaKernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The test cache prefix includes TEST_TOKEN, so two test databases on one Redis
 * (or one filesystem pool root) never share keys (F368, F463).
 */
final class CachePrefixSeedTest extends QaKernelTestCase
{
    protected function tearDown(): void
    {
        // KernelTestCase::tearDown boots the kernel once more to shut it down, which sets trusted hosts again.
        parent::tearDown();
        Request::setTrustedHosts([]);
    }

    public function testPrefixHoldsTheToken(): void
    {
        $container = self::getContainer();
        $envToken = $_ENV['TEST_TOKEN'] ?? $_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
        $token = is_string($envToken) ? $envToken : '';
        self::assertNotSame('', $token, 'TEST_TOKEN must be set for this check');

        if ($container->hasParameter('cache.prefix.seed')) {
            $seed = $container->getParameter('cache.prefix.seed');
        } else {
            $holder = $container->get('tpfwb.cache.prefix_seed');
            self::assertInstanceOf(\ArrayObject::class, $holder);
            $seed = $holder['seed'] ?? null;
        }
        self::assertIsString($seed);
        self::assertStringContainsString($token, $seed);
        self::assertSame('tpfwb_test' . $token, $seed);

        $global = $container->get('cache.global');
        $adapter = $global;
        if ($adapter instanceof \Symfony\Component\Cache\Adapter\TagAwareAdapter) {
            $poolProperty = new \ReflectionProperty($adapter, 'pool');
            $adapter = $poolProperty->getValue($adapter);
        }
        self::assertIsObject($adapter);
        $namespace = null;
        for ($ref = new \ReflectionObject($adapter); $ref !== false; $ref = $ref->getParentClass()) {
            if ($ref->hasProperty('namespace')) {
                $namespace = $ref->getProperty('namespace')->getValue($adapter);
                break;
            }
        }
        self::assertIsString($namespace);
        self::assertStringContainsString($token, $namespace);
    }
}

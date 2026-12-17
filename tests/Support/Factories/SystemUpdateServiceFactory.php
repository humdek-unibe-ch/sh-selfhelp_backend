<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Factories;

use App\Repository\Plugin\PluginRepository;
use App\Repository\System\SystemUpdateOperationRepository;
use App\Service\Auth\UserContextService;
use App\Service\System\SystemInstanceService;
use App\Service\System\SystemRegistryReader;
use App\Service\System\SystemUpdateManagerLoop;
use App\Service\System\SystemUpdatePreflight;
use App\Service\System\SystemUpdateService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * Builds a {@see SystemUpdateService} with its {@see SystemUpdatePreflight} and {@see SystemUpdateManagerLoop} from
 * the doubles the unit tests pass, wired as the container wires them (task 2026-12-08-architecture-cleanup part 10).
 */
final class SystemUpdateServiceFactory
{
    public static function create(
        SystemInstanceService $instance,
        SystemUpdateOperationRepository $operations,
        PluginRepository $pluginRepository,
        SystemRegistryReader $registry,
        UserContextService $userContext,
        EntityManagerInterface $entityManager,
        LoggerInterface $logger,
        CacheItemPoolInterface $cache,
        string $managerToken = '',
        ?\DateTimeImmutable $now = null,
        ?ClockInterface $clock = null,
    ): SystemUpdateService {
        $clock ??= new NativeClock();
        $preflight = new SystemUpdatePreflight($instance, $pluginRepository, $registry);
        $managerLoop = new SystemUpdateManagerLoop(
            $instance,
            $operations,
            $preflight,
            $entityManager,
            $logger,
            $cache,
            $clock,
            $managerToken,
            $now,
        );

        return new SystemUpdateService($instance, $registry, $preflight, $managerLoop, $userContext, $entityManager, $logger, $clock);
    }
}

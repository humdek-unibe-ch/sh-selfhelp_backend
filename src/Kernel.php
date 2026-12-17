<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App;

use App\DependencyInjection\Compiler\CachePrefixSeedPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    protected function build(ContainerBuilder $container): void
    {
        // After CachePoolPass (priority 32): namespaces are already hashed.
        $container->addCompilerPass(new CachePrefixSeedPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 0);
    }
}


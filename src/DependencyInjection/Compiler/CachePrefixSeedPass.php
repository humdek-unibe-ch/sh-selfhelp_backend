<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Appends TEST_TOKEN to the test cache prefix and every adapter namespace.
 *
 * FrameworkExtension inlines `cache.prefix_seed` at compile time, so
 * `env(default::TEST_TOKEN)` cannot sit in `framework.cache.prefix_seed`.
 * Service arguments still resolve env at runtime, which is what keeps two
 * test databases on one Redis (or one filesystem pool root) apart (F368, F463).
 */
final class CachePrefixSeedPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if ('test' !== $container->getParameter('kernel.environment')) {
            return;
        }

        $token = $container->resolveEnvPlaceholders('%env(default::TEST_TOKEN)%', true);
        if (!\is_string($token)) {
            return;
        }

        $container->setParameter('cache.prefix.seed', 'tpfwb_test' . $token);

        foreach ($container->findTaggedServiceIds('cache.pool') as $id => $_) {
            $this->prefixNamespace($container->findDefinition($id), $token);
        }
    }

    private function prefixNamespace(Definition $definition, string $token): void
    {
        foreach ($definition->getArguments() as $index => $argument) {
            if (\is_string($argument) && 1 === preg_match('/^[A-Za-z0-9_-]{10}$/', $argument)) {
                $definition->setArgument($index, $token . $argument);
            }
        }
    }
}

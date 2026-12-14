<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Versioning;

use App\Plugin\Versioning\PluginCompatibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Pins the documented semantics of the single backend compatibility helper
 * (audit fix #5) so the rule can never drift between the version summary, the
 * core-update preflight, the registry resolver, and the manifest validator. The
 * exact contract is documented in
 * `docs/developer/26-plugin-compatibility-rules.md`.
 */
#[Group('plugin')]
final class PluginCompatibilityTest extends TestCase
{
    public function testCoreSatisfiedTreatsEmptyOrNullRangeAsUnconstrained(): void
    {
        self::assertTrue(PluginCompatibility::coreSatisfied('0.1.0', null));
        self::assertTrue(PluginCompatibility::coreSatisfied('0.1.0', ''));
        self::assertTrue(PluginCompatibility::coreSatisfied('0.1.0', '  '));
        self::assertTrue(PluginCompatibility::coreSatisfied('99.9.9', '*'));
    }

    public function testCoreSatisfiedHonoursPre1xMinorBoundary(): void
    {
        // Pre-1.0 every MINOR is breaking: >=0.1.0 <0.2.0 admits patches but not 0.2.0.
        self::assertTrue(PluginCompatibility::coreSatisfied('0.1.5', '>=0.1.0 <0.2.0'));
        self::assertFalse(PluginCompatibility::coreSatisfied('0.2.0', '>=0.1.0 <0.2.0'));
    }

    public function testPluginApiSatisfiedMirrorsCoreAxis(): void
    {
        self::assertTrue(PluginCompatibility::pluginApiSatisfied('0.1.0', null));
        self::assertTrue(PluginCompatibility::pluginApiSatisfied('0.1.0', '>=0.1.0 <0.2.0'));
        self::assertFalse(PluginCompatibility::pluginApiSatisfied('0.2.0', '>=0.1.0 <0.2.0'));
    }

    /**
     * R1-D2: a bare `pluginApiVersion` is a minimum within the same major, as `isPluginApiCompatible` of
     * `@tpfwb/shared` reads it in the web runtime; an explicit range keeps its semver meaning.
     *
     * @return iterable<string, array{string, string, bool}> host, declared, accepted
     */
    public static function pluginApiDeclarations(): iterable
    {
        // Rule 7.20 on the rebrand host line (plugin API 0.1.0).
        yield 'host 0.1.0: the same version' => ['0.1.0', '0.1.0', true];
        yield 'host 0.1.0: a newer patch than the host' => ['0.1.0', '0.1.1', false];
        yield 'host 0.1.0: a newer minor than the host' => ['0.1.0', '0.2.0', false];
        yield 'host 0.1.0: another major' => ['0.1.0', '1.0.0', false];
        yield 'host 0.1.0: empty declaration' => ['0.1.0', '', true];
        yield 'host 0.1.0: greater-or-equal range' => ['0.1.0', '>=0.1.0', true];

        // Algorithm cases on other host lines (not the product floor).
        yield 'bare, older minor on a 0.x host' => ['0.2.0', '0.1.0', true];
        yield 'bare, the same version' => ['0.2.0', '0.2.0', true];
        yield 'bare, a newer minor than the host' => ['0.2.0', '0.3.0', false];
        yield 'bare, a newer patch than the host' => ['0.2.0', '0.2.1', false];
        yield 'bare, another major' => ['0.2.0', '1.0.0', false];
        yield 'caret range keeps its meaning' => ['0.2.0', '^0.1.0', false];
        yield 'or range keeps its meaning' => ['0.2.0', '0.1.0 || 0.3.0', false];
        yield 'bare, older minor, same major 1' => ['1.4.0', '1.2.0', true];
        yield 'bare, next major' => ['1.4.0', '2.0.0', false];
        yield 'bare, older major' => ['1.4.0', '0.9.0', false];
        yield 'host 0.3.0: the same version' => ['0.3.0', '0.3.0', true];
        yield 'host 0.3.0: an older minor' => ['0.3.0', '0.2.0', true];
        yield 'host 0.3.0: a newer patch than the host' => ['0.3.0', '0.3.1', false];
        yield 'host 0.3.1: the patch below it' => ['0.3.1', '0.3.0', true];
        yield 'host 0.3.1: the next patch' => ['0.3.1', '0.3.2', false];
    }

    #[DataProvider('pluginApiDeclarations')]
    public function testABarePluginApiVersionIsAMinimumWithinTheMajor(string $host, string $declared, bool $accepted): void
    {
        self::assertSame($accepted, PluginCompatibility::pluginApiSatisfied($host, $declared));
    }

    public function testManifestCoreRangeReadsCompatibilityTpfwbOnly(): void
    {
        self::assertSame(
            '>=0.1.0 <0.2.0',
            PluginCompatibility::manifestCoreRange(['compatibility' => ['tpfwb' => '>=0.1.0 <0.2.0']]),
            'the manifest field compatibility.tpfwb',
        );
        self::assertNull(
            PluginCompatibility::manifestCoreRange(['compatibility' => ['core' => '>=0.1.0 <0.3.0']]),
            'compatibility.core is the key of a registry release document, not of a manifest',
        );
        self::assertSame(
            '>=0.1.0 <0.2.0',
            PluginCompatibility::manifestCoreRange([
                'compatibility' => ['tpfwb' => '>=0.1.0 <0.2.0', 'core' => '>=0.1.0 <0.9.0'],
            ]),
            'tpfwb alone counts when both are present',
        );
        self::assertNull(PluginCompatibility::manifestCoreRange([]));
        self::assertNull(PluginCompatibility::manifestCoreRange(['compatibility' => ['pluginApi' => '>=0.1.0']]));
    }

    public function testIsManifestCoreCompatibleCombinesResolutionAndRangeCheck(): void
    {
        $manifest = ['compatibility' => ['tpfwb' => '>=0.1.0 <0.2.0']];

        self::assertTrue(PluginCompatibility::isManifestCoreCompatible($manifest, '0.1.9'));
        self::assertFalse(PluginCompatibility::isManifestCoreCompatible($manifest, '0.2.0'));
        // A manifest that declares no core range opts out of the gate.
        self::assertTrue(PluginCompatibility::isManifestCoreCompatible([], '0.2.0'));
    }
}

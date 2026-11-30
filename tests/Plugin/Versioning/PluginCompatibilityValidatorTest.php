<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Versioning;

use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Versioning\PluginCompatibilityValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Version-scheme reconciliation regression for the pre-release `0.1.0`
 * ecosystem (SelfHelp Manager / Docker Distribution MVP).
 *
 * Nothing has shipped yet, so every axis (core CMS, plugin SDK API) starts at
 * `0.1.0`. Per SemVer, a pre-1.0 MINOR bump (`0.1.x -> 0.2.0`) is breaking, so
 * the reference official plugin declares `compatibility.selfhelp:
 * ">=0.1.0 <0.2.0"` and `pluginApiVersion: "0.1.0"`. These tests pin that the
 * plugin resolves against the CURRENT `0.1.x` core + SDK scheme and that the
 * next MINOR/MAJOR core (and a mismatched SDK contract) are correctly blocked.
 */
#[Group('plugin')]
final class PluginCompatibilityValidatorTest extends TestCase
{
    /**
     * Mirrors the real `plugins/sh2-shp-survey-js/plugin.json` compatibility
     * block (the reference official plugin). The plugin keeps its own product
     * version (`0.2.20`); only the host-facing compatibility axes track the
     * reconciled `0.1.x` scheme.
     */
    private function officialPluginManifest(): PluginManifest
    {
        return new PluginManifest([
            'id' => 'sh2-shp-survey-js',
            'version' => '0.2.20',
            'pluginApiVersion' => '0.1.0',
            'compatibility' => ['selfhelp' => '>=0.1.0 <0.2.0'],
        ]);
    }

    public function testOfficialPluginResolvesAgainstCurrentCoreVersion(): void
    {
        $validator = new PluginCompatibilityValidator('0.1.0', '0.1.0');

        $report = $validator->check($this->officialPluginManifest());

        self::assertTrue($report['compatible']);
        self::assertSame('ok', $report['severity']);
        self::assertSame([], $report['reasons']);
        self::assertSame('ok', $report['checks']['cms']['status']);
        self::assertSame('ok', $report['checks']['sdk']['status']);
    }

    public function testOfficialPluginResolvesAgainstCorePatchRelease(): void
    {
        // A core PATCH bump (0.1.0 -> 0.1.5) stays inside the plugin's
        // `>=0.1.0 <0.2.0` range and keeps the same SDK, so it remains ok.
        $validator = new PluginCompatibilityValidator('0.1.5', '0.1.0');

        $report = $validator->check($this->officialPluginManifest());

        self::assertTrue($report['compatible']);
        self::assertSame('ok', $report['severity']);
    }

    public function testNextMinorCoreIsRejectedAsBlocking(): void
    {
        // Pre-1.0 semantics: a MINOR bump (0.1.x -> 0.2.0) is breaking, so the
        // plugin's `<0.2.0` upper bound makes the update blocking.
        $validator = new PluginCompatibilityValidator('0.2.0', '0.1.0');

        $report = $validator->check($this->officialPluginManifest());

        self::assertFalse($report['compatible']);
        self::assertSame('blocking', $report['severity']);
        self::assertSame('blocking', $report['checks']['cms']['status']);
        self::assertNotSame([], $report['reasons']);
    }

    public function testFirstStableCoreIsRejectedAsBlocking(): void
    {
        $validator = new PluginCompatibilityValidator('1.0.0', '0.1.0');

        $report = $validator->check($this->officialPluginManifest());

        self::assertFalse($report['compatible']);
        self::assertSame('blocking', $report['severity']);
        self::assertSame('blocking', $report['checks']['cms']['status']);
    }

    public function testAHostSdkOlderThanThePluginNeedsIsBlocking(): void
    {
        // A bare `pluginApiVersion` is a minimum within the major (R1-D2): a host SDK
        // older than the plugin was built against, or of another major, is blocking.
        foreach (['0.0.9', '1.0.0'] as $hostSdk) {
            $validator = new PluginCompatibilityValidator('0.1.0', $hostSdk);

            $report = $validator->check($this->officialPluginManifest());

            self::assertFalse($report['compatible'], $hostSdk);
            self::assertSame('blocking', $report['severity'], $hostSdk);
            self::assertSame('blocking', $report['checks']['sdk']['status'], $hostSdk);
        }
    }

    /**
     * F332, F363: a bare `pluginApiVersion` is a minimum including the patch. The host of core 0.2.0 (plugin API
     * 0.3.0) accepts a plugin built against 0.3.0, 0.2.0 or 0.2.9 and refuses one that needs 0.3.1, 0.4.0 or 1.0.0.
     */
    public function testAPluginNeedingAPatchOrMinorAboveTheHostIsBlockingAndOneBelowIsNot(): void
    {
        $validator = new PluginCompatibilityValidator('0.2.0', '0.3.0');

        foreach (['0.3.0', '0.2.0', '0.2.9'] as $declared) {
            $report = $validator->check($this->manifestNeeding($declared));
            self::assertTrue($report['compatible'], $declared);
            self::assertSame('ok', $report['checks']['sdk']['status'], $declared);
        }

        foreach (['0.3.1', '0.4.0', '1.0.0'] as $declared) {
            $report = $validator->check($this->manifestNeeding($declared));
            self::assertFalse($report['compatible'], $declared);
            self::assertSame('blocking', $report['checks']['sdk']['status'], $declared);
        }
    }

    private function manifestNeeding(string $pluginApiVersion): PluginManifest
    {
        return new PluginManifest([
            'id' => 'sh2-shp-survey-js',
            'version' => '1.0.0',
            'pluginApiVersion' => $pluginApiVersion,
            'compatibility' => ['selfhelp' => '>=0.1.0'],
        ]);
    }

    public function testANewerHostSdkOfTheSameMajorStillAcceptsThePlugin(): void
    {
        // The plugin declares 0.1.0; a host at 0.2.0 is newer in the same major (R1-D2).
        $validator = new PluginCompatibilityValidator('0.1.0', '0.2.0');

        $report = $validator->check($this->officialPluginManifest());

        self::assertSame('ok', $report['checks']['sdk']['status']);
    }
}

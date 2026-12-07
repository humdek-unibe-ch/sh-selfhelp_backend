<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Manifest;

use App\Plugin\Manifest\PluginManifestValidator;
use PHPUnit\Framework\TestCase;

/**
 * Plugin API 0.5.0: a manifest has one name for each key. A route lists its permissions in `permissions`
 * (never `permission`), the core range is `compatibility.selfhelp` (never `compatibility.core`) and the
 * plugin API version is the top-level `pluginApiVersion` (never `compatibility.pluginApi`). The old names
 * are refused with a message that names the key to use. Real validator and canonical schema, DB-free.
 */
final class PluginManifestValidatorRetiredKeysTest extends TestCase
{
    private PluginManifestValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new PluginManifestValidator(\dirname(__DIR__, 3) . '/docs/plugins/plugin-manifest.schema.json');
    }

    public function testACanonicalManifestWithARouteIsAccepted(): void
    {
        self::assertSame([], $this->validator->validate($this->manifest()));
    }

    public function testARouteWithAPermissionStringIsRefusedNamingPermissions(): void
    {
        $manifest = $this->manifest();
        $manifest['apiRoutes'] = [[
            'name' => 'qa_ping',
            'path' => '/admin/plugins/qa-retired-probe/ping',
            'methods' => ['GET'],
            'controller' => 'Humdek\\QaRetiredProbeBundle\\Controller\\PingController::ping',
            'permission' => 'qa_retired.read',
        ]];

        $errors = $this->validator->validate($manifest);

        self::assertContains(
            '[apiRoutes.qa_ping.permission] a route declares its permissions in `permissions` (a list; one entry for one permission), not in `permission`.',
            $errors,
        );
        self::assertNotSame([], $errors, 'The schema refuses the unknown key too.');
    }

    public function testCompatibilityCoreIsRefusedNamingSelfhelp(): void
    {
        $manifest = $this->manifest();
        $manifest['compatibility'] = ['selfhelp' => '>=0.1.0', 'core' => '>=0.1.0'];

        self::assertContains(
            '[compatibility.core] is the key of a registry release document, not of a manifest; declare the core range as `compatibility.selfhelp`.',
            $this->validator->validate($manifest),
        );
    }

    public function testCompatibilityPluginApiIsRefusedNamingPluginApiVersion(): void
    {
        $manifest = $this->manifest();
        $manifest['compatibility'] = ['selfhelp' => '>=0.1.0', 'pluginApi' => '>=0.1.0'];

        self::assertContains(
            '[compatibility.pluginApi] is the key of a registry release document, not of a manifest; declare the plugin API version as the top-level `pluginApiVersion`.',
            $this->validator->validate($manifest),
        );
    }

    public function testAManifestWithoutTheTopLevelPluginApiVersionIsRefusedNamingTheKey(): void
    {
        $manifest = $this->manifest();
        unset($manifest['pluginApiVersion']);
        $manifest['compatibility'] = ['selfhelp' => '>=0.1.0', 'pluginApi' => '>=0.1.0'];

        $errors = $this->validator->validate($manifest);

        $required = array_filter($errors, static fn(string $error): bool => str_starts_with($error, '[pluginApiVersion]'));
        self::assertNotSame([], $required, 'The schema refuses the manifest naming the top-level pluginApiVersion key.');
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        return [
            'id' => 'qa-retired-probe',
            'name' => 'QA retired keys probe',
            'version' => '1.0.0',
            'pluginApiVersion' => '0.5.0',
            'compatibility' => ['selfhelp' => '>=0.1.0'],
            'security' => ['trustLevel' => 'untrusted', 'capabilities' => []],
            'permissions' => [['key' => 'qa_retired.read', 'description' => 'Read']],
            'apiRoutes' => [[
                'name' => 'qa_ping',
                'path' => '/admin/plugins/qa-retired-probe/ping',
                'methods' => ['GET'],
                'controller' => 'Humdek\\QaRetiredProbeBundle\\Controller\\PingController::ping',
                'permissions' => ['qa_retired.read'],
            ]],
        ];
    }
}

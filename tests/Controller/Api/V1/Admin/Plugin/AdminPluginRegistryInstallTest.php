<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin\Plugin;

use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * A registry install has one shape: the `registryEntry` of a version row carries the
 * `releaseUrl` of the signed release document. The retired inline entry (a `manifest` or
 * `manifestUrl` of its own, no `releaseUrl`) is refused with 400 before anything is
 * resolved, fetched or recorded.
 */
#[Group('plugin')]
final class AdminPluginRegistryInstallTest extends QaWebTestCase
{
    private const INSTALL_URI = '/cms-api/v1/admin/plugins/install';

    public function testAnInlineRegistryEntryWithoutAReleaseUrlIsRefused(): void
    {
        $envelope = $this->jsonRequest('POST', self::INSTALL_URI, [
            'source' => 'registry',
            'sourceName' => 'humdek-public',
            'registryEntry' => [
                'id' => 'qa-inline-plugin',
                'version' => '1.0.0',
                'manifestUrl' => 'https://registry.selfhelp.test/qa-inline-plugin/plugin.json',
                'manifest' => ['id' => 'qa-inline-plugin', 'name' => 'QA inline plugin', 'version' => '1.0.0'],
            ],
        ], $this->loginAsQaAdmin());

        $this->assertEnvelopeError($envelope, Response::HTTP_BAD_REQUEST);
    }

    public function testAnEmptyReleaseUrlIsRefused(): void
    {
        $envelope = $this->jsonRequest('POST', self::INSTALL_URI, [
            'source' => 'registry',
            'registryEntry' => ['releaseUrl' => ''],
        ], $this->loginAsQaAdmin());

        $this->assertEnvelopeError($envelope, Response::HTTP_BAD_REQUEST);
    }
}

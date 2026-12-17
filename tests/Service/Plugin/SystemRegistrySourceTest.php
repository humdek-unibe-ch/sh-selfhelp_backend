<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Plugin;

use App\Tests\Support\QaWebTestCase;

/**
 * The system plugin source URL is the env parameter only (D316, P4-A3).
 */
final class SystemRegistrySourceTest extends QaWebTestCase
{
    public function testSystemSourceUsesEnv(): void
    {
        $expected = self::getContainer()->getParameter('tpfwb.plugin_default_registry_url');
        self::assertIsString($expected);
        self::assertNotSame('', $expected);

        $data = $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', '/cms-api/v1/admin/plugins/sources', null, $this->loginAsQaAdmin()),
        );
        $sources = $data['sources'] ?? $data;
        self::assertIsArray($sources);

        $system = null;
        foreach ($sources as $row) {
            if (is_array($row) && ($row['isSystem'] ?? false) === true) {
                $system = $row;
                break;
            }
        }
        self::assertIsArray($system, 'The seeded system plugin source must exist.');
        self::assertSame($expected, $system['url'] ?? null);
    }
}

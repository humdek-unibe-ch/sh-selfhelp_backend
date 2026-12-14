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
 * D12: a plugin id may hold `_`. The admin GET route must match
 * `tpfwb-pl-survey_js` and answer the service 404 (`plugin_not_installed`),
 * not the router's bare 404.
 */
#[Group('security')]
final class AdminPluginUnderscoreIdRouteTest extends QaWebTestCase
{
    public function testGetWithUnderscorePluginIdAnswersService404(): void
    {
        $envelope = $this->jsonRequest(
            'GET',
            '/cms-api/v1/admin/plugins/tpfwb-pl-survey_js',
            null,
            $this->loginAsQaAdmin(),
        );

        self::assertSame(Response::HTTP_NOT_FOUND, $envelope['status']);
        self::assertSame('plugin_not_installed', $envelope['error']);
    }
}

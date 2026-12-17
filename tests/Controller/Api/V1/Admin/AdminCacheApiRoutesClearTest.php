<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Tests\Support\QaWebTestCase;

/**
 * The admin "clear API routes" call drops the compiled Symfony router, not only
 * the Redis category, so a newly added database route matches afterwards (F475).
 */
final class AdminCacheApiRoutesClearTest extends QaWebTestCase
{
    public function testCompiledRouterIsCleared(): void
    {
        $this->jsonRequest('GET', '/cms-api/v1/languages', null, $this->loginAsQaAdmin());

        $cacheDir = self::getContainer()->getParameter('kernel.cache_dir');
        self::assertIsString($cacheDir);
        $compiled = $cacheDir . DIRECTORY_SEPARATOR . 'url_matching_routes.php';
        self::assertFileExists($compiled, 'the first request must warm the compiled matcher');

        $envelope = $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/cache/api-routes/clear',
            [],
            $this->loginAsQaAdmin(),
        );
        $this->assertEnvelopeSuccess($envelope);

        self::assertFileDoesNotExist($compiled);
    }
}

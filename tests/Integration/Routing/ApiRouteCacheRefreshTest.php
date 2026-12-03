<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Routing;

use App\Routing\ApiRouteLoader;
use App\Service\Cache\ApiRouteCacheRefresh;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * F473: `cache:clear-api-routes` removes the compiled Symfony router files and the Redis category so a new
 * `api_routes` row is loaded without a full `cache:clear`.
 */
final class ApiRouteCacheRefreshTest extends QaKernelTestCase
{
    public function testClearApiRoutesRemovesCompiledRouterAndLoadsANewDatabaseRoute(): void
    {
        $connection = $this->service(Connection::class);
        $refresh = $this->service(ApiRouteCacheRefresh::class);
        $cacheDirParam = self::getContainer()->getParameter('kernel.cache_dir');
        self::assertIsString($cacheDirParam);
        $cacheDir = $cacheDirParam;

        $matching = $cacheDir . DIRECTORY_SEPARATOR . 'url_matching_routes.php';
        $generating = $cacheDir . DIRECTORY_SEPARATOR . 'url_generating_routes.php';
        file_put_contents($matching, "<?php\nreturn null;\n");
        file_put_contents($matching . '.meta', 'stale');
        file_put_contents($generating, "<?php\nreturn null;\n");
        file_put_contents($generating . '.meta', 'stale');

        $slug = bin2hex(random_bytes(4));
        $pathSuffix = '/admin/qa-route-cache-' . $slug;
        $routeName = 'qa_route_cache_' . $slug;
        $connection->insert('api_routes', [
            'version' => 'v1',
            'path' => $pathSuffix,
            'controller' => 'App\\Controller\\Api\\V1\\Admin\\AdminLanguageController::list',
            'methods' => 'GET',
            'route_name' => $routeName,
            'is_public' => 0,
            'id_plugins' => null,
        ]);
        $routeId = (int) $connection->lastInsertId();

        try {
            $kernel = self::$kernel;
            self::assertNotNull($kernel);
            $application = new Application($kernel);
            $tester = new CommandTester($application->find('cache:clear-api-routes'));
            $tester->execute([]);
            self::assertSame(0, $tester->getStatusCode());
            self::assertStringContainsString('compiled router', $tester->getDisplay());
            self::assertFileDoesNotExist($matching, 'The compiled matcher is removed so Symfony rebuilds it.');
            self::assertFileDoesNotExist($generating);

            // A fresh database loader (after the category clear) sees the new row.
            $loader = $this->service(ApiRouteLoader::class);
            $ref = new \ReflectionObject($loader);
            $prop = $ref->getProperty('isLoaded');
            $prop->setAccessible(true);
            $prop->setValue($loader, false);
            $collection = $loader->load('.', 'api_database');
            $route = $collection->get($routeName . '_v1');
            self::assertNotNull($route);
            self::assertSame('/v1' . $pathSuffix, $route->getPath());
        } finally {
            $connection->delete('api_routes', ['id' => $routeId]);
            $refresh->clear();
        }
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Cache;

use App\Service\Cache\Core\CacheService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Clears the Redis category of database API routes and the compiled Symfony router of the running environment (F473).
 *
 * `ApiRouteLoader` builds routes from `api_routes` and caches them in `CATEGORY_API_ROUTES`, but Symfony also dumps the
 * matcher and generator into `%kernel.cache_dir%/url_matching_routes.php` (and `url_generating_routes.php`). Clearing
 * only the category left those files serving the old route set until a full `cache:clear`.
 */
final class ApiRouteCacheRefresh
{
    /** @var list<string> */
    private const COMPILED_ROUTER_FILES = [
        'url_matching_routes.php',
        'url_matching_routes.php.meta',
        'url_generating_routes.php',
        'url_generating_routes.php.meta',
    ];

    public function __construct(
        private readonly CacheService $cache,
        #[Autowire('%kernel.cache_dir%')]
        private readonly string $cacheDir,
    ) {
    }

    /**
     * Invalidate the API-routes cache category and remove the compiled router files so the next request rebuilds them.
     *
     * @return list<string> the compiled router files that were removed
     */
    public function clear(): array
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_API_ROUTES)
            ->invalidateAllListsInCategory();

        return $this->clearCompiledRouter();
    }

    /**
     * @return list<string>
     */
    public function clearCompiledRouter(): array
    {
        $removed = [];
        foreach (self::COMPILED_ROUTER_FILES as $file) {
            $path = $this->cacheDir . DIRECTORY_SEPARATOR . $file;
            if (is_file($path) && @unlink($path)) {
                $removed[] = $file;
            }
        }

        return $removed;
    }
}

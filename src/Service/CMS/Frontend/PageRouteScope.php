<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

/**
 * The route params of a public page as the render uses them: the read-only `route` interpolation scope, the
 * requirement map read back from a scope, and the cache-key suffix that keeps one entry per param set.
 */
final class PageRouteScope
{
    private function __construct()
    {
    }

    /**
     * Wrap public route params as a top-level `route` interpolation scope so
     * `{{route.<name>}}` resolves in section content and `data_config` filters.
     * Returns an empty array (no scope) when there are no params.
     *
     * @param array<string, string> $routeParams Public route params ({{route.*}}).
     * @param array<string, string> $routeRequirements Matched route placeholder requirements.
     * @return array<array-key, mixed>
     */
    public static function build(array $routeParams, array $routeRequirements = []): array
    {
        $scope = [];
        if ($routeParams !== []) {
            $scope['route'] = $routeParams;
        }
        if ($routeRequirements !== []) {
            $scope['route_requirements'] = $routeRequirements;
        }

        return $scope;
    }

    /**
     * Deterministic cache-key suffix derived from the route params, so a
     * parameterized page (e.g. `/team/{record_id}`) caches one entry per param
     * set instead of colliding. Empty string when there are no params.
     *
     * @param array<string, string> $routeParams
     */
    public static function cacheSuffix(array $routeParams): string
    {
        if ($routeParams === []) {
            return '';
        }
        ksort($routeParams);
        return '_route_' . substr(md5((string) json_encode($routeParams)), 0, 12);
    }

    /**
     * @return array<string, string>|null
     */
    public static function requirementsFrom(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $out = [];
        foreach ($value as $key => $item) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $out[$key] = is_scalar($item) ? (string) $item : '';
        }

        return $out;
    }
}

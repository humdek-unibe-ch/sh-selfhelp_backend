<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Cli;

/**
 * The environment a test hands to a child PHP process (`proc_open`) that boots the test kernel.
 *
 * A child inherits only the real process environment, never the values the parent's Dotenv
 * loaded into `$_SERVER`. So the parent passes the connection settings it uses itself: from the
 * CI job environment on GitHub, from `.env.test.local` on a developer machine. The child then
 * talks to the same database (`TEST_TOKEN` suffix included), Redis and Mercure as the test.
 */
final class ChildProcessEnv
{
    private const KEYS = [
        'DATABASE_URL', 'REDIS_URL', 'MERCURE_URL', 'MERCURE_PUBLIC_URL', 'MERCURE_JWT_SECRET',
        'MAILER_DSN', 'TEST_TOKEN', 'APP_DEBUG',
    ];

    /** @return array<string, string> */
    public static function forTestKernel(): array
    {
        $env = [];
        foreach (getenv() as $name => $value) {
            $env[$name] = $value;
        }
        foreach (self::KEYS as $key) {
            $value = $_SERVER[$key] ?? $_ENV[$key] ?? null;
            if (is_scalar($value)) {
                $env[$key] = (string) $value;
            }
        }
        $env['APP_ENV'] = 'test';

        return $env;
    }
}

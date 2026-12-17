<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Plugin\Lifecycle;

use App\Plugin\Bundle\PluginBundlesFileWriter;
use Psr\Clock\ClockInterface;

/**
 * Persistent safe-mode toggle.
 *
 * When safe mode is on:
 *   - `var/plugin_safe_mode.lock` exists,
 *   - `config/bundles.php` short-circuits and returns only core
 *     bundles. The lock file is the only source (D316).
 *
 * The CLI command `tpfwb:safe-mode --enable` writes the
 * file; `--disable` removes it.
 */
final class PluginSafeMode
{
    public function __construct(
        private readonly string $projectDir,
        private readonly PluginBundlesFileWriter $bundlesWriter,
        private readonly ClockInterface $clock,
    ) {
    }

    public function isEnabled(): bool
    {
        return is_file($this->safeModePath());
    }

    public function enable(): void
    {
        $path = $this->safeModePath();
        @mkdir(dirname($path), 0o775, true);
        file_put_contents($path, sprintf("safe-mode enabled at %s\n", \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM)));
    }

    public function disable(): void
    {
        $path = $this->safeModePath();
        if (is_file($path)) {
            @unlink($path);
        }
        $this->bundlesWriter->regenerate();
    }

    private function safeModePath(): string
    {
        return rtrim($this->projectDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'plugin_safe_mode.lock';
    }
}

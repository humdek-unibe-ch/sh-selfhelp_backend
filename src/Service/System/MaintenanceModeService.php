<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Service\System;

use App\Service\Cache\Core\CacheService;
use Psr\Clock\ClockInterface;

/**
 * Persistent, admin-toggleable maintenance-mode switch for the CURRENT instance.
 *
 * Maintenance is the lock file `var/maintenance_mode.lock` (small JSON) that the
 * admin API and `tpfwb:maintenance` toggle. It survives restarts and works
 * while the database is down. There is no env switch (D316).
 *
 * The state carries an operator-facing message plus audit fields (who/when). It
 * NEVER contains secrets — only a human note and the acting user id.
 *
 * The operator message reaches visitors through the `{{system.maintenance_message}}`
 * variable, which `SectionTreeProcessor` resolves and bakes into the cached, rendered
 * `pages`/`sections` payload. So toggling maintenance or editing the message MUST
 * invalidate those cache categories, otherwise the public page keeps serving the
 * previous (or empty) message until an unrelated cache bump. The cache is an
 * optional dependency: when absent (pure unit tests) the toggle still works, it
 * just skips the (irrelevant) invalidation.
 */
class MaintenanceModeService
{
    public function __construct(
        private readonly string $projectDir,
        private readonly ClockInterface $clock,
        private readonly ?CacheService $cache = null,
    ) {
    }

    /** Whether maintenance mode is currently active (the lock file is present). */
    public function isEnabled(): bool
    {
        return is_file($this->statePath());
    }

    /**
     * @return array{enabled: bool, message: string, since: string, updated_by: string}
     */
    public function getState(): array
    {
        $file = $this->readStateFile();
        $enabled = $file !== null;

        $message = is_array($file) && isset($file['message']) && is_string($file['message']) ? $file['message'] : '';
        $since = is_array($file) && isset($file['since']) && is_string($file['since']) ? $file['since'] : '';
        $updatedBy = is_array($file) && isset($file['updated_by']) && is_string($file['updated_by']) ? $file['updated_by'] : '';

        return [
            'enabled' => $enabled,
            'message' => $message,
            'since' => $since,
            'updated_by' => $updatedBy,
        ];
    }

    /**
     * Turn maintenance mode on (writes the state file).
     *
     * @return array{enabled: bool, message: string, since: string, updated_by: string}
     */
    public function enable(string $message, string $actor): array
    {
        $path = $this->statePath();
        @mkdir(dirname($path), 0o775, true);

        $payload = [
            'message' => $message,
            'since' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            'updated_by' => $actor,
        ];
        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        $this->invalidateRenderedContent();

        return $this->getState();
    }

    /**
     * Turn maintenance mode off (removes the state file).
     *
     * @return array{enabled: bool, message: string, since: string, updated_by: string}
     */
    public function disable(): array
    {
        $path = $this->statePath();
        if (is_file($path)) {
            @unlink($path);
        }
        $this->invalidateRenderedContent();

        return $this->getState();
    }

    /**
     * Drop the rendered-page caches that may have baked in the previous
     * `{{system.maintenance_message}}` value. Generation-bump invalidation is
     * O(1); maintenance toggles are rare, so a category-wide bump (rather than a
     * single-page scope) is the safe choice — the message variable is global and
     * an operator may surface it on more than just the seeded maintenance page.
     */
    private function invalidateRenderedContent(): void
    {
        if ($this->cache === null) {
            return;
        }

        $this->cache->withCategory(CacheService::CATEGORY_PAGES)->invalidateCategory();
        $this->cache->withCategory(CacheService::CATEGORY_SECTIONS)->invalidateCategory();
    }

    /**
     * @return array<array-key, mixed>|null null when no file exists; an array
     *                                       (possibly empty) when the file exists
     */
    private function readStateFile(): ?array
    {
        $path = $this->statePath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function statePath(): string
    {
        return rtrim($this->projectDir, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'var'
            . DIRECTORY_SEPARATOR . 'maintenance_mode.lock';
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Data;

use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Registry\PluginRegistryService;

/**
 * Which data tables a plugin owns: the names that start with the prefix its
 * manifest declares (`dataAccess.ownedDataTablePrefix`) and continue after it.
 * Every plugin door on records, tables and files checks this first; a call for
 * another table is a programming error, refused before anything is read or
 * written.
 */
final class PluginOwnedTables
{
    public function __construct(private readonly PluginRegistryService $registry)
    {
    }

    /** Refuses a table that is not the enabled plugin's. */
    public function assertOwned(string $pluginId, string $tableName): void
    {
        $prefix = $this->prefixOf($pluginId);
        if (!str_starts_with($tableName, $prefix) || $tableName === $prefix) {
            throw new \InvalidArgumentException(sprintf('Table "%s" is not a table of plugin "%s": it must start with "%s" and continue after it.', $tableName, $pluginId, $prefix));
        }
    }

    /** Whether the table name is one of the enabled plugin's tables; never throws for the name. */
    public function owns(string $pluginId, string $tableName): bool
    {
        $prefix = $this->prefixOf($pluginId);

        return str_starts_with($tableName, $prefix) && $tableName !== $prefix;
    }

    private function prefixOf(string $pluginId): string
    {
        $plugin = $this->registry->findByPluginId($pluginId);
        if ($plugin === null || !$plugin->isEnabled()) {
            throw new \InvalidArgumentException(sprintf('Plugin "%s" is not installed and enabled, so it cannot use data tables.', $pluginId));
        }

        $prefix = (new PluginManifest($plugin->getManifestJson()))->getOwnedDataTablePrefix();
        if ($prefix === null) {
            throw new \InvalidArgumentException(sprintf('Plugin "%s" owns no data table prefix (dataAccess.ownedDataTablePrefix), so it cannot use data tables.', $pluginId));
        }

        return $prefix;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace App\Plugin\Registry;

use App\Entity\Plugin\PluginSource;

/**
 * Resolves the effective base URL for plugin sources.
 *
 * Custom sources keep the URL stored in `plugin_sources`. The seeded
 * system source `humdek-public` always uses the env parameter
 * `TPFWB_PLUGIN_DEFAULT_REGISTRY_URL` (D316); its stored URL is empty.
 */
final class PluginSourceUrlResolver
{
    public function __construct(
        private readonly string $defaultRegistryUrl,
    ) {
    }

    public function resolve(PluginSource $source): string
    {
        if ($source->isSystem() && $source->getName() === 'humdek-public') {
            return $this->defaultRegistryUrl;
        }

        return $source->getUrl();
    }
}

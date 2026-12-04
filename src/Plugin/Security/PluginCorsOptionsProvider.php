<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Security;

use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Registry\PluginRegistryService;
use Nelmio\CorsBundle\Options\ProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Adds the request headers that enabled plugins declare (`security.requestHeaders`,
 * plugin API 0.4.0) to the CORS allow-list of `config/packages/nelmio_cors.yaml`,
 * so a cross-origin client (the mobile app in a browser) can send a plugin's
 * secret as a header instead of in the URL. Origins, methods and credentials stay
 * as configured; a disabled or removed plugin's headers are gone with it.
 *
 * Nelmio merges the options of its providers by priority, higher last: this one
 * runs after the configuration (-1) and returns the configured list plus the
 * plugins' headers. The validator refuses core and forwarding headers.
 */
#[AutoconfigureTag('nelmio_cors.options_provider', ['priority' => 0])]
final class PluginCorsOptionsProvider implements ProviderInterface
{
    public function __construct(
        #[Autowire(service: 'nelmio_cors.options_provider.config')]
        private readonly ProviderInterface $config,
        private readonly PluginRegistryService $plugins,
    ) {
    }

    /** @return array{allow_headers?: list<string>} */
    public function getOptions(Request $request): array
    {
        $configured = $this->config->getOptions($request)['allow_headers'] ?? null;
        if (!is_array($configured) || $configured === []) {
            // A wildcard allows every header already; no list means no CORS on this path.
            return [];
        }

        $headers = array_values(array_filter($configured, 'is_string'));
        foreach ($this->plugins->getEnabled() as $plugin) {
            foreach ((new PluginManifest($plugin->getManifestJson()))->getRequestHeaders() as $header) {
                $headers[] = strtolower($header);
            }
        }

        return ['allow_headers' => array_values(array_unique($headers))];
    }
}

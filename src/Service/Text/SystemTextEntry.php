<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

/**
 * One entry of the system text catalogue: a key, its shipped defaults per locale (always `en-GB`) and what an editor
 * must know about it. Core entries come from `config/texts/*.yaml`, plugin entries from the plugin's manifest.
 */
final class SystemTextEntry
{
    /**
     * @param list<string> $placeholders
     * @param list<string> $requiredPlaceholders
     * @param array<string, string> $defaults locale => text
     */
    public function __construct(
        public readonly string $key,
        public readonly string $format,
        public readonly string $audience,
        public readonly string $group,
        public readonly array $placeholders,
        public readonly array $requiredPlaceholders,
        public readonly array $defaults,
        public readonly ?string $pluginId = null,
    ) {
    }

    /**
     * @return array{key: string, format: string, audience: string, group: string, placeholders: list<string>, required_placeholders: list<string>, defaults: array<string, string>, plugin_id: string|null}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'format' => $this->format,
            'audience' => $this->audience,
            'group' => $this->group,
            'placeholders' => $this->placeholders,
            'required_placeholders' => $this->requiredPlaceholders,
            'defaults' => $this->defaults,
            'plugin_id' => $this->pluginId,
        ];
    }

    /**
     * @param array{key: string, format: string, audience: string, group: string, placeholders: list<string>, required_placeholders: list<string>, defaults: array<string, string>, plugin_id: string|null} $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            $row['key'],
            $row['format'],
            $row['audience'],
            $row['group'],
            $row['placeholders'],
            $row['required_placeholders'],
            $row['defaults'],
            $row['plugin_id'],
        );
    }
}

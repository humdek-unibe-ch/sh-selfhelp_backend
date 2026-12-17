<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Plugin\Settings\PluginSettingsCrypto;
use App\Plugin\Settings\PluginSettingsService;
use App\Service\Revision\RevisionPart;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The journal kind `plugin_settings`: one part per stored setting key of a plugin row.
 * A secret is stored as `changed (…<hint>)`, never as the value; an empty secret is `''`.
 * Written by {@see PluginSettingsService}.
 */
final class PluginSettingsRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'plugin_settings';

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly PluginSettingsCrypto $crypto,
    ) {
        parent::__construct($entityManager);
    }

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'plugin_settings:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM plugins WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $pluginId = $this->connection()->fetchOne('SELECT plugin_id FROM plugins WHERE id = :id', ['id' => $itemId]);
        if (!is_string($pluginId) || $pluginId === '') {
            return [];
        }

        $state = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT setting_key, value, is_secret FROM plugin_settings WHERE plugin_id = :plugin ORDER BY setting_key',
            ['plugin' => $pluginId],
        ) as $row) {
            $key = $this->text($row['setting_key'] ?? null);
            if ($key === '') {
                continue;
            }
            $secret = $this->integer($row['is_secret'] ?? 0) === 1;
            $stored = $row['value'] ?? null;
            $value = $secret ? $this->secretPart($stored) : $this->text($stored);
            $this->put($state, $key, $key, $value);
        }

        return $state;
    }

    private function secretPart(mixed $stored): string
    {
        if (!is_string($stored) || $stored === '') {
            return '';
        }
        $plain = $this->crypto->decrypt($stored);
        if ($plain === null || $plain === '') {
            return '';
        }
        if (mb_strlen($plain) >= PluginSettingsService::HINT_MIN_LENGTH) {
            return 'changed (…' . mb_substr($plain, -PluginSettingsService::HINT_LENGTH) . ')';
        }

        return 'changed (…)';
    }
}

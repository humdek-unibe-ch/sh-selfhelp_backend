<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Plugin\Manifest\PluginManifest;
use App\Plugin\Registry\PluginRegistryService;
use App\Service\Cache\Core\CacheService;
use Symfony\Component\Yaml\Yaml;

/**
 * The one catalogue of system texts: the texts the server, the web client, the mobile app and the system mails show
 * on their own (not page content). Core entries live in `config/texts/<area>.yaml`; an enabled plugin adds the texts
 * of its manifest (`texts[]` as `<plugin id>.<key>`, a `settings[]` item with `translatable: true` as
 * `<plugin id>.settings.<key>`). A broken core file is a programming error and stops with a `\LogicException`.
 *
 * The catalogue is cached under the category `texts`; a plugin enable, disable, update, uninstall or purge clears it.
 */
final class SystemTextCatalogue
{
    public const KEY_PATTERN = '/^(server|web|mobile|mail)(\.[a-z0-9_]+)+$/';
    public const AREAS = ['server', 'web', 'mobile', 'mail'];
    public const FORMATS = ['text', 'markdown', 'html'];
    public const ENGLISH = 'en-GB';

    public function __construct(
        private readonly string $catalogueDir,
        private readonly PluginRegistryService $plugins,
        private readonly CacheService $cache,
    ) {
    }

    /**
     * Every core entry and the entries of the enabled plugins, by key.
     *
     * @return array<string, SystemTextEntry>
     */
    public function entries(): array
    {
        /** @var list<array{key: string, format: string, audience: string, group: string, placeholders: list<string>, required_placeholders: list<string>, defaults: array<string, string>, plugin_id: string|null}> $rows */
        $rows = $this->cache
            ->withCategory(CacheService::CATEGORY_TEXTS)
            ->getItem('system_text_catalogue_' . md5($this->catalogueDir), fn (): array => array_map(
                static fn (SystemTextEntry $entry): array => $entry->toArray(),
                array_values([...$this->coreEntries(), ...$this->pluginEntries()]),
            ));

        $entries = [];
        foreach ($rows as $row) {
            $entries[$row['key']] = SystemTextEntry::fromArray($row);
        }

        return $entries;
    }

    public function entry(string $key): ?SystemTextEntry
    {
        return $this->entries()[$key] ?? null;
    }

    /**
     * @return array<string, SystemTextEntry>
     */
    public function forAudience(string $audience): array
    {
        return array_filter($this->entries(), static fn (SystemTextEntry $entry): bool => $entry->audience === $audience);
    }

    /**
     * The core entries alone (the generated copy `docs/reference/system-texts.json` holds these).
     *
     * @return array<string, SystemTextEntry>
     */
    public function coreEntries(): array
    {
        $entries = [];
        foreach (self::AREAS as $area) {
            $file = $this->catalogueDir . '/' . $area . '.yaml';
            if (!is_file($file)) {
                continue;
            }
            $parsed = Yaml::parseFile($file);
            $items = is_array($parsed) ? ($parsed['texts'] ?? []) : [];
            if (!is_array($items)) {
                throw new \LogicException(sprintf('%s: "texts" must be a list.', $file));
            }
            foreach ($items as $item) {
                $entry = $this->coreEntry($file, $area, is_array($item) ? $item : []);
                if (isset($entries[$entry->key])) {
                    throw new \LogicException(sprintf('%s: the key "%s" is listed twice.', $file, $entry->key));
                }
                $entries[$entry->key] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param array<mixed> $item
     */
    private function coreEntry(string $file, string $area, array $item): SystemTextEntry
    {
        $key = is_string($item['key'] ?? null) ? $item['key'] : '';
        $refuse = static fn (string $why): \LogicException => new \LogicException(sprintf('%s: the key "%s" %s.', $file, $key, $why));

        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw $refuse('does not match ' . self::KEY_PATTERN);
        }
        if (!str_starts_with($key, $area . '.')) {
            throw $refuse('does not start with "' . $area . '."');
        }
        $format = $item['format'] ?? null;
        if (!is_string($format) || !in_array($format, self::FORMATS, true)) {
            throw $refuse('has no format of ' . implode(', ', self::FORMATS));
        }
        if (($item['audience'] ?? null) !== $area) {
            throw $refuse('has an audience other than "' . $area . '"');
        }
        $defaults = $this->stringMap($item['defaults'] ?? null);
        if (($defaults[self::ENGLISH] ?? '') === '') {
            throw $refuse('has no English default (' . self::ENGLISH . ')');
        }
        $placeholders = $this->stringList($item['placeholders'] ?? []);
        $required = $this->stringList($item['required_placeholders'] ?? []);
        foreach ($required as $placeholder) {
            if (!in_array($placeholder, $placeholders, true)) {
                throw $refuse('requires the placeholder "' . $placeholder . '" that it does not declare');
            }
        }
        $group = is_string($item['group'] ?? null) && $item['group'] !== '' ? $item['group'] : $area;

        return new SystemTextEntry($key, $format, $area, $group, $placeholders, $required, $defaults);
    }

    /**
     * @return array<string, SystemTextEntry>
     */
    private function pluginEntries(): array
    {
        $entries = [];
        foreach ($this->plugins->getEnabled() as $plugin) {
            $pluginId = $plugin->getPluginId();
            $manifest = new PluginManifest($plugin->getManifestJson());
            foreach ($manifest->getTexts() as $text) {
                $key = $pluginId . '.' . (is_string($text['key'] ?? null) ? $text['key'] : '');
                $format = is_string($text['format'] ?? null) ? $text['format'] : 'text';
                $entries[$key] = new SystemTextEntry(
                    $key,
                    $format,
                    is_string($text['audience'] ?? null) ? $text['audience'] : 'web',
                    is_string($text['group'] ?? null) && $text['group'] !== '' ? $text['group'] : $pluginId,
                    $this->stringList($text['placeholders'] ?? []),
                    $this->stringList($text['required_placeholders'] ?? []),
                    [self::ENGLISH => is_string($text['default'] ?? null) ? $text['default'] : ''],
                    $pluginId,
                );
            }
            foreach ($manifest->getSettings() as $setting) {
                if (($setting['translatable'] ?? false) !== true || !is_string($setting['key'] ?? null)) {
                    continue;
                }
                $key = $pluginId . '.settings.' . $setting['key'];
                $entries[$key] = new SystemTextEntry(
                    $key,
                    'text',
                    is_string($setting['audience'] ?? null) ? $setting['audience'] : 'web',
                    $pluginId,
                    [],
                    [],
                    [self::ENGLISH => is_scalar($setting['default'] ?? null) ? (string) $setting['default'] : ''],
                    $pluginId,
                );
            }
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /**
     * @return array<string, string>
     */
    private function stringMap(mixed $value): array
    {
        $map = [];
        if (is_array($value)) {
            foreach ($value as $locale => $text) {
                if (is_string($locale) && is_string($text)) {
                    $map[$locale] = $text;
                }
            }
        }

        return $map;
    }
}

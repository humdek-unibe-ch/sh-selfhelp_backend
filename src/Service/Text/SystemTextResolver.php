<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Repository\LanguageRepository;
use App\Service\CMS\Translation\TranslationResolver;

/**
 * The text of a system text in a language. With L the requested language and D the effective default language:
 *
 *  1. the override in L (`texts`, owner `system`, id 0)                       `override`
 *  2. the shipped default in L's locale                                        `shipped`
 *  3. the override in D (when D is not L)                                      `inherited_override`
 *  4. the shipped default in D's locale                                        `inherited_shipped`
 *  5. the shipped English default                                              `english`
 *
 * An empty override counts as missing. `{{name}}` placeholders are replaced after the pick; a placeholder without a
 * value stays as written.
 */
final class SystemTextResolver
{
    public const OWNER_ID = 0;

    public function __construct(
        private readonly SystemTextCatalogue $catalogue,
        private readonly TextStore $texts,
        private readonly TranslationResolver $translations,
        private readonly LanguageRepository $languages,
    ) {
    }

    /**
     * @param array<string, string|int|float> $params
     *
     * @throws \InvalidArgumentException a key the catalogue does not know
     */
    public function resolve(string $key, int $languageId, array $params = []): string
    {
        $value = $this->explain($key, $languageId)['value'];

        return $params === [] ? $value : self::fill($value, $params);
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, string> key => text
     *
     * @throws \InvalidArgumentException a key the catalogue does not know
     */
    public function resolveMany(array $keys, int $languageId): array
    {
        $picked = [];
        foreach ($this->pickAll($keys, $languageId) as $key => $pick) {
            $picked[$key] = $pick['value'];
        }

        return $picked;
    }

    /**
     * @return array{value: string, source: 'override'|'shipped'|'inherited_override'|'inherited_shipped'|'english', override: string|null}
     *
     * @throws \InvalidArgumentException a key the catalogue does not know
     */
    public function explain(string $key, int $languageId): array
    {
        return $this->pickAll([$key], $languageId)[$key];
    }

    /**
     * {@see self::explain()} for several keys in one read.
     *
     * @param list<string> $keys
     *
     * @return array<string, array{value: string, source: 'override'|'shipped'|'inherited_override'|'inherited_shipped'|'english', override: string|null}>
     *
     * @throws \InvalidArgumentException a key the catalogue does not know
     */
    public function explainMany(array $keys, int $languageId): array
    {
        return $this->pickAll($keys, $languageId);
    }

    /**
     * @param array<string, string|int|float> $params
     */
    public static function fill(string $text, array $params): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([A-Za-z0-9_.]+)\s*\}\}/',
            static fn (array $m): string => array_key_exists($m[1], $params) ? (string) $params[$m[1]] : $m[0],
            $text,
        );
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, array{value: string, source: 'override'|'shipped'|'inherited_override'|'inherited_shipped'|'english', override: string|null}>
     */
    private function pickAll(array $keys, int $languageId): array
    {
        $entries = $this->catalogue->entries();
        foreach ($keys as $key) {
            if (!isset($entries[$key])) {
                throw new \InvalidArgumentException(sprintf('"%s" is not a system text.', $key));
            }
        }
        if ($keys === []) {
            return [];
        }

        $default = $this->translations->effectiveDefaultLanguageId();
        $languageIds = array_values(array_unique(array_filter([$languageId, $default], static fn (int $id): bool => $id > 0)));
        $overrides = $languageIds === []
            ? []
            : ($this->texts->all(TextStore::OWNER_SYSTEM, [self::OWNER_ID], $languageIds, $keys)[self::OWNER_ID] ?? []);
        $locale = $this->localeOf($languageId);
        $defaultLocale = $default !== $languageId ? $this->localeOf($default) : $locale;

        $picked = [];
        foreach ($keys as $key) {
            $shipped = $entries[$key]->defaults;
            $own = $this->present($overrides[$key][$languageId] ?? null);
            $inherited = $default !== $languageId ? $this->present($overrides[$key][$default] ?? null) : null;

            if ($own !== null) {
                $pick = [$own, 'override'];
            } elseif ($locale !== null && ($shipped[$locale] ?? '') !== '') {
                $pick = [$shipped[$locale], 'shipped'];
            } elseif ($inherited !== null) {
                $pick = [$inherited, 'inherited_override'];
            } elseif ($defaultLocale !== null && ($shipped[$defaultLocale] ?? '') !== '') {
                $pick = [$shipped[$defaultLocale], 'inherited_shipped'];
            } else {
                $pick = [$shipped[SystemTextCatalogue::ENGLISH] ?? $key, 'english'];
            }
            $picked[$key] = ['value' => $pick[0], 'source' => $pick[1], 'override' => $own];
        }

        return $picked;
    }

    private function present(?string $content): ?string
    {
        return $content === null || TextStore::isMissing($content) ? null : $content;
    }

    private function localeOf(int $languageId): ?string
    {
        return $languageId > 0 ? $this->languages->find($languageId)?->getLocale() : null;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\System;

use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Text\SystemTextResolver;

/**
 * The nine texts of the mobile app's update screens: the system texts `mobile.update_required.*` and
 * `mobile.update_available.*` (`config/texts/mobile.yaml`), picked by {@see SystemTextResolver} in the request
 * language, under the wire names the app reads.
 */
class MobileAppTextService extends BaseService
{
    /** Wire name => system text key. */
    public const WIRE_KEYS = [
        'update_required_title' => 'mobile.update_required.title',
        'update_required_text' => 'mobile.update_required.text',
        'update_required_checking' => 'mobile.update_required.checking',
        'update_required_store_button' => 'mobile.update_required.store_button',
        'update_required_try_again_button' => 'mobile.update_required.try_again_button',
        'update_available_title' => 'mobile.update_available.title',
        'update_available_text' => 'mobile.update_available.text',
        'update_available_store_button' => 'mobile.update_available.store_button',
        'update_available_dismiss_button' => 'mobile.update_available.dismiss_button',
    ];

    public function __construct(
        private readonly SystemTextResolver $systemTexts,
        private readonly CacheService $cache,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /** @return array<string, string> wire name => text */
    public function getTexts(int $languageId): array
    {
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();

        return $this->cache
            ->withCategory(CacheService::CATEGORY_TEXTS)
            ->getItem(sprintf('mobile_update_texts_%d_d%d', $languageId, $defaultLanguageId), function () use ($languageId): array {
                $resolved = $this->systemTexts->resolveMany(array_values(self::WIRE_KEYS), $languageId);
                $texts = [];
                foreach (self::WIRE_KEYS as $wireName => $key) {
                    // The app draws these as plain text.
                    $texts[$wireName] = html_entity_decode(strip_tags($resolved[$key] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }

                return $texts;
            });
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS;

/**
 * Live language ids (D267, D268): a marked language is missing for every reader that chooses a language.
 * The cached list lives on {@see CmsPreferenceService::liveLanguageIds()} (one list, one key, one owner).
 */
final class LiveLanguages
{
    public function __construct(
        private readonly CmsPreferenceService $preferences,
    ) {
    }

    /**
     * @return list<int>
     */
    public function liveIds(): array
    {
        return $this->preferences->liveLanguageIds();
    }

    public function isLive(int $languageId): bool
    {
        return in_array($languageId, $this->liveIds(), true);
    }

    /**
     * The language id when it is live, else the effective default (D268).
     */
    public function liveOrDefault(?int $languageId): int
    {
        if ($languageId !== null && $languageId > 0 && $this->isLive($languageId)) {
            return $languageId;
        }

        return $this->preferences->getEffectiveDefaultLanguageId();
    }
}

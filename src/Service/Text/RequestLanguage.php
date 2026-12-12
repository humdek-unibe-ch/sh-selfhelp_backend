<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Http\RequestContext;
use App\Service\CMS\LiveLanguages;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\UserContextAwareService;

/**
 * The one answer to "in which language does this request run": an explicit language, else the `language_id` of the
 * request, else the signed-in user's language, else the effective default language. A candidate that is not live
 * (marked deleted) falls back to the effective default, never to the next candidate (D267, D268).
 */
final class RequestLanguage
{
    public function __construct(
        private readonly RequestContext $request,
        private readonly UserContextAwareService $users,
        private readonly TranslationResolver $translations,
        private readonly LiveLanguages $liveLanguages,
    ) {
    }

    public function languageId(?int $explicit = null): int
    {
        $candidate = null;
        if ($explicit !== null && $explicit > 0) {
            $candidate = $explicit;
        } else {
            $requested = $this->request->requestedLanguageId();
            if ($requested !== null) {
                $candidate = $requested;
            } else {
                $userLanguageId = (int) $this->users->getCurrentUser()?->getLanguage()?->getId();
                if ($userLanguageId > 0) {
                    $candidate = $userLanguageId;
                }
            }
        }

        if ($candidate === null) {
            return $this->translations->effectiveDefaultLanguageId();
        }

        // A marked (or missing) candidate gives the effective default, not the next candidate (D267).
        return $this->liveLanguages->liveOrDefault($candidate);
    }
}

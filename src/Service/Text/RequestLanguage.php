<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Http\RequestContext;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\UserContextAwareService;

/**
 * The one answer to "in which language does this request run": an explicit language, else the `language_id` of the
 * request, else the signed-in user's language, else the effective default language. Pages, server messages and
 * system texts use it, so a visitor reads a page and its refusals in the same language.
 */
final class RequestLanguage
{
    public function __construct(
        private readonly RequestContext $request,
        private readonly UserContextAwareService $users,
        private readonly TranslationResolver $translations,
    ) {
    }

    public function languageId(?int $explicit = null): int
    {
        if ($explicit !== null && $explicit > 0) {
            return $explicit;
        }

        $requested = $this->request->requestedLanguageId();
        if ($requested !== null) {
            return $requested;
        }

        $userLanguageId = (int) $this->users->getCurrentUser()?->getLanguage()?->getId();
        if ($userLanguageId > 0) {
            return $userLanguageId;
        }

        return $this->translations->effectiveDefaultLanguageId();
    }
}

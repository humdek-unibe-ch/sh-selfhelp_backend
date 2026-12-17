<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Repository\LanguageRepository;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\BaseService;
use App\Service\Cache\Core\CacheService;
use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

class AdminCmsPreferenceService extends BaseService
{
    public function __construct(
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly LanguageRepository $languageRepository,
        private readonly CacheService $cache
    ) {
    }

    /**
     * Get CMS preferences with entity scope caching
     *
     * @return array<string, mixed>
     */
    public function getCmsPreferences(): array
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)
            ->getItem(
                'cms_preferences',
                function () {
                    $preferences = $this->cmsPreferenceService->getCmsPreferences();

                    if (!$preferences || !$preferences['id']) {
                        throw ServiceException::withText('cms_preferences_not_found', 'CMS preferences not found', Response::HTTP_NOT_FOUND);
                    }

                    $defaultLanguage = null;
                    if ($preferences['default_language_id']) {
                        $language = $this->languageRepository->findLive($this->asInt($preferences['default_language_id']));
                        if ($language) {
                            $defaultLanguage = [
                                'id' => $language->getId(),
                                'locale' => $language->getLocale(),
                                'language' => $language->getLanguage()
                            ];
                        }
                    }

                    // Add entity scope for the CMS preferences page
                    $this->cache
                        ->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)
                        ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $this->asInt($preferences['id']))
                        ->setItem('cms_preferences_scoped', [
                            'id' => $preferences['id'],
                            'default_language_id' => $preferences['default_language_id'],
                            'default_language' => $defaultLanguage,
                            'anonymous_users' => $preferences['anonymous_users'],
                            'default_timezone' => $preferences['default_timezone'],
                            'request_log_retention_days' => $preferences['request_log_retention_days'] ?? 90,
                        ]);

                    return [
                        'id' => $preferences['id'],
                        'default_language_id' => $preferences['default_language_id'],
                        'default_language' => $defaultLanguage,
                        'anonymous_users' => $preferences['anonymous_users'],
                        'default_timezone' => $preferences['default_timezone'],
                        'request_log_retention_days' => $preferences['request_log_retention_days'] ?? 90,
                    ];
                }
            );
    }

}
<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS;

use App\Entity\Language;
use App\Entity\Lookup;
use App\Entity\Page;
use App\Repository\LanguageRepository;
use App\Repository\PageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Centralized service for managing CMS preferences from sh-cms-preferences page
 *
 * This service consolidates all CMS preference operations to eliminate duplication
 * between different services that need to access CMS preferences.
 */
class CmsPreferenceService extends BaseService
{
    public const SH_CMS_PREFERENCES_KEYWORD = 'sh-cms-preferences';
    private const PF_DEFAULT_LANGUAGE_ID = 'default_language_id';
    private const PF_ANONYMOUS_USERS = 'anonymous_users';
    private const PF_FIREBASE_CONFIG = 'firebase_config';
    private const PF_DEFAULT_TIMEZONE = 'default_timezone';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly CacheService $cache,
        private readonly LookupService $lookupService,
        private readonly LanguageRepository $languageRepository,
    ) {
    }

    /**
     * Get CMS preferences from the page-based system
     *
     * @return array<string, mixed> Array containing all CMS preference values
     */
    public function getCmsPreferences(): array
    {
        $preferencesPage = $this->getPreferencesPage();
        if (!$preferencesPage) {
            return $this->getDefaultPreferences();
        }

        $cacheKey = "cms_preferences_all";
        return $this->cache
            ->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $preferencesPage->getId())
            ->getItem($cacheKey, function () use ($preferencesPage) {
                $fieldValues = $this->getAllPageFieldValues($preferencesPage);
                $defaultTimezoneId = $fieldValues[self::PF_DEFAULT_TIMEZONE] ?? $this->lookupService->findByTypeAndCode($this->lookupService::TIMEZONES, 'Europe/Zurich')?->getId();

                return [
                    'id' => $preferencesPage->getId(),
                    'default_language_id' => $fieldValues[self::PF_DEFAULT_LANGUAGE_ID] ?? null,
                    'anonymous_users' => $this->asInt($fieldValues[self::PF_ANONYMOUS_USERS] ?? 0),
                    'firebase_config' => $fieldValues[self::PF_FIREBASE_CONFIG] ?? null,
                    'default_timezone' => $defaultTimezoneId
                ];
            });
    }

    /**
     * Get default language ID
     *
     * @return int|null
     */
    public function getDefaultLanguageId(): ?int
    {
        $preferences = $this->getCmsPreferences();
        $languageId = $preferences['default_language_id'] ?? null;
        return $languageId ? $this->asInt($languageId) : null;
    }

    /**
     * The default language as a real language: the CMS setting when it is set
     * and not the language-independent row, else the real language with the
     * lowest id. Never {@see Language::INDEPENDENT_ID}.
     */
    public function getEffectiveDefaultLanguageId(): int
    {
        $languageId = $this->getDefaultLanguageId();
        if ($languageId !== null && $languageId > Language::INDEPENDENT_ID) {
            return $languageId;
        }

        return $this->lowestRealLanguageId();
    }

    /**
     * The real language with the lowest id. Every reader of a translated text asks for the effective default, so an
     * instance without a CMS setting would otherwise run one query per read: the answer is a list of the languages
     * cache, which the language admin clears when a language is added, changed or deleted.
     */
    private function lowestRealLanguageId(): int
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_LANGUAGES)
            ->getList('lowest_real_language_id', fn (): int => $this->languageRepository->findLowestRealLanguageId());
    }

    /**
     * Get anonymous users count
     *
     * @return int
     */
    public function getAnonymousUsers(): int
    {
        $preferences = $this->getCmsPreferences();
        return $this->asInt($preferences['anonymous_users'] ?? 0);
    }

    /**
     * Get Firebase config
     *
     * @return string|null
     */
    public function getFirebaseConfig(): ?string
    {
        $preferences = $this->getCmsPreferences();
        return $this->asStringOrNull($preferences['firebase_config'] ?? null);
    }

    /**
     * Get default timezone
     *
     * @return int|null
     */
    public function getDefaultTimezoneId(): ?int
    {
        $preferences = $this->getCmsPreferences();
        $timezoneId = $preferences['default_timezone'] ?? null;

        if ($timezoneId === null || $timezoneId === '') {
            return null;
        }

        return $this->asInt($timezoneId);
    }

    /**
     * Get default timezone
     *
     * @return Lookup|null
     */
    public function getDefaultTimezone(): ?Lookup
    {
        $timezoneId = $this->getDefaultTimezoneId();
        if ($timezoneId === null) {
            return null;
        }

        return $this->lookupService->findById($timezoneId);
    }

    /**
     * Get default timezone code
     *
     * @return string
     */
    public function getDefaultTimezoneCode():string
    {
        $defaultTimezoneId = $this->getDefaultTimezoneId();
        if ($defaultTimezoneId === null) {
            return 'Europe/Zurich';
        }

        return $this->lookupService->getLookupCodeById($defaultTimezoneId) ?? 'Europe/Zurich';
    }

    /**
     * Get all field values for a page in a single query
     *
     * @param Page $page The page entity
     * @return array<string, mixed> Associative array of field names to values
     */
    private function getAllPageFieldValues(Page $page): array
    {
        try {
            $conn = $this->entityManager->getConnection();
            $sql = "
                SELECT f.name, pft.content
                FROM pages_fields_translation pft
                INNER JOIN fields f ON pft.id_fields = f.id
                WHERE pft.id_pages = :pageId
                AND pft.id_languages = '0000000001'
            ";
            $stmt = $conn->prepare($sql);
            $stmt->bindValue('pageId', $page->getId(), \Doctrine\DBAL\ParameterType::INTEGER);
            $result = $stmt->executeQuery();

            $fieldValues = [];
            while ($row = $result->fetchAssociative()) {
                $fieldValues[$this->asString($row['name'])] = $row['content'];
            }

            return $fieldValues;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Get the CMS preferences page
     *
     * @return Page|null The CMS preferences page or null if not found
     */
    private function getPreferencesPage(): ?Page
    {
        $pageIdCacheKey = "cms_preferences_page_id";

        return $this->cache
            ->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)
            ->getItem($pageIdCacheKey, function () {
                try {
                    $page = $this->pageRepository->findOneBy(['keyword' => self::SH_CMS_PREFERENCES_KEYWORD]);
                    return $page;
                } catch (\Exception $e) {
                    return null;
                }
            });
    }


    /**
     * Get default preferences when page is not found
     *
     * @return array<string, mixed>
     */
    private function getDefaultPreferences(): array
    {
        return [
            'id' => null,
            'default_language_id' => null,
            'anonymous_users' => 0,
            'firebase_config' => null,
            'default_timezone' => $this->lookupService->findByTypeAndCode($this->lookupService::TIMEZONES, 'Europe/Zurich')?->getId()
        ];
    }

    /**
     * Clear user data caches when CMS preferences change
     *
     * This method should be called when CMS preferences that affect user data
     * (like default language or timezone) are updated to ensure user data
     * caches are refreshed.
     */
    public function invalidateUserDataCaches(): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();
    }

    /**
     * Clear CMS preferences caches
     *
     * This method should be called when CMS preferences are updated
     * to ensure cached preference values are refreshed.
     */
    public function invalidateCmsPreferencesCaches(): void
    {
        $this->cache
            ->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)
            ->invalidateAllListsInCategory();
    }
}

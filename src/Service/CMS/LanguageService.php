<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS;

use App\Entity\Language;
use App\Exception\ServiceException;
use App\Repository\LanguageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Util\EntityUtil;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

class LanguageService extends BaseService
{

    public function __construct(
        private readonly LanguageRepository $languageRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly CmsPreferenceService $cmsPreferenceService
    ) {
    }

    /**
     * Every language of the CMS, the effective default language first and marked `isDefault`.
     *
     * @return list<array<string, mixed>>
     */
    public function getAllLanguages(): array
    {
        $cacheKey = 'languages';

        return $this->cache
            ->withCategory(CacheService::CATEGORY_LANGUAGES)
            ->getList(
                $cacheKey,
                function () {
                    // Clear any cached entities to avoid proxy objects
                    $this->entityManager->clear();

                    $languages = $this->languageRepository->findAllLanguages();
                    $defaultLanguageId = $this->cmsPreferenceService->getEffectiveDefaultLanguageId();

                    $defaultLanguageArray = null;
                    $otherLanguages = [];
                    foreach ($languages as $language) {
                        $langArray = $this->toLanguageRow($language, $defaultLanguageId);
                        if ($langArray['isDefault'] === true) {
                            $defaultLanguageArray = $langArray;
                        } else {
                            $otherLanguages[] = $langArray;
                        }
                    }

                    return $defaultLanguageArray !== null
                        ? array_merge([$defaultLanguageArray], $otherLanguages)
                        : $otherLanguages;
                }
            );
    }

    /**
     * Get a language by ID
     * 
     * @param int $id
     * @return array<string, mixed>
     * @throws ServiceException 404 when the language does not exist
     */
    public function getLanguageById(int $id): array
    {
        $cacheKey = "language_{$id}";

        return $this->cache
            ->withCategory(CacheService::CATEGORY_LANGUAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $id)
            ->getItem(
                $cacheKey,
                function () use ($id) {
                    $language = $this->languageRepository->find($id);
                    if (!$language) {
                        $this->throwNotFound('Language not found');
                    }

                    return $this->toLanguageRow($language, $this->cmsPreferenceService->getEffectiveDefaultLanguageId());
                }
            );
    }

    /**
     * Create a new language
     * 
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createLanguage(array $data): array
    {
        $this->entityManager->beginTransaction();

        try {
            $this->validateLanguageData($data);

            $language = new Language();
            $language->setLocale($this->asString($data['locale']));
            $language->setLanguage($this->asString($data['language']));

            if (isset($data['csv_separator'])) {
                $language->setCsvSeparator($this->asString($data['csv_separator']));
            }

            $this->entityManager->persist($language);
            $this->entityManager->flush();

            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'language',
                $language->getId(),
                $language,
                'Language created: ' . $language->getLanguage() . ' (' . $language->getLocale() . ')'
            );

            $this->entityManager->commit();

            // Invalidate language cache using new method
            $this->cache
                ->withCategory(CacheService::CATEGORY_LANGUAGES)
                ->invalidateAllListsInCategory();

            return $this->toLanguageRow($language, $this->cmsPreferenceService->getEffectiveDefaultLanguageId());
        } catch (Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Update an existing language
     * 
     * @param int $id
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ServiceException 404 when the language does not exist
     */
    public function updateLanguage(int $id, array $data): array
    {
        $this->entityManager->beginTransaction();

        try {
            $language = $this->languageRepository->find($id);
            if (!$language) {
                $this->throwNotFound('Language not found');
            }

            // Store original values for logging
            $originalLanguage = clone $language;

            $this->validateLanguageData($data);

            if (isset($data['locale'])) {
                $language->setLocale($this->asString($data['locale']));
            }

            if (isset($data['language'])) {
                $language->setLanguage($this->asString($data['language']));
            }

            if (isset($data['csv_separator'])) {
                $language->setCsvSeparator($this->asString($data['csv_separator']));
            }

            $this->entityManager->flush();

            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'language',
                $language->getId(),
                $language, // Pass the language object directly
                'Language updated: ' . $language->getLanguage() . ' (' . $language->getLocale() . ') [Original: ' . $originalLanguage->getLanguage() . ' (' . $originalLanguage->getLocale() . ')]'
            );

            $this->entityManager->commit();

            // Invalidate entity-scoped cache for this specific language
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $id);
            $this->cache
                ->withCategory(CacheService::CATEGORY_LANGUAGES)
                ->invalidateAllListsInCategory();

            return $this->toLanguageRow($language, $this->cmsPreferenceService->getEffectiveDefaultLanguageId());
        } catch (Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Delete a language
     * 
     * @param int $id
     * @return array<string, mixed> the deleted language as it was before the delete
     * @throws ServiceException 404 when the language does not exist
     */
    public function deleteLanguage(int $id): array
    {
        $this->entityManager->beginTransaction();

        try {
            $language = $this->languageRepository->find($id);
            if (!$language) {
                $this->throwNotFound('Language not found');
            }

            $deletedRow = $this->toLanguageRow($language, $this->cmsPreferenceService->getEffectiveDefaultLanguageId());

            // Store language data for logging before deletion
            $deletedLanguage = clone $language;
            $languageLocale = $language->getLocale();
            $languageName = $language->getLanguage();
            $languageId = $language->getId();

            $this->entityManager->remove($language);
            $this->entityManager->flush();

            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'language',
                $languageId,
                $deletedLanguage,
                'Language deleted: ' . $languageName . ' (' . $languageLocale . ')'
            );

            $this->entityManager->commit();

            // Invalidate entity-scoped cache for this specific language
            $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $id);
            $this->cache
                ->withCategory(CacheService::CATEGORY_LANGUAGES)
                ->invalidateAllListsInCategory();

            return $deletedRow;
        } catch (Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * One language as the API sends it: the entity fields plus `isDefault`.
     *
     * @return array<string, mixed>
     */
    private function toLanguageRow(Language $language, int $defaultLanguageId): array
    {
        $row = EntityUtil::convertEntityToArray($language);
        $row['isDefault'] = $language->getId() === $defaultLanguageId;

        return $row;
    }

    /**
     * Validate language data
     * 
     * @param array<string, mixed> $data
     * @throws ServiceException 400 for invalid data
     */
    private function validateLanguageData(array $data): void
    {
        if (!isset($data['locale']) || empty($data['locale'])) {
            $this->throwBadRequest('Locale is required');
        }

        if (!isset($data['language']) || empty($data['language'])) {
            $this->throwBadRequest('Language name is required');
        }

        if (isset($data['csv_separator']) && strlen($this->asString($data['csv_separator'])) !== 1) {
            $this->throwBadRequest('CSV separator must be a single character');
        }
    }
}

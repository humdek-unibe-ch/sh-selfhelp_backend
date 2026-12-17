<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS;

use App\Entity\Language;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Repository\LanguageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\LanguageRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LanguageService extends BaseService
{

    public function __construct(
        private readonly LanguageRepository $languageRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly DeletedMarker $deletedMarker,
        private readonly RevisionRecorder $recorder,
        private readonly LanguageRevisionAdapter $languageAdapter,
        private readonly RevisionHistoryService $revisionHistory,
    ) {
    }

    /**
     * Languages of the CMS for the given deleted filter, the effective default first and marked `isDefault`.
     *
     * @return list<array<string, mixed>>
     */
    public function getAllLanguages(DeletedFilter $filter = DeletedFilter::Exclude): array
    {
        $cacheKey = match ($filter) {
            DeletedFilter::Exclude => 'languages',
            DeletedFilter::Include => 'languages_include',
            DeletedFilter::Only => 'languages_only',
        };

        return $this->cache
            ->withCategory(CacheService::CATEGORY_LANGUAGES)
            ->getList(
                $cacheKey,
                function () use ($filter) {
                    $this->entityManager->clear();

                    $languages = match ($filter) {
                        DeletedFilter::Exclude => $this->languageRepository->findLiveLanguages(),
                        DeletedFilter::Include => $this->languageRepository->findAllLanguages(),
                        DeletedFilter::Only => $this->languageRepository->findMarkedLanguages(),
                    };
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
     * Live languages for `GET /languages`: no marked row and no `deleted_at` field.
     *
     * @return list<array<string, mixed>>
     */
    public function getPublicLanguages(): array
    {
        $rows = $this->getAllLanguages(DeletedFilter::Exclude);
        foreach ($rows as &$row) {
            unset($row['deleted_at']);
        }
        unset($row);

        return $rows;
    }

    /**
     * Get a language by ID
     *
     * @return array<string, mixed>
     * @throws ServiceException 404 when the language does not exist or is marked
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
                    if (!$language || $language->isDeleted()) {
                        throw ServiceException::withText('language_not_found', 'Language not found', Response::HTTP_NOT_FOUND);
                    }

                    return $this->toLanguageRow($language, $this->cmsPreferenceService->getEffectiveDefaultLanguageId());
                }
            );
    }

    /**
     * History of one language, including a language marked deleted.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function getHistory(int $id, int $page = 1, int $pageSize = 20): array
    {
        $language = $this->languageRepository->find($id);
        if (!$language instanceof Language) {
            throw ServiceException::withText('language_not_found', 'Language not found', Response::HTTP_NOT_FOUND);
        }

        return $this->revisionHistory->page(LanguageRevisionAdapter::KIND, $id, $page, $pageSize);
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

            $locale = $this->asString($data['locale']);
            if ($this->languageRepository->findLiveByLocale($locale) !== null) {
                throw new NameTakenException('language', $locale);
            }

            $language = new Language();
            $language->setLocale($locale);
            $language->setLanguage($this->asString($data['language']));

            if (isset($data['csv_separator'])) {
                $language->setCsvSeparator($this->asString($data['csv_separator']));
            }

            $this->entityManager->persist($language);
            $this->entityManager->flush();

            $scope = $this->recorder->begin($this->languageAdapter, (int) $language->getId(), []);
            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_INSERT,
                LookupService::TRANSACTION_BY_BY_USER,
                'language',
                $language->getId(),
                $language,
                'Language created: ' . $language->getLanguage() . ' (' . $language->getLocale() . ')'
            );
            $this->recorder->finish($scope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_CREATE,
                transactionId: $transaction->getId(),
            ));

            $this->entityManager->commit();

            $this->clearLanguageCaches((int) $language->getId());

            return $this->toLanguageRow($language, $this->cmsPreferenceService->getEffectiveDefaultLanguageId());
        } catch (Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Update an existing language
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ServiceException 404 when the language does not exist or is marked
     * @throws NameTakenException when a live language already uses the locale
     */
    public function updateLanguage(int $id, array $data): array
    {
        $this->entityManager->beginTransaction();

        try {
            $language = $this->languageRepository->find($id);
            if (!$language || $language->isDeleted()) {
                throw ServiceException::withText('language_not_found', 'Language not found', Response::HTTP_NOT_FOUND);
            }

            $originalLanguage = clone $language;

            $this->recorder->around($this->languageAdapter, $id, new RevisionWrite(), function () use ($language, $data, $id, $originalLanguage): void {
                $this->validateLanguageData($data);

                if (isset($data['locale'])) {
                    $locale = $this->asString($data['locale']);
                    $live = $this->languageRepository->findLiveByLocale($locale);
                    if ($live !== null && $live->getId() !== $id) {
                        throw new NameTakenException('language', $locale);
                    }
                    $language->setLocale($locale);
                }

                if (isset($data['language'])) {
                    $language->setLanguage($this->asString($data['language']));
                }

                if (isset($data['csv_separator'])) {
                    $language->setCsvSeparator($this->asString($data['csv_separator']));
                }

                $this->entityManager->flush();

                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'language',
                    $language->getId(),
                    $language,
                    'Language updated: ' . $language->getLanguage() . ' (' . $language->getLocale() . ') [Original: ' . $originalLanguage->getLanguage() . ' (' . $originalLanguage->getLocale() . ')]'
                );
            });

            $this->entityManager->commit();

            $this->clearLanguageCaches($id);

            return $this->toLanguageRow($language, $this->cmsPreferenceService->getEffectiveDefaultLanguageId());
        } catch (Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Mark a language deleted (D267). The row stays; its texts, answers and history stay.
     *
     * @throws ServiceException 404 when missing or already marked; 409 when it is the default
     */
    public function deleteLanguage(int $callerId, int $id): void
    {
        $this->entityManager->beginTransaction();

        try {
            $language = $this->languageRepository->find($id);
            if (!$language || $language->isDeleted()) {
                throw ServiceException::withText('language_not_found', 'Language not found', Response::HTTP_NOT_FOUND);
            }

            if ($id === $this->cmsPreferenceService->getEffectiveDefaultLanguageId()) {
                throw ServiceException::withText(
                    'language_is_default',
                    'The default language cannot be deleted. Choose another default language first.',
                    Response::HTTP_CONFLICT
                );
            }

            $languageName = (string) $language->getLanguage();
            $languageLocale = (string) $language->getLocale();

            $this->recorder->around($this->languageAdapter, $id, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED,
                force: true,
            ), function () use ($id, $callerId, $languageName, $languageLocale): void {
                $this->deletedMarker->mark('languages', $id, $callerId);

                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_DELETE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'language',
                    $id,
                    false,
                    'Language marked deleted: ' . $languageName . ' (' . $languageLocale . ')'
                );
            });

            $this->entityManager->commit();

            $this->clearLanguageCaches($id);
        } catch (Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Restore a language that was marked deleted.
     *
     * @throws ServiceException 404 when missing or not marked
     * @throws NameTakenException when a live language already holds the locale
     */
    public function restoreLanguage(int $id): void
    {
        $this->entityManager->beginTransaction();

        try {
            $language = $this->languageRepository->find($id);
            if (!$language || !$language->isDeleted()) {
                throw ServiceException::withText('language_not_found', 'Language not found', Response::HTTP_NOT_FOUND);
            }

            $locale = (string) $language->getLocale();
            if ($this->languageRepository->findLiveByLocale($locale) !== null) {
                throw new NameTakenException('language', $locale);
            }

            $this->recorder->around($this->languageAdapter, $id, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_RESTORE,
                force: true,
            ), function () use ($id, $language, $locale): void {
                $this->deletedMarker->restore('languages', $id);

                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'language',
                    $id,
                    false,
                    'Language restored: ' . $language->getLanguage() . ' (' . $locale . ')'
                );
            });

            $this->entityManager->commit();

            $this->clearLanguageCaches($id);
        } catch (Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * One language as the API sends it: the entity fields plus `isDefault` and `deleted_at`.
     *
     * @return array<string, mixed>
     */
    private function toLanguageRow(Language $language, int $defaultLanguageId): array
    {
        return [
            'id' => $language->getId(),
            'locale' => $language->getLocale(),
            'language' => $language->getLanguage(),
            'csvSeparator' => $language->getCsvSeparator(),
            'isDefault' => $language->getId() === $defaultLanguageId,
            'deleted_at' => $language->getDeletedAt()?->format(\DATE_ATOM),
        ];
    }

    private function clearLanguageCaches(int $id): void
    {
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $id);
        $this->cache
            ->withCategory(CacheService::CATEGORY_LANGUAGES)
            ->invalidateAllListsInCategory();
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

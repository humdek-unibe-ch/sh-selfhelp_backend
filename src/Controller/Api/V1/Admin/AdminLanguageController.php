<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Service\Auth\UserContextService;
use App\Service\CMS\LanguageService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\Security\DeletedListAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for managing languages in the admin API
 */
class AdminLanguageController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly LanguageService $languageService,
        private readonly ApiResponseFormatter $apiResponseFormatter,
        private readonly UserContextService $userContextService,
        private readonly DeletedListAccess $deletedLists,
    ) {
    }

    /**
     * Get all languages (live by default; `deleted=include|only` needs `admin.language.update`)
     */
    public function getAllLanguages(Request $request): JsonResponse
    {
        try {
            $filter = $this->deletedLists->filterFor($request->query->get('deleted'), 'admin.language.update');
            $languages = $this->languageService->getAllLanguages($filter);

            return $this->apiResponseFormatter->formatSuccess($languages, 'responses/languages/get_languages');
        } catch (\Throwable $e) {
            return $this->apiResponseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get a language by ID
     */
    public function getLanguage(int $id): JsonResponse
    {
        try {
            $language = $this->languageService->getLanguageById($id);

            return $this->apiResponseFormatter->formatSuccess($language, 'responses/languages/language');
        } catch (\Throwable $e) {
            return $this->apiResponseFormatter->formatThrowable($e);
        }
    }

    /**
     * Create a new language
     */
    public function createLanguage(Request $request): JsonResponse
    {
        try {
            $data = json_decode($request->getContent(), true);
            $language = $this->languageService->createLanguage($this->toAssocArray($data));

            return $this->apiResponseFormatter->formatSuccess($language);
        } catch (\Throwable $e) {
            return $this->apiResponseFormatter->formatThrowable($e);
        }
    }

    /**
     * Update an existing language
     */
    public function updateLanguage(int $id, Request $request): JsonResponse
    {
        try {
            $data = json_decode($request->getContent(), true);
            $language = $this->languageService->updateLanguage($id, $this->toAssocArray($data));

            return $this->apiResponseFormatter->formatSuccess($language, 'responses/languages/language');
        } catch (\Throwable $e) {
            return $this->apiResponseFormatter->formatThrowable($e);
        }
    }

    /**
     * Mark a language deleted
     */
    public function deleteLanguage(int $id): JsonResponse
    {
        try {
            $this->languageService->deleteLanguage($this->requireCallerId(), $id);

            return $this->apiResponseFormatter->formatSuccess(
                ['deleted' => true],
                'responses/admin/languages/delete_language'
            );
        } catch (\Throwable $e) {
            return $this->apiResponseFormatter->formatThrowable($e);
        }
    }

    /**
     * The history of a language.
     *
     * @route /admin/languages/{id}/history
     * @method GET
     */
    public function getLanguageHistory(Request $request, int $id): JsonResponse
    {
        try {
            return $this->apiResponseFormatter->formatSuccess(
                $this->languageService->getHistory(
                    $id,
                    max(1, (int) $request->query->get('page', 1)),
                    max(1, (int) $request->query->get('page_size', 20)),
                ),
                'responses/admin/revision_history'
            );
        } catch (\Throwable $e) {
            return $this->apiResponseFormatter->formatThrowable($e);
        }
    }

    /**
     * Restore a language that was marked deleted
     *
     * @route /admin/languages/{id}/restore
     * @method POST
     */
    public function restoreLanguage(int $id): JsonResponse
    {
        try {
            $this->languageService->restoreLanguage($id);

            return $this->apiResponseFormatter->formatSuccess(['restored' => true], 'responses/admin/restored');
        } catch (\Throwable $e) {
            return $this->apiResponseFormatter->formatThrowable($e);
        }
    }

    private function requireCallerId(): int
    {
        $userId = $this->userContextService->getCurrentUser()?->getId();
        if ($userId === null) {
            throw \App\Exception\ServiceException::withText(
                'user_not_authenticated',
                'User not authenticated',
                Response::HTTP_UNAUTHORIZED
            );
        }

        return $userId;
    }
}

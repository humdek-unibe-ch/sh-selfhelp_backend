<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Service\Action\ActionAccessService;
use App\Service\Action\ActionBlinding;
use App\Service\CMS\Admin\AdminActionTranslationService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\Security\DataAccessSecurityService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

class AdminActionTranslationController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly AdminActionTranslationService $adminActionTranslationService,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly ActionAccessService $actionAccess,
        private readonly ActionBlinding $actionBlinding,
    ) {
    }

    /**
     * Get all translations for an action. They are the action's content: the caller needs the read grant on the action
     * and, for a randomized action, the right to see arms (C10).
     * @route /admin/actions/{actionId}/translations
     * @method GET
     */
    public function getTranslations(Request $request, int $actionId): JsonResponse
    {
        try {
            $this->actionAccess->assertCan($actionId, DataAccessSecurityService::PERMISSION_READ);
            $this->actionBlinding->assertArmsVisible($actionId);

            $languageId = $request->query->get('language_id') ? (int) $request->query->get('language_id') : null;

            $result = $this->adminActionTranslationService->getTranslations($actionId, $languageId);

            return $this->responseFormatter->formatSuccess(
                $result,
                'responses/admin/actions/translations_list_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }
}
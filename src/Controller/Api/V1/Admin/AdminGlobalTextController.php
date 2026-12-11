<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Service\CMS\GlobalVariableService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The global values (`{{globals.<name>}}`): `GET /admin/texts/global` (right `admin.text.read`) lists them,
 * `PUT /admin/texts/global` (right `admin.text.update`) writes them. The route rights live in `api_routes`.
 */
class AdminGlobalTextController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly GlobalVariableService $globalVariableService,
        private readonly ApiResponseFormatter $apiResponseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
    ) {
    }

    public function getGlobalTexts(): JsonResponse
    {
        return $this->apiResponseFormatter->formatSuccess(
            $this->globalVariableService->listForAdmin(),
            'responses/admin/texts/global_texts',
        );
    }

    /**
     * `GET /admin/texts/global/history` (right `admin.text.read`): the history of the global values (journal kind
     * `global_values`), newest first, in the shape of the other history routes.
     */
    public function getGlobalTextsHistory(Request $request): JsonResponse
    {
        return $this->apiResponseFormatter->formatSuccess($this->globalVariableService->getHistory(
            max(1, (int) $request->query->get('page', 1)),
            max(1, (int) $request->query->get('page_size', 20)),
        ));
    }

    public function saveGlobalTexts(Request $request): JsonResponse
    {
        $data = $this->validateRequest($request, 'requests/admin/save_global_texts', $this->jsonSchemaValidationService);
        $entries = array_values(array_filter(is_array($data['entries'] ?? null) ? $data['entries'] : [], 'is_array'));
        $this->globalVariableService->writeEntries(array_map(fn (array $entry): array => $this->toAssocArray($entry), $entries));

        return $this->apiResponseFormatter->formatSuccess(
            $this->globalVariableService->listForAdmin(),
            'responses/admin/texts/global_texts',
        );
    }
}

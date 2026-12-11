<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\Text\SystemTextService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The system texts: `GET /admin/texts/system` (right `admin.text.read`) lists every text with its value per language
 * and where it comes from, `PUT /admin/texts/system` (right `admin.text.update`) writes or resets overrides. The route
 * rights live in `api_routes`.
 */
class AdminSystemTextController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly SystemTextService $systemTexts,
        private readonly ApiResponseFormatter $apiResponseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
    ) {
    }

    public function getSystemTexts(): JsonResponse
    {
        return $this->apiResponseFormatter->formatSuccess($this->systemTexts->listForAdmin(), 'responses/admin/texts/system_texts');
    }

    public function saveSystemTexts(Request $request): JsonResponse
    {
        $data = $this->validateRequest($request, 'requests/admin/save_system_texts', $this->jsonSchemaValidationService);
        $entries = array_values(array_filter(is_array($data['entries'] ?? null) ? $data['entries'] : [], 'is_array'));
        $this->systemTexts->writeEntries(array_map(fn (array $entry): array => $this->toAssocArray($entry), $entries));

        return $this->apiResponseFormatter->formatSuccess($this->systemTexts->listForAdmin(), 'responses/admin/texts/system_texts');
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Frontend;

use App\Service\Core\ApiResponseFormatter;
use App\Service\System\MobileClientVersionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class ClientVersionController extends AbstractController
{
    public function __construct(
        private readonly MobileClientVersionService $versions,
        private readonly ApiResponseFormatter $responseFormatter,
    ) {}

    public function get(Request $request): JsonResponse
    {
        $languageId = $request->query->getInt('language_id') ?: null;

        return $this->responseFormatter->formatSuccess(
            $this->versions->getInfo($languageId),
            'responses/frontend/client_version',
        );
    }
}

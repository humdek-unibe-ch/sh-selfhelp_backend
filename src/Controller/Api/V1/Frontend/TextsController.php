<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Frontend;

use App\Service\Core\ApiResponseFormatter;
use App\Service\Text\SystemTextService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * `GET /texts/{audience}` (public, `audience` is `web` or `mobile` by the route requirement): every system text a
 * client draws itself, in the request language (`language_id`, else the user's language, else the default language).
 * The `texts` notice tells the clients to fetch it again.
 */
class TextsController extends AbstractController
{
    public function __construct(
        private readonly SystemTextService $systemTexts,
        private readonly ApiResponseFormatter $apiResponseFormatter,
    ) {
    }

    public function getTexts(Request $request, string $audience): JsonResponse
    {
        return $this->apiResponseFormatter->formatSuccess($this->systemTexts->publicTexts($audience, null), 'responses/frontend/texts');
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Service\CMS\Admin\AdminAttentionService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The needs-attention list (contract C13): what a person must look at because a job could not be planned or
 * delivered, a condition raised an error, a paused action has overdue jobs, or a record date is missing.
 */
class AdminAttentionController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly AdminAttentionService $attention,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
    ) {
    }

    /**
     * The items, newest first: `?status=open|resolved` (default open), `?kind=`, `?include_test=1`, `?page=&page_size=`
     * @route /admin/attention
     * @method GET
     */
    public function listItems(Request $request): JsonResponse
    {
        try {
            $kind = $request->query->getString('kind');

            return $this->responseFormatter->formatSuccess(
                $this->attention->list(
                    $request->query->getString('status', 'open'),
                    $kind !== '' ? $kind : null,
                    $request->query->getBoolean('include_test'),
                    max(1, $request->query->getInt('page', 1)),
                    min(100, max(1, $request->query->getInt('page_size', 20))),
                ),
                'responses/admin/attention/attention_list'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Close an item by hand with a note
     * @route /admin/attention/{itemId}/resolve
     * @method POST
     */
    public function resolveItem(Request $request, int $itemId): JsonResponse
    {
        $data = $this->validateRequest($request, 'requests/admin/resolve_attention', $this->jsonSchemaValidationService);

        try {
            return $this->responseFormatter->formatSuccess(
                $this->attention->resolve($itemId, $this->asStringField($data, 'note')),
                'responses/admin/attention/attention_item'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }
}

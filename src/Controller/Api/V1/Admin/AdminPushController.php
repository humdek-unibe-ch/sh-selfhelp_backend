<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\ServiceException;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\Push\FirebaseAppService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin routes of the Firebase apps that send push (D315, F695). The key is never in an answer.
 */
class AdminPushController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly FirebaseAppService $apps,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
    ) {
    }

    /**
     * @route /admin/push/apps
     * @method GET
     */
    public function listApps(): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                ['apps' => $this->apps->list()],
                'responses/admin/push/apps',
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/push/apps
     * @method POST
     */
    public function create(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/push/create_app', $this->jsonSchemaValidationService);
            $payload = $this->toAssocArray($data);
            $result = $this->apps->create(
                $this->asStringField($payload, 'app_id'),
                $this->asStringField($payload, 'label'),
                $this->asStringField($payload, 'service_account'),
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/push/app', Response::HTTP_CREATED);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/push/apps/{id}
     * @method PUT
     */
    public function update(int $id, Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/push/update_app', $this->jsonSchemaValidationService);
            $payload = $this->toAssocArray($data);
            $result = $this->apps->update(
                $id,
                array_key_exists('label', $payload) ? $this->asStringOrNullField($payload, 'label') : null,
                array_key_exists('service_account', $payload) ? $this->asStringOrNullField($payload, 'service_account') : null,
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/push/app');
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/push/apps/{id}
     * @method DELETE
     */
    public function delete(int $id): JsonResponse
    {
        try {
            $this->apps->delete($id);

            return $this->responseFormatter->formatSuccess(
                ['deleted' => true],
                'responses/admin/push/app_deleted',
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/push/apps/{id}/restore
     * @method POST
     */
    public function restore(int $id): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->apps->restore($id),
                'responses/admin/push/app',
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/push/apps/{id}/history
     * @method GET
     */
    public function history(Request $request, int $id): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->apps->history(
                    $id,
                    max(1, (int) $request->query->get('page', 1)),
                    max(1, (int) $request->query->get('page_size', 20)),
                ),
                'responses/admin/revision_history',
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }
}

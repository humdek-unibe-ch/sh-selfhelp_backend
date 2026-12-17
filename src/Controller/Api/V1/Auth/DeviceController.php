<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Auth;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\Push\DeviceService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signed-in device registration for push (D315). The user id comes from the token.
 */
class DeviceController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly UserContextService $userContextService,
        private readonly DeviceService $devices,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @route /auth/devices
     * @method POST
     */
    public function register(Request $request): JsonResponse
    {
        try {
            $currentUser = $this->userContextService->getCurrentUser();
            if ($currentUser === null || $currentUser->getId() === null) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            $data = $this->validateRequest($request, 'requests/auth/register_device', $this->jsonSchemaValidationService);

            $this->devices->register(
                $currentUser->getId(),
                $this->asStringField($data, 'token'),
                $this->asStringField($data, 'platform'),
                $this->asStringField($data, 'app_id'),
                $this->asStringOrNullField($data, 'device_name'),
                $this->asStringOrNullField($data, 'os_version'),
                $this->asStringOrNullField($data, 'app_version'),
            );

            return $this->responseFormatter->formatSuccess(
                ['registered' => true],
                'responses/auth/device_registered',
                Response::HTTP_OK,
                true,
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Exception $e) {
            $this->logger->error('Device register error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->responseFormatter->formatError('device_register_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.auth.device_register_failed');
        }
    }

    /**
     * @route /auth/devices/remove
     * @method POST
     */
    public function remove(Request $request): JsonResponse
    {
        try {
            $currentUser = $this->userContextService->getCurrentUser();
            if ($currentUser === null || $currentUser->getId() === null) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            $data = $this->validateRequest($request, 'requests/auth/remove_device', $this->jsonSchemaValidationService);
            $removed = $this->devices->remove($currentUser->getId(), $this->asStringField($data, 'token'));

            return $this->responseFormatter->formatSuccess(
                ['removed' => $removed],
                'responses/auth/device_removed',
                Response::HTTP_OK,
                true,
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Exception $e) {
            $this->logger->error('Device remove error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->responseFormatter->formatError('device_remove_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.auth.device_remove_failed');
        }
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Frontend;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\Push\PushOpenService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records that the signed-in recipient opened a push (F421). The user id comes from the token.
 */
class NotificationController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly UserContextService $userContextService,
        private readonly PushOpenService $opens,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @route /notifications/opened
     * @method POST
     */
    public function opened(Request $request): JsonResponse
    {
        try {
            $currentUser = $this->userContextService->getCurrentUser();
            if ($currentUser === null || $currentUser->getId() === null) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            $data = $this->validateRequest($request, 'requests/frontend/notification_opened', $this->jsonSchemaValidationService);
            $opened = $this->opens->markOpened($currentUser->getId(), $this->asStringField($data, 'job'));

            return $this->responseFormatter->formatSuccess(
                ['opened' => $opened],
                'responses/frontend/notification_opened',
                Response::HTTP_OK,
                true,
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Exception $e) {
            $this->logger->error('Notification opened error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->responseFormatter->formatError('notification_opened_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.notifications.opened_failed');
        }
    }
}

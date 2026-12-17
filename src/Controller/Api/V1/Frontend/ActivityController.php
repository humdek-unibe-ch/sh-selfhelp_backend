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
use App\Http\RequestContext;
use App\Service\Activity\ActivityEventService;
use App\Service\Auth\UserContextService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives a batch of participant activity events. The user id comes from the token.
 */
class ActivityController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly UserContextService $userContextService,
        private readonly ActivityEventService $events,
        private readonly RequestContext $requestContext,
        private readonly ClockInterface $clock,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @route /activity/events
     * @method POST
     */
    public function ingest(Request $request): JsonResponse
    {
        try {
            $currentUser = $this->userContextService->getCurrentUser();
            if ($currentUser === null || $currentUser->getId() === null) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            $data = $this->validateRequest($request, 'requests/frontend/activity_events', $this->jsonSchemaValidationService);
            $rawEvents = $data['events'] ?? [];
            $events = [];
            if (is_array($rawEvents)) {
                foreach ($rawEvents as $event) {
                    if (is_array($event)) {
                        /** @var array<string, mixed> $event */
                        $events[] = $event;
                    }
                }
            }

            $clientType = $this->requestContext->clientType() === 'mobile' ? 'mobile' : 'web';
            $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
            $result = $this->events->ingest(
                $currentUser,
                $events,
                $clientType,
                $this->requestContext->clientVersion(),
                $this->userContextService->isImpersonating(),
                $now,
            );

            return $this->responseFormatter->formatSuccess(
                $result,
                'responses/frontend/activity_events',
                Response::HTTP_OK,
                true,
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Exception $e) {
            $this->logger->error('Activity ingest error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->responseFormatter->formatError('activity_ingest_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.activity.ingest_failed');
        }
    }
}

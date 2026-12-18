<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Http\FileResponse;
use App\Service\Activity\ActivityReadService;
use App\Service\Auth\UserContextService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin routes of participant activity (D321): setup, the event list and the CSV export.
 */
class AdminActivityController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly ActivityReadService $activity,
        private readonly UserContextService $userContext,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
    ) {
    }

    /**
     * @route /admin/activity/settings
     * @method GET
     */
    public function getSettings(): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->activity->settings($this->requireCallerId()),
                'responses/admin/activity/settings',
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/activity/settings
     * @method PUT
     */
    public function updateSettings(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/activity_settings_update', $this->jsonSchemaValidationService);

            return $this->responseFormatter->formatSuccess(
                $this->activity->updateSettings($this->toAssocArray($data), $this->requireCallerId()),
                'responses/admin/activity/settings',
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/activity/settings/history
     * @method GET
     */
    public function getSettingsHistory(Request $request): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->activity->settingsHistory(
                    max(1, (int) $request->query->get('page', 1)),
                    max(1, (int) $request->query->get('page_size', 20)),
                ),
                'responses/admin/revision_history'
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/activity/events
     * @method GET
     */
    public function listEvents(Request $request): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->activity->list($this->requireCallerId(), $request->query->all()),
                'responses/admin/activity/events',
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * @route /admin/activity/export
     * @method GET
     */
    public function export(Request $request): Response
    {
        try {
            return FileResponse::of($this->activity->export($this->requireCallerId(), $request->query->all()));
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    private function requireCallerId(): int
    {
        $userId = $this->userContext->getCurrentUser()?->getId();
        if ($userId === null) {
            throw ServiceException::withText('user_not_authenticated', 'User not authenticated', Response::HTTP_UNAUTHORIZED);
        }

        return $userId;
    }
}

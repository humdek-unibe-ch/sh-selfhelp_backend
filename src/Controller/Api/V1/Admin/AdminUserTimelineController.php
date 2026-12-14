<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Admin;

use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\AdminUserTimelineService;
use App\Service\CMS\Admin\Timeline\TimelineWindow;
use App\Service\Core\ApiResponseFormatter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The timeline of one participant (contract C7): their records, the jobs and skipped triggers of the actions, and the
 * changes of their groups and roles, newest first.
 *
 * The route is DB-defined (`admin_users_timeline`) and needs the permission `admin.user.read`; what the caller sees of it
 * is decided by their groups and rights, see {@see AdminUserTimelineService}.
 */
class AdminUserTimelineController extends AbstractController
{
    public function __construct(
        private readonly AdminUserTimelineService $timeline,
        private readonly UserContextService $userContext,
        private readonly ApiResponseFormatter $responseFormatter,
    ) {
    }

    /**
     * The timeline of a participant, newest first.
     *
     * `?from=&to=` (a date, or a date and time; UTC), `?kinds=record_saved,job_sent` (a comma separated list),
     * `?action_id=` (the id of an action: only the events that name it, any version; send it with every page),
     * `?limit=` (1 to 200, default 50) and `?cursor=` (the `next_cursor` of the previous page).
     *
     * @route /admin/users/{userId}/timeline
     * @method GET
     */
    public function getTimeline(Request $request, int $userId): JsonResponse
    {
        try {
            $callerId = $this->userContext->getCurrentUser()?->getId();
            if ($callerId === null) {
                return $this->responseFormatter->formatError('user_not_authenticated', Response::HTTP_UNAUTHORIZED, message: 'User not authenticated');
            }

            // The page holds no entities, and an event with no references or links must stay `{}` (not `[]`): the
            // serializer pass would turn the empty maps into lists.
            return $this->responseFormatter->formatSuccess(
                $this->timeline->timeline($callerId, $userId, TimelineWindow::fromQuery($request->query->all())),
                'responses/admin/users/user_timeline',
                Response::HTTP_OK,
                false,
                true,
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }
}

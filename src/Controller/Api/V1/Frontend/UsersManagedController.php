<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Frontend;

use App\Service\Auth\UserContextService;
use App\Service\CMS\OnBehalf\ManagedUsersService;
use App\Service\Core\ApiResponseFormatter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The picker of a form that may be filled in for a participant (contract C6).
 *
 * The route is DB-defined (`users_managed`, `GET /cms-api/v1/users/managed`) and needs the permission `form.on_behalf`;
 * what it lists is decided by the groups: only users the signed-in person manages (update on one of their groups), the
 * superuser all. See {@see ManagedUsersService}.
 */
class UsersManagedController extends AbstractController
{
    public function __construct(
        private readonly ManagedUsersService $managedUsers,
        private readonly UserContextService $userContext,
        private readonly ApiResponseFormatter $responseFormatter,
    ) {
    }

    /**
     * GET /cms-api/v1/users/managed?search=&page=&page_size=&group_ids=
     *
     * `group_ids` is a comma separated list (`1,2`) or a list parameter (`group_ids[]=1&group_ids[]=2`).
     */
    public function list(Request $request): JsonResponse
    {
        try {
            $callerId = $this->userContext->getCurrentUser()?->getId();
            if ($callerId === null) {
                return $this->responseFormatter->formatError('authentication_required', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.authentication_required');
            }

            $search = $request->query->get('search');
            $result = $this->managedUsers->search(
                $callerId,
                is_string($search) ? $search : null,
                $this->groupIdsOf($request),
                max(1, $request->query->getInt('page', 1)),
                $request->query->getInt('page_size', ManagedUsersService::DEFAULT_PAGE_SIZE),
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/frontend/users_managed');
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable(
                $e,
                is_string($request->attributes->get('_route')) ? $request->attributes->get('_route') : null,
            );
        }
    }

    /**
     * The `group_ids` filter: null when the request does not carry it, otherwise the group numbers in it (whole
     * numbers of 1 or more; anything else is dropped, so a filter of only junk lists nobody).
     *
     * @return list<int>|null
     */
    private function groupIdsOf(Request $request): ?array
    {
        $query = $request->query->all();
        if (!array_key_exists('group_ids', $query)) {
            return null;
        }

        $raw = $query['group_ids'];
        $parts = [];
        foreach (is_array($raw) ? $raw : [$raw] as $value) {
            if (is_scalar($value)) {
                foreach (explode(',', (string) $value) as $part) {
                    $parts[] = trim($part);
                }
            }
        }

        $ids = [];
        foreach ($parts as $part) {
            if (preg_match('/^[1-9][0-9]{0,9}$/', $part) === 1) {
                $ids[(int) $part] = (int) $part;
            }
        }

        return array_values($ids);
    }
}

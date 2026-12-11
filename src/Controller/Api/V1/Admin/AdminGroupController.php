<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\AdminGroupPageAccessService;
use App\Service\CMS\Admin\AdminGroupService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\Core\LookupService;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Security\DeletedListAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin Group Controller
 * 
 * Handles all group management operations for admin interface
 */
class AdminGroupController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly AdminGroupService $adminGroupService,
        private readonly AdminGroupPageAccessService $adminGroupPageAccess,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly UserContextService $userContextService,
        private readonly DeletedListAccess $deletedLists,
    ) {
    }

    /**
     * Get groups with pagination, search, and sorting
     *
     * `?deleted=only|include` also answers the groups marked deleted (callers with `admin.group.delete`).
     */
    #[Route('/cms-api/v1/admin/groups', name: 'admin_groups_list', methods: ['GET'])]
    public function getGroups(Request $request): JsonResponse
    {
        try {
            $page = (int)$request->query->get('page', 1);
            $pageSize = (int)$request->query->get('pageSize', 20);
            $search = $request->query->get('search');
            $sort = $request->query->get('sort');
            $sortDirection = $request->query->get('sortDirection', 'asc');
            $userId = $this->userContextService->getCurrentUser()?->getId();

            if ($userId === null) {
                return $this->responseFormatter->formatError(
                    'user_not_authenticated',
                    Response::HTTP_UNAUTHORIZED,
                    message: 'User not authenticated',
                );
            }

            // Use service-level filtering for groups with permission checking
            $deleted = $this->deletedLists->filterFor($request->query->get('deleted'), 'admin.group.delete');
            $result = $this->adminGroupService->getFilteredGroups(
                $userId,
                $page,
                $pageSize,
                $search,
                $sort,
                $sortDirection,
                $deleted
            );

            return $this->responseFormatter->formatSuccess($result);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get single group by ID with ACLs
     * Filtered by group access permissions
     *
     * @route /admin/groups/{groupId}
     * @method GET
     */
    public function getGroupById(int $groupId): JsonResponse
    {
        try {
            // Read grant on the group (rule 4.6g); checked before the shared cache read.
            $refusal = $this->refusalToRead($groupId);
            if ($refusal !== null) {
                return $refusal;
            }

            $group = $this->adminGroupService->getGroupById($groupId);
            return $this->responseFormatter->formatSuccess($group);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Create new group
     *
     * @route /admin/groups
     * @method POST
     */
    public function createGroup(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/create_group', $this->jsonSchemaValidationService);
            
            $group = $this->adminGroupService->createGroup($this->toAssocArray($data));
            
            return $this->responseFormatter->formatSuccess(
                $group,
                null,
                Response::HTTP_CREATED
            );
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Update existing group
     * Filtered by group access permissions
     *
     * @route /admin/groups/{groupId}
     * @method PUT
     */
    public function updateGroup(int $groupId, Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/update_group', $this->jsonSchemaValidationService);
            $userId = $this->userContextService->getCurrentUser()?->getId();

            if ($userId === null) {
                return $this->responseFormatter->formatError(
                    'user_not_authenticated',
                    Response::HTTP_UNAUTHORIZED,
                    message: 'User not authenticated',
                );
            }

            // Check if user has permission to update this specific group
            // Admin users bypass permission checks
            if (!$this->dataAccessSecurityService->userHasAdminRole($userId)) {
                if (!$this->adminGroupService->canAccessGroup($userId, $groupId, DataAccessSecurityService::PERMISSION_UPDATE)) {
                    return $this->responseFormatter->formatError('access_denied', Response::HTTP_FORBIDDEN, message: 'Access denied');
                }
            }

            $group = $this->adminGroupService->updateGroup($userId, $groupId, $this->toAssocArray($data));
            // Group cache is automatically invalidated by the service

            return $this->responseFormatter->formatSuccess($group);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Delete group
     * Filtered by group access permissions
     *
     * @route /admin/groups/{groupId}
     * @method DELETE
     */
    public function deleteGroup(int $groupId): JsonResponse
    {
        try {
            $userId = $this->userContextService->getCurrentUser()?->getId();

            if ($userId === null) {
                return $this->responseFormatter->formatError(
                    'user_not_authenticated',
                    Response::HTTP_UNAUTHORIZED,
                    message: 'User not authenticated',
                );
            }

            // Check if user has permission to delete this specific group
            // Admin users bypass permission checks
            if (!$this->dataAccessSecurityService->userHasAdminRole($userId)) {
                if (!$this->adminGroupService->canAccessGroup($userId, $groupId, DataAccessSecurityService::PERMISSION_DELETE)) {
                    return $this->responseFormatter->formatError('access_denied', Response::HTTP_FORBIDDEN, message: 'Access denied');
                }
            }

            $this->adminGroupService->deleteGroup($userId, $groupId);

            // Group cache is automatically invalidated by the service

            return $this->responseFormatter->formatSuccess(['deleted' => true]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Restore a group that was marked deleted (needs the delete grant on the group)
     *
     * @route /admin/groups/{groupId}/restore
     * @method POST
     */
    public function restoreGroup(int $groupId): JsonResponse
    {
        try {
            $userId = $this->userContextService->getCurrentUser()?->getId();

            if ($userId === null) {
                return $this->responseFormatter->formatError(
                    'user_not_authenticated',
                    Response::HTTP_UNAUTHORIZED,
                    message: 'User not authenticated',
                );
            }

            $this->adminGroupService->restoreGroup($userId, $groupId);

            return $this->responseFormatter->formatSuccess(['restored' => true], 'responses/admin/restored');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The history of a group: its settings and the pages it sees, one revision per change (newest first)
     *
     * @route /admin/groups/{groupId}/history
     * @method GET
     */
    public function getGroupHistory(Request $request, int $groupId): JsonResponse
    {
        try {
            // Read grant on the group (rule 4.6g); checked before the shared cache read.
            $refusal = $this->refusalToRead($groupId);
            if ($refusal !== null) {
                return $refusal;
            }

            return $this->responseFormatter->formatSuccess($this->adminGroupService->getGroupHistory(
                $groupId,
                max(1, (int) $request->query->get('page', 1)),
                max(1, (int) $request->query->get('page_size', 20)),
            ));
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get group ACLs
     * 
     * @route /admin/groups/{groupId}/acls
     * @method GET
     */
    public function getGroupAcls(int $groupId): JsonResponse
    {
        try {
            // Read grant on the group (rule 4.6g); checked before the shared cache read.
            $refusal = $this->refusalToRead($groupId);
            if ($refusal !== null) {
                return $refusal;
            }

            $acls = $this->adminGroupPageAccess->getGroupAcls($groupId);
            return $this->responseFormatter->formatSuccess(['acls' => $acls]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Update group ACLs (bulk update)
     * 
     * @route /admin/groups/{groupId}/acls
     * @method PUT
     */
    public function updateGroupAcls(int $groupId, Request $request): JsonResponse
    {
        try {
            $userId = $this->userContextService->getCurrentUser()?->getId();

            if ($userId === null) {
                return $this->responseFormatter->formatError(
                    'user_not_authenticated',
                    Response::HTTP_UNAUTHORIZED,
                    message: 'User not authenticated',
                );
            }

            $data = $this->validateRequest($request, 'requests/admin/update_group_acls', $this->jsonSchemaValidationService);

            $acls = $this->adminGroupPageAccess->updateGroupAcls(
                $userId,
                $groupId,
                $this->asListOfArrays($data['acls'] ?? null)
            );

            // Permissions cache is automatically invalidated by the service

            return $this->responseFormatter->formatSuccess(['acls' => $acls]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The answer for a caller who may not read the group: 401 when not signed in, 403 without the read grant
     * (a superuser passes through hasPermission); null when the caller may read it.
     */
    private function refusalToRead(int $groupId): ?JsonResponse
    {
        $currentUserId = $this->userContextService->getCurrentUser()?->getId();
        if ($currentUserId === null) {
            return $this->responseFormatter->formatError('user_not_authenticated', Response::HTTP_UNAUTHORIZED, message: 'User not authenticated');
        }

        if (!$this->dataAccessSecurityService->hasPermission(
            $currentUserId,
            LookupService::RESOURCE_TYPES_GROUP,
            $groupId,
            DataAccessSecurityService::PERMISSION_READ
        )) {
            return $this->responseFormatter->formatError(
                'access_denied',
                Response::HTTP_FORBIDDEN,
                message: 'Access denied: you cannot read group ' . $groupId,
            );
        }

        return null;
    }
}

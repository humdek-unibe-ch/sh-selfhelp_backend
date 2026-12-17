<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\ServiceException;
use App\Service\Action\ActionBlinding;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\AdminTestClockService;
use App\Service\CMS\Admin\AdminUserActivationService;
use App\Service\CMS\Admin\AdminUserBatchService;
use App\Service\CMS\Admin\AdminUserCsv;
use App\Service\CMS\Admin\AdminUserGuard;
use App\Service\CMS\Admin\AdminUserImpersonationService;
use App\Service\CMS\Admin\AdminUserMembershipService;
use App\Service\CMS\Admin\AdminUserReader;
use App\Service\CMS\Admin\AdminUserService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\Security\DataAccessSecurityService;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin User Controller
 * 
 * Handles all user management operations for admin interface
 */
class AdminUserController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly AdminUserService $adminUserService,
        private readonly AdminUserReader $adminUserReader,
        private readonly AdminUserMembershipService $adminUserMemberships,
        private readonly AdminUserBatchService $adminUserBatch,
        private readonly AdminUserActivationService $adminUserActivation,
        private readonly AdminUserImpersonationService $adminUserImpersonation,
        private readonly AdminUserGuard $adminUserGuard,
        private readonly AdminUserCsv $adminUserCsv,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly UserContextService $userContextService,
        private readonly AdminTestClockService $testClock,
        private readonly ActionBlinding $actionBlinding,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Move the clock of a test participant forward (`{"advance": "1d" | "1w" | "<n>h"}`) or back to the real time
     * (`{"reset": true}`); jobs that become due run on the next scheduler tick (C11)
     *
     * @route /admin/users/{userId}/test-clock
     * @method POST
     */
    public function setTestClock(Request $request, int $userId): JsonResponse
    {
        $data = $this->validateRequest($request, 'requests/admin/test_clock', $this->jsonSchemaValidationService);

        try {
            return $this->responseFormatter->formatSuccess(
                $this->testClock->set($userId, $this->asStringOrNullField($data, 'advance'), $this->asBoolField($data, 'reset')),
                'responses/admin/users/test_clock'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get users with pagination, search, and sorting
     * Filtered by group access permissions
     */
    public function getUsers(Request $request): JsonResponse
    {
        try {
            $page = (int)$request->query->get('page', 1);
            $pageSize = (int)$request->query->get('pageSize', 20);
            $search = $request->query->get('search');
            $sort = $request->query->get('sort');
            $direction = $request->query->get('direction');
            $sortDirection = is_string($direction) && $direction !== ''
                ? $direction
                : $request->query->get('sortDirection', 'asc');
            $status = $request->query->getString('status') ?: null;
            $groupId = $request->query->getInt('id_groups') ?: null;
            $roleId = $request->query->getInt('id_roles') ?: null;
            $userId = $this->requireCallerId();

            // Use service-level filtering for users with permission checking
            $result = $this->adminUserReader->getFilteredUsers(
                $userId,
                $page,
                $pageSize,
                $search,
                $sort,
                $sortDirection,
                $status,
                $groupId,
                $roleId
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/users/users_envelope');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get user counts per status bucket for the admin Users page tiles.
     *
     * Scoped to the caller's visible users so the tiles reconcile with the
     * list; see AdminUserReader::STATUS_BUCKETS for the precedence rule.
     *
     * @route /admin/users/stats
     * @method GET
     */
    public function getUserStats(): JsonResponse
    {
        try {
            $userId = $this->requireCallerId();

            $stats = $this->adminUserReader->getUserStats($userId);

            return $this->responseFormatter->formatSuccess($stats, 'responses/admin/users/user_stats_envelope');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Delete several users, reporting per-user failures.
     *
     * @route /admin/users/bulk-delete
     * @method POST
     */
    public function bulkDeleteUsers(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/bulk_user_ids', $this->jsonSchemaValidationService);
            $currentUserId = $this->requireCallerId();

            $result = $this->adminUserBatch->bulkDeleteUsers(
                $currentUserId,
                $this->userIdsFrom($data)
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/users/bulk_operation_result');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Add several users to several groups.
     *
     * @route /admin/users/bulk-add-to-group
     * @method POST
     */
    public function bulkAddUsersToGroups(Request $request): JsonResponse
    {
        try {
            $data = $this->toAssocArray(
                $this->validateRequest($request, 'requests/admin/bulk_group_membership', $this->jsonSchemaValidationService)
            );
            $currentUserId = $this->requireCallerId();

            $result = $this->adminUserBatch->bulkAddUsersToGroups(
                $currentUserId,
                is_array($data['user_ids'] ?? null) ? $data['user_ids'] : [],
                is_array($data['group_ids'] ?? null) ? $data['group_ids'] : []
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/users/bulk_operation_result');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Remove several users from several groups.
     *
     * @route /admin/users/bulk-remove-from-group
     * @method POST
     */
    public function bulkRemoveUsersFromGroups(Request $request): JsonResponse
    {
        try {
            $data = $this->toAssocArray(
                $this->validateRequest($request, 'requests/admin/bulk_group_membership', $this->jsonSchemaValidationService)
            );
            $currentUserId = $this->requireCallerId();

            $result = $this->adminUserBatch->bulkRemoveUsersFromGroups(
                $currentUserId,
                is_array($data['user_ids'] ?? null) ? $data['user_ids'] : [],
                is_array($data['group_ids'] ?? null) ? $data['group_ids'] : []
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/users/bulk_operation_result');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Send the activation mail to several users.
     *
     * @route /admin/users/bulk-send-activation
     * @method POST
     */
    public function bulkSendActivationMail(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/bulk_user_ids', $this->jsonSchemaValidationService);
            $currentUserId = $this->requireCallerId();

            $result = $this->adminUserBatch->bulkSendActivationMail(
                $currentUserId,
                $this->userIdsFrom($data)
            );

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/users/bulk_operation_result');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Export the filtered user set as CSV.
     *
     * Returns raw CSV rather than the JSON envelope; the frontend reads the
     * filename from Content-Disposition.
     *
     * @route /admin/users/export
     * @method GET
     */
    public function exportUsers(Request $request): Response
    {
        try {
            $currentUserId = $this->requireCallerId();
            $rows = $this->adminUserReader->exportUsers(
                $currentUserId,
                $request->query->getString('search') ?: null,
                $request->query->getString('status') ?: null,
                $request->query->getInt('id_groups') ?: null,
                $request->query->getInt('id_roles') ?: null
            );
        } catch (\Exception $e) {
            // An invalid filter must surface as a normal API error, not as a
            // half-written CSV download.
            return $this->responseFormatter->formatThrowable($e);
        }

        $filename = 'users_' . \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Ymd_His') . '.csv';

        $response = new StreamedResponse(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            $this->adminUserCsv->write($out, $rows);

            fclose($out);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }

    /**
     * Import users from an uploaded CSV.
     *
     * @route /admin/users/import
     * @method POST
     */
    public function importUsers(Request $request): JsonResponse
    {
        try {
            $file = $request->files->get('file');

            if (!$file instanceof UploadedFile) {
                return $this->responseFormatter->formatError(
                    'file_required',
                    Response::HTTP_BAD_REQUEST,
                    message: 'A CSV file is required in the "file" field',
                );
            }

            $currentUserId = $this->requireCallerId();

            $result = $this->adminUserBatch->importUsers($currentUserId, $this->adminUserCsv->parseUpload($file));

            return $this->responseFormatter->formatSuccess($result, 'responses/admin/users/user_import_result');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get single user by ID
     * Filtered by group access permissions
     *
     * @route /admin/users/{userId}
     * @method GET
     */
    public function getUserById(int $userId): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            // Check if user has permission to view this specific user
            // Admin users bypass permission checks
            if (!$this->dataAccessSecurityService->userHasAdminRole($currentUserId)) {
                if (!$this->adminUserGuard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_READ)) {
                    return $this->responseFormatter->formatError('access_denied', Response::HTTP_FORBIDDEN, message: 'Access denied');
                }
            }

            $user = $this->adminUserReader->getUserById($userId);
            return $this->responseFormatter->formatSuccess($user, 'responses/admin/users/user_envelope');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Create new user
     * Checks if user can create users in specified groups
     *
     * @route /admin/users
     * @method POST
     */
    public function createUser(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/create_user', $this->jsonSchemaValidationService);
            $currentUserId = $this->requireCallerId();

            // The service checks the CREATE right on every group and that the
            // caller holds every role they hand out.
            $user = $this->adminUserService->createUser($currentUserId, $this->toAssocArray($data));

            return $this->responseFormatter->formatSuccess(
                $user,
                'responses/admin/users/user_envelope',
                Response::HTTP_CREATED
            );
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Update existing user
     * Checks if user can update users in the target user's group
     *
     * @route /admin/users/{userId}
     * @method PUT
     */
    public function updateUser(int $userId, Request $request): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            $data = $this->validateRequest($request, 'requests/admin/update_user', $this->jsonSchemaValidationService);

            $user = $this->adminUserService->updateUser($currentUserId, $userId, $this->toAssocArray($data));

            return $this->responseFormatter->formatSuccess($user, 'responses/admin/users/user_envelope');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Delete user
     * Checks if user can delete users in the target user's group
     *
     * @route /admin/users/{userId}
     * @method DELETE
     */
    public function deleteUser(int $userId): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            $this->adminUserService->deleteUser($currentUserId, $userId);

            return $this->responseFormatter->formatSuccess(['deleted' => true]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Block/Unblock user
     * Checks if user can update users in the target user's group
     *
     * @route /admin/users/{userId}/block
     * @method PATCH
     */
    public function toggleUserBlock(int $userId, Request $request): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            // Check if user has UPDATE permission for this specific user
            if (!$this->adminUserGuard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_UPDATE)) {
                return $this->responseFormatter->formatError('access_denied', Response::HTTP_FORBIDDEN, message: 'Access denied');
            }

            // Require an explicit boolean: previously a missing/invalid body
            // silently defaulted to blocking the user, which is a surprising
            // and risky default for a destructive toggle.
            $data = json_decode($request->getContent(), true);
            if (!is_array($data) || !array_key_exists('blocked', $data) || !is_bool($data['blocked'])) {
                return $this->responseFormatter->formatError(
                    'invalid_blocked',
                    Response::HTTP_BAD_REQUEST,
                    message: "Validation failed: 'blocked' must be provided as a boolean",
                );
            }

            $user = $this->adminUserService->toggleUserBlock($userId, $data['blocked']);

            return $this->responseFormatter->formatSuccess($user, 'responses/admin/users/user_envelope');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get user groups
     * Filtered by group access permissions
     *
     * @route /admin/users/{userId}/groups
     * @method GET
     */
    public function getUserGroups(int $userId): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            // Check if user has permission to view this user's groups
            if (!$this->adminUserGuard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_READ)) {
                return $this->responseFormatter->formatError('access_denied', Response::HTTP_FORBIDDEN, message: 'Access denied');
            }

            $groups = $this->adminUserReader->getUserGroups($userId);
            return $this->responseFormatter->formatSuccess(['groups' => $groups]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The history of a user's own fields (name, email, language, timezone, preferences, test clock).
     *
     * @route /admin/users/{userId}/history
     * @method GET
     */
    public function getUserHistory(Request $request, int $userId): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            if (!$this->adminUserGuard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_READ)) {
                return $this->responseFormatter->formatError('access_denied', Response::HTTP_FORBIDDEN, message: 'Access denied');
            }

            return $this->responseFormatter->formatSuccess($this->adminUserReader->getUserHistory(
                $userId,
                max(1, (int) $request->query->get('page', 1)),
                max(1, (int) $request->query->get('page_size', 20)),
            ), 'responses/admin/revision_history');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The history of a user's groups and roles: one revision per change (newest first), with the door and the actor.
     *
     * @route /admin/users/{userId}/memberships/history
     * @method GET
     */
    public function getMembershipHistory(Request $request, int $userId): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            if (!$this->adminUserGuard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_READ)) {
                return $this->responseFormatter->formatError('access_denied', Response::HTTP_FORBIDDEN, message: 'Access denied');
            }

            // A change made by a job of a randomized action shows the neutral text to a caller who may not see arms (C19).
            return $this->responseFormatter->formatSuccess($this->actionBlinding->blindMembershipHistory($this->adminUserReader->getMembershipHistory(
                $userId,
                max(1, (int) $request->query->get('page', 1)),
                max(1, (int) $request->query->get('page_size', 20)),
            )), 'responses/admin/revision_history');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get user roles
     * Filtered by group access permissions
     *
     * @route /admin/users/{userId}/roles
     * @method GET
     */
    public function getUserRoles(int $userId): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            // Check if user has permission to view this user's roles
            if (!$this->adminUserGuard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_READ)) {
                return $this->responseFormatter->formatError('access_denied', Response::HTTP_FORBIDDEN, message: 'Access denied');
            }

            $roles = $this->adminUserReader->getUserRoles($userId);
            return $this->responseFormatter->formatSuccess(['roles' => $roles]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Add groups to user
     * Checks if user can update users in the target user's group
     *
     * @route /admin/users/{userId}/groups
     * @method POST
     */
    public function addGroupsToUser(int $userId, Request $request): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            $data = json_decode($request->getContent(), true);
            $groupIds = is_array($data) ? ($data['group_ids'] ?? []) : [];

            if (!is_array($groupIds) || empty($groupIds)) {
                return $this->responseFormatter->formatError(
                    'group_ids_array_required',
                    Response::HTTP_BAD_REQUEST,
                    message: 'group_ids array is required',
                );
            }

            // The service checks UPDATE on the user and on every group added.
            $groups = $this->adminUserMemberships->addGroupsToUser($currentUserId, $userId, $groupIds);

            return $this->responseFormatter->formatSuccess(['groups' => $groups]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Remove groups from user
     * 
     * @route /admin/users/{userId}/groups
     * @method DELETE
     */
    public function removeGroupsFromUser(int $userId, Request $request): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            $data = json_decode($request->getContent(), true);
            $groupIds = is_array($data) ? ($data['group_ids'] ?? []) : [];
            
            if (!is_array($groupIds) || empty($groupIds)) {
                return $this->responseFormatter->formatError(
                    'group_ids_array_required',
                    Response::HTTP_BAD_REQUEST,
                    message: 'group_ids array is required',
                );
            }
            
            // The service checks UPDATE on the user and on every group removed.
            $groups = $this->adminUserMemberships->removeGroupsFromUser($currentUserId, $userId, $groupIds);
            
            // Invalidate user and permissions cache
            // User cache is automatically invalidated by the service
            // Permissions cache is automatically invalidated by the service
            
            return $this->responseFormatter->formatSuccess(['groups' => $groups]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Add roles to user
     * 
     * @route /admin/users/{userId}/roles
     * @method POST
     */
    public function addRolesToUser(int $userId, Request $request): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            $data = json_decode($request->getContent(), true);
            $roleIds = is_array($data) ? ($data['role_ids'] ?? []) : [];
            
            if (!is_array($roleIds) || empty($roleIds)) {
                return $this->responseFormatter->formatError(
                    'role_ids_array_required',
                    Response::HTTP_BAD_REQUEST,
                    message: 'role_ids array is required',
                );
            }
            
            // The service checks UPDATE on the user and that the caller holds every role added.
            $roles = $this->adminUserMemberships->addRolesToUser($currentUserId, $userId, $roleIds);
            
            // Invalidate user and permissions cache
            // User cache is automatically invalidated by the service
            // Permissions cache is automatically invalidated by the service
            
            return $this->responseFormatter->formatSuccess(['roles' => $roles]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Remove roles from user
     * 
     * @route /admin/users/{userId}/roles
     * @method DELETE
     */
    public function removeRolesFromUser(int $userId, Request $request): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            $data = json_decode($request->getContent(), true);
            $roleIds = is_array($data) ? ($data['role_ids'] ?? []) : [];
            
            if (!is_array($roleIds) || empty($roleIds)) {
                return $this->responseFormatter->formatError(
                    'role_ids_array_required',
                    Response::HTTP_BAD_REQUEST,
                    message: 'role_ids array is required',
                );
            }
            
            // The service checks UPDATE on the user and that the caller holds every role removed.
            $roles = $this->adminUserMemberships->removeRolesFromUser($currentUserId, $userId, $roleIds);
            
            // Invalidate user and permissions cache
            // User cache is automatically invalidated by the service
            // Permissions cache is automatically invalidated by the service
            
            return $this->responseFormatter->formatSuccess(['roles' => $roles]);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Send activation mail to user
     * 
     * @route /admin/users/{userId}/send-activation-mail
     * @method POST
     */
    public function sendActivationMail(int $userId): JsonResponse
    {
        try {
            $result = $this->adminUserActivation->sendActivationMail($userId);
            return $this->responseFormatter->formatSuccess($result);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Clean user data
     * 
     * @route /admin/users/{userId}/clean-data
     * @method POST
     */
    public function cleanUserData(int $userId): JsonResponse
    {
        try {
            $currentUserId = $this->requireCallerId();

            $result = $this->adminUserService->cleanUserData($currentUserId, $userId);
            return $this->responseFormatter->formatSuccess($result, 'responses/admin/users/clean_user_data');
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Start an impersonation session.
     *
     * Returns a short-lived JWT plus the target email and expiry. Callers
     * are expected to put the JWT into an httpOnly cookie (see the BFF
     * route `/api/admin/users/{id}/impersonate` on the Next.js side) and
     * never expose it to JavaScript.
     *
     * @route /admin/users/{userId}/impersonate
     * @method POST
     */
    public function impersonateUser(int $userId): JsonResponse
    {
        try {
            $currentUser = $this->userContextService->getCurrentUser();
            if ($currentUser === null) {
                return $this->responseFormatter->formatError(
                    'user_not_authenticated',
                    Response::HTTP_UNAUTHORIZED,
                    message: 'User not authenticated',
                );
            }

            $result = $this->adminUserImpersonation->impersonateUser((int) $currentUser->getId(), $userId);
            return $this->responseFormatter->formatSuccess($result);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Stop an impersonation session.
     *
     * The endpoint must be called WITH the impersonation JWT in the
     * Authorization header (i.e. while still impersonating). Server-side
     * we recover the original admin id from the `act.sub` claim, blacklist
     * the token so it cannot be replayed, and write an audit entry.
     *
     * Idempotent: calling without an impersonation token returns 200 with
     * `stopped: false` so the BFF can safely retry.
     *
     * @route /admin/users/stop-impersonate
     * @method POST
     */
    public function stopImpersonateUser(Request $request): JsonResponse
    {
        try {
            $currentUser = $this->userContextService->getCurrentUser();
            if ($currentUser === null) {
                return $this->responseFormatter->formatError(
                    'user_not_authenticated',
                    Response::HTTP_UNAUTHORIZED,
                    message: 'User not authenticated',
                );
            }

            $authHeader = $request->headers->get('Authorization', '');
            if (!str_starts_with($authHeader, 'Bearer ')) {
                return $this->responseFormatter->formatSuccess(['stopped' => false]);
            }

            $token = substr($authHeader, 7);
            $payload = $request->attributes->get('_jwt_payload');
            if (!is_array($payload)) {
                return $this->responseFormatter->formatSuccess(['stopped' => false]);
            }

            if (empty($payload['impersonation'])) {
                return $this->responseFormatter->formatSuccess(['stopped' => false]);
            }

            $act = is_array($payload['act'] ?? null) ? $payload['act'] : [];
            $adminRaw = $act['sub'] ?? 0;
            $adminUserId = is_numeric($adminRaw) ? (int) $adminRaw : 0;
            $targetRaw = $payload['id_users'] ?? $currentUser->getId();
            $targetUserId = is_numeric($targetRaw) ? (int) $targetRaw : 0;

            if ($adminUserId <= 0) {
                return $this->responseFormatter->formatError(
                    'invalid_impersonation_token',
                    Response::HTTP_BAD_REQUEST,
                    message: 'Invalid impersonation token',
                );
            }

            $result = $this->adminUserImpersonation->stopImpersonateUser($adminUserId, $targetUserId, $token);
            return $this->responseFormatter->formatSuccess($result);
        } catch (\Exception $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Read `user_ids` from a schema-validated bulk request body.
     *
     * @return array<mixed>
     */
    private function userIdsFrom(mixed $data): array
    {
        $userIds = $this->toAssocArray($data)['user_ids'] ?? null;

        return is_array($userIds) ? $userIds : [];
    }

    /**
     * The id of the signed-in user; the 401 ends in the same JSON error as before.
     */
    private function requireCallerId(): int
    {
        $userId = $this->userContextService->getCurrentUser()?->getId();
        if ($userId === null) {
            throw ServiceException::withText('user_not_authenticated', 'User not authenticated', Response::HTTP_UNAUTHORIZED);
        }

        return $userId;
    }
} 
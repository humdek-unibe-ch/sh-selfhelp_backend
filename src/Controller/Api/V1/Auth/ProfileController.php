<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Auth;

use App\Controller\Trait\RequestValidatorTrait;
use App\Entity\User;
use App\Exception\RequestValidationException;
use App\Service\Auth\ProfileService;
use App\Service\Auth\UserContextService;
use App\Service\Auth\UserDataService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Exception\ServiceException;

/**
 * API V1 Profile Controller
 *
 * Handles user profile management endpoints for API v1
 */
class ProfileController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly UserContextService $userContextService,
        private readonly UserDataService $userDataService,
        private readonly ProfileService $profileService,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Update user name
     *
     * @route /auth/user/name
     * @method PUT
     */
    public function updateName(Request $request): JsonResponse
    {
        try {
            // Get the authenticated user
            $currentUser = $this->userContextService->getCurrentUser();
            if (!$currentUser) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/update_name', $this->jsonSchemaValidationService);

            $newName = $this->asStringField($data, 'name');

            // Update name using the service
            $updatedUser = $this->profileService->updateName($currentUser, $newName);

            // Get updated user data
            $userData = $this->userDataService->getUserData($updatedUser);

            return $this->responseFormatter->formatSuccess(
                $userData,
                'responses/auth/user_data',
                Response::HTTP_OK,
                true
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Update name error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('name_update_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.profile.name_update_failed');
        }
    }

    /**
     * Update user timezone
     *
     * @route /auth/user/timezone
     * @method PUT
     */
    public function updateTimezone(Request $request): JsonResponse
    {
        try {
            // Get the authenticated user
            $currentUser = $this->userContextService->getCurrentUser();
            if (!$currentUser) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/update_timezone', $this->jsonSchemaValidationService);

            $timezoneId = $this->asIntField($data, 'timezone_id');

            // Update timezone using the service
            $updatedUser = $this->profileService->updateTimezone($currentUser, $timezoneId);

            // Get updated user data
            $userData = $this->userDataService->getUserData($updatedUser);

            return $this->responseFormatter->formatSuccess(
                $userData,
                'responses/auth/user_data',
                Response::HTTP_OK,
                true
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Update timezone error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('timezone_update_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.profile.timezone_update_failed');
        }
    }

    /**
     * Update user communication (email/notification) preferences
     *
     * @route /auth/user/communication-preferences
     * @method PUT
     */
    public function updateCommunicationPreferences(Request $request): JsonResponse
    {
        try {
            // Get the authenticated user
            $currentUser = $this->userContextService->getCurrentUser();
            if (!$currentUser) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/update_communication_preferences', $this->jsonSchemaValidationService);

            $receivesNotifications = (bool) $data['receives_notifications'];
            $receivesEmails = (bool) $data['receives_emails'];

            // Update preferences using the service
            $updatedUser = $this->profileService->updateCommunicationPreferences(
                $currentUser,
                $receivesNotifications,
                $receivesEmails
            );

            // Get updated user data
            $userData = $this->userDataService->getUserData($updatedUser);

            return $this->responseFormatter->formatSuccess(
                $userData,
                'responses/auth/user_data',
                Response::HTTP_OK,
                true
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Update communication preferences error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('preferences_update_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.profile.preferences_update_failed');
        }
    }

    /**
     * Update user password
     *
     * @route /auth/user/password
     * @method PUT
     */
    public function updatePassword(Request $request): JsonResponse
    {
        try {
            // Get the authenticated user
            $currentUser = $this->userContextService->getCurrentUser();
            if (!$currentUser) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/update_password', $this->jsonSchemaValidationService);

            $currentPassword = $this->asStringField($data, 'current_password');
            $newPassword = $this->asStringField($data, 'new_password');

            // Update password using the service
            $this->profileService->updatePassword($currentUser, $currentPassword, $newPassword);

            return $this->responseFormatter->formatSuccess([
                'message' => 'Password updated successfully'
            ], null, Response::HTTP_OK, true);
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Update password error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('password_update_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.profile.password_update_failed');
        }
    }

    /**
     * Delete user account
     *
     * @route /auth/user/account
     * @method DELETE
     */
    public function deleteAccount(Request $request): JsonResponse
    {
        try {
            // Get the authenticated user
            $currentUser = $this->userContextService->getCurrentUser();
            if (!$currentUser) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/delete_account', $this->jsonSchemaValidationService);

            $emailConfirmation = $this->asStringField($data, 'email_confirmation');

            // Delete account using the service
            $this->profileService->deleteAccount($currentUser, $emailConfirmation);

            return $this->responseFormatter->formatSuccess([
                'message' => 'Account deleted successfully'
            ], null, Response::HTTP_OK, false);
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Delete account error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('account_delete_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.profile.account_delete_failed');
        }
    }

    /**
     * Update whether the signed-in person shares activity.
     *
     * @route /auth/user/activity-preference
     * @method PUT
     */
    public function updateActivityPreference(Request $request): JsonResponse
    {
        try {
            $currentUser = $this->userContextService->getCurrentUser();
            if (!$currentUser) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            $data = $this->validateRequest($request, 'requests/auth/activity_preference', $this->jsonSchemaValidationService);
            $share = $this->asBoolField($data, 'share');

            $this->profileService->setActivityChoice((int) $currentUser->getId(), $share);

            $userData = $this->userDataService->getUserData($currentUser);
            $activity = $userData['activity'] ?? null;
            if (!is_array($activity)) {
                throw ServiceException::keyed('activity_missing', 'server.profile.activity_missing', Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->responseFormatter->formatSuccess(
                $activity,
                'responses/auth/activity',
                Response::HTTP_OK,
                true
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Update activity preference error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('activity_preference_update_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.profile.activity_preference_update_failed');
        }
    }
}

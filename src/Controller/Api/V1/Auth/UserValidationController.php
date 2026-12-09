<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Auth;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Service\Auth\UserValidationCompletionService;
use App\Service\Auth\UserValidationService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API V1 User Validation Controller
 *
 * Handles user account validation endpoints for API v1
 */
class UserValidationController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly UserValidationService $userValidationService,
        private readonly UserValidationCompletionService $completionService,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Check if validation token is valid before showing the form
     *
     * @route /validate/{user_id}/{token}
     * @method GET
     */
    public function validateToken(Request $request): JsonResponse
    {
        $userId = 0;
        $token = '';
        try {
            // Get route parameters from request attributes
            $userIdRaw = $request->attributes->get('user_id');
            $userId = is_numeric($userIdRaw) ? (int) $userIdRaw : 0;
            $tokenRaw = $request->attributes->get('token');
            $token = is_string($tokenRaw) ? $tokenRaw : '';

            // Validate parameters
            if (!$userId || !$token) {
                return $this->responseFormatter->formatError(
                    'Invalid route parameters',
                    Response::HTTP_BAD_REQUEST
                );
            }

            // Find the user and check that the token is the one stored for them (404 / 400)
            $user = $this->userValidationService->requireUserForToken($userId, $token);

            // Token is valid, return user information for form display
            return $this->responseFormatter->formatSuccess([
                'user_id' => $userId,
                'email' => $user->getEmail(),
                'name' => $user->getName(),
                'token_valid' => true,
                'message' => 'Token is valid. You can proceed with account setup.'
            ], 'responses/auth/validate_token', Response::HTTP_OK, false);

        } catch (ServiceException $e) {
            return $this->responseFormatter->formatError($e->getMessage(), $e->getCode());
        } catch (\Exception $e) {
            $this->logger->error('Token validation check error', [
                'userId' => $userId,
                'token' => substr($token, 0, 8) . '...', // Log only first 8 chars for security
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return $this->responseFormatter->formatError(
                'An error occurred while validating the token.',
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Complete user validation with password, name and additional form inputs
     *
     * @route /validate/{user_id}/{token}/complete
     * @method POST
     *
     * Additional validation-form inputs are saved through `DataService` so they
     * participate in the same Symfony action scheduling pipeline as normal forms.
     */
    public function completeValidation(Request $request): JsonResponse
    {
        $userId = 0;
        $token = '';
        try {
            // Get route parameters from request attributes
            $userIdRaw = $request->attributes->get('user_id');
            $userId = is_numeric($userIdRaw) ? (int) $userIdRaw : 0;
            $tokenRaw = $request->attributes->get('token');
            $token = is_string($tokenRaw) ? $tokenRaw : '';

            // Validate parameters
            if (!$userId || !$token) {
                return $this->responseFormatter->formatError(
                    'Invalid route parameters',
                    Response::HTTP_BAD_REQUEST
                );
            }

            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/complete_validation', $this->jsonSchemaValidationService);

            // Extract user data
            $password = $this->asStringField($data, 'password');
            $name = $this->asStringOrNullField($data, 'name');
            $formInputs = $this->asArrayField($data, 'form_inputs');
            $sectionId = $this->asIntOrNullField($data, 'section_id');

            // Activates the account, sets password and name, saves the extra form inputs
            $user = $this->completionService->complete($userId, $token, $password, $name, $formInputs, $sectionId);

            return $this->responseFormatter->formatSuccess([
                'message' => 'Account validation completed successfully',
                'user_id' => $userId,
                'email' => $user->getEmail(),
                'name' => $user->getName()
            ], 'responses/auth/complete_validation', Response::HTTP_OK, true);

        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return $this->responseFormatter->formatError(
                $e->getMessage(),
                Response::HTTP_BAD_REQUEST
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatError($e->getMessage(), $e->getCode());
        } catch (\Exception $e) {
            $this->logger->error('Complete validation error', [
                'userId' => $userId,
                'token' => substr($token, 0, 8) . '...',
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return $this->responseFormatter->formatError(
                'An error occurred while completing validation.',
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
}

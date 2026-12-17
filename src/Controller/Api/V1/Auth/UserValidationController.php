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
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Check if validation token is valid before showing the form
     *
     * @route /validate/{token}
     * @method GET
     */
    public function validateToken(Request $request): JsonResponse
    {
        $token = '';
        try {
            $tokenRaw = $request->attributes->get('token');
            $token = is_string($tokenRaw) ? $tokenRaw : '';

            if ($token === '') {
                throw ServiceException::keyed('validation_token_invalid', 'server.validation.invalid_token', Response::HTTP_NOT_FOUND);
            }

            $user = $this->userValidationService->requireUserForToken($token);

            return $this->responseFormatter->formatSuccess([
                'user_id' => $user->getId(),
                'email' => $user->getEmail(),
                'name' => $user->getName(),
                'token_valid' => true,
                'message' => 'Token is valid. You can proceed with account setup.',
            ], 'responses/auth/validate_token', Response::HTTP_OK, false);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Exception $e) {
            $this->logger->error('Token validation check error', [
                'token' => substr($token, 0, 8) . '...',
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->responseFormatter->formatError('check_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.validation.check_failed');
        }
    }

    /**
     * Complete user validation with password, name and additional form inputs
     *
     * @route /validate/{token}/complete
     * @method POST
     *
     * Additional validation-form inputs are saved through `DataService` so they
     * participate in the same Symfony action scheduling pipeline as normal forms.
     */
    public function completeValidation(Request $request): JsonResponse
    {
        $token = '';
        try {
            $tokenRaw = $request->attributes->get('token');
            $token = is_string($tokenRaw) ? $tokenRaw : '';

            if ($token === '') {
                throw ServiceException::keyed('validation_token_invalid', 'server.validation.invalid_token', Response::HTTP_NOT_FOUND);
            }

            $data = $this->validateRequest($request, 'requests/auth/complete_validation', $this->jsonSchemaValidationService);

            $password = $this->asStringField($data, 'password');
            $name = $this->asStringOrNullField($data, 'name');
            $formInputs = $this->asArrayField($data, 'form_inputs');
            $sectionId = $this->asIntOrNullField($data, 'section_id');

            $user = $this->completionService->complete($token, $password, $name, $formInputs, $sectionId);

            return $this->responseFormatter->formatSuccess([
                'message' => 'Account validation completed successfully',
                'user_id' => $user->getId(),
                'email' => $user->getEmail(),
                'name' => $user->getName(),
            ], 'responses/auth/complete_validation', Response::HTTP_OK, true);
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            $this->logger->info('Complete validation refused', ['exception' => $e->getMessage()]);
            return $this->responseFormatter->formatError('invalid_request', Response::HTTP_BAD_REQUEST, messageKey: 'server.validation.invalid_request');
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Exception $e) {
            $this->logger->error('Complete validation error', [
                'token' => substr($token, 0, 8) . '...',
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->responseFormatter->formatError('complete_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.validation.complete_failed');
        }
    }
}

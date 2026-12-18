<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Auth;

use App\Controller\Trait\RequestValidatorTrait;
use App\Entity\User;
use App\Exception\RequestValidationException;
use App\Security\JWTService;
use App\Security\AuthThrottleService;
use App\Service\Auth\LoginService;
use App\Service\Auth\PasswordResetService;
use App\Service\Auth\RegistrationService;
use App\Service\Auth\UserDataService;
use App\Service\Auth\UserContextService;
use App\Service\Auth\UserValidationService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\Push\DeviceService;
use App\Service\JSON\JsonSchemaValidationService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use App\Exception\ServiceException;

/**
 * API V1 Auth Controller
 * 
 * Handles authentication-related endpoints for API v1
 */
class AuthController extends AbstractController
{
    use RequestValidatorTrait;

    /**
     * Constructor
     */
    public function __construct(
        private readonly LoginService $loginService,
        private readonly JWTService $jwtService,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly UserDataService $userDataService,
        private readonly LoggerInterface $logger,
        private readonly UserValidationService $userValidationService,
        private readonly RegistrationService $registrationService,
        private readonly PasswordResetService $passwordResetService,
        private readonly AuthThrottleService $authThrottle,
        private readonly ClockInterface $clock,
        private readonly UserContextService $userContextService,
        private readonly DeviceService $devices,
    ) {
    }

    /**
     * 429 when the window of an account, of an email asking for recovery, or
     * of the visitor address is full, with the remaining wait in
     * `data.retry_after` + `Retry-After`.
     */
    private function tooManyAttempts(RateLimit $limit, string $messageKey = 'server.auth.too_many_attempts'): JsonResponse
    {
        $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());
        $response = $this->responseFormatter->formatError(
            substr($messageKey, strrpos($messageKey, '.') + 1),
            Response::HTTP_TOO_MANY_REQUESTS,
            ['retry_after' => $retryAfter],
            messageKey: $messageKey,
        );
        $response->headers->set('Retry-After', (string) $retryAfter);

        return $response;
    }

    private function logDebugException(string $context, \Throwable $exception): void
    {
        // Logged at debug level: recorded in dev and dropped by the prod
        // Monolog threshold (preserving the previous "only in debug" intent)
        // without reading the APP_DEBUG superglobal. The exception object
        // carries the file/line/trace that used to be formatted by hand.
        $this->logger->debug(
            sprintf('[AuthController][%s] %s', $context, $exception->getMessage()),
            ['exception' => $exception]
        );
    }


    /**
     * Login endpoint
     * 
     * @route /auth/login
     * @method POST
     */
    public function login(Request $request): JsonResponse
    {
        try {
            // Validate request against JSON schema
            // Note: We don't catch RequestValidationException here, we let it bubble up to the ApiExceptionListener
            $data = $this->validateRequest($request, 'requests/auth/login', $this->jsonSchemaValidationService);

            $userInput = $this->asStringField($data, 'email'); // Schema ensures 'email' exists if valid
            $password = $this->asStringField($data, 'password'); // Schema ensures 'password' exists if valid

            $attempt = $this->authThrottle->login($request, $userInput);
            $blocked = $attempt->blockedBy();
            if ($blocked !== null) {
                return $this->tooManyAttempts($blocked);
            }

            $user = $this->loginService->validateUser($userInput, $password);

            if (!$user) {
                $attempt->failed();
                return $this->responseFormatter->formatError('invalid_credentials', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.invalid_credentials');
            }
            $attempt->succeeded();

            // If the user is found check if 2FA is required
            if ($user->isTwoFactorRequired()) {
                $challenge = $this->loginService->issueTwoFactorCode((int) $user->getId());
                $row = $this->loginService->twoFactorRow($challenge);
                $code = $row?->getCode();
                $emailSent = is_string($code) && $this->userValidationService->send2faEmail((int) $user->getId(), (int) $code);
                if (!$emailSent) {
                    return $this->responseFormatter->formatError('two_factor_email_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.auth.two_factor_email_failed');
                }
                return $this->responseFormatter->formatSuccess([
                    'requires_2fa' => true,
                    'challenge' => $challenge,
                ], 'responses/auth/2fa_required', Response::HTTP_OK, true);
            }

            $this->loginService->recordLogin($user);
            $token = $this->jwtService->createToken($user);
            $refreshToken = $this->jwtService->createRefreshToken($user);

            // Get user language with fallback to CMS preferences
            $userLanguageInfo = $this->userDataService->getUserLanguageInfo($user);

            return $this->responseFormatter->formatSuccess([
                'access_token' => $token,
                'refresh_token' => $refreshToken,
                'user' => [
                    'id' => $user->getPublicId(),
                    'email' => $user->getEmail(),
                    'name' => $user->getName(),
                    'language_id' => $userLanguageInfo['id'],
                    'language_locale' => $userLanguageInfo['locale']
                ]
            ], 'responses/auth/login', Response::HTTP_OK, true);
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (\InvalidArgumentException $e) {
            // Let the ApiExceptionListener handle this too
            throw $e;
        } catch (\Exception $e) {
            $this->logDebugException('login', $e);
            $this->logger->error('Login error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('login_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.auth.login_failed');
        }
    }

    /**
     * Two-factor verification endpoint
     * 
     * @route /auth/two-factor-verify
     * @method POST
     */
    public function twoFactorVerify(Request $request): JsonResponse
    {
        try {
            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/2fa_verify', $this->jsonSchemaValidationService);
            $code = $this->asStringField($data, 'code');
            $challenge = $this->asStringField($data, 'challenge');

            $row = $this->loginService->twoFactorRow($challenge);
            $userId = $row?->getUser()?->getId() ?? 0;
            $attempt = $this->authThrottle->twoFactor($request, (int) $userId);
            $blocked = $attempt->blockedBy();
            if ($blocked !== null) {
                return $this->tooManyAttempts($blocked);
            }

            $user = $this->loginService->verifyTwoFactorChallenge($challenge, $code);

            if (!$user) {
                $attempt->failed();
                throw ServiceException::keyed('two_factor_invalid', 'server.auth.invalid_verification_code', Response::HTTP_UNAUTHORIZED);
            }
            $attempt->succeeded();

            $token = $this->jwtService->createToken($user);
            $refreshToken = $this->jwtService->createRefreshToken($user);

            // Get user language with fallback to CMS preferences
            $userLanguageInfo = $this->userDataService->getUserLanguageInfo($user);

            return $this->responseFormatter->formatSuccess([
                'access_token' => $token,
                'refresh_token' => $refreshToken,
                'user' => [
                    'id' => $user->getPublicId(),
                    'email' => $user->getEmail(),
                    'name' => $user->getName(),
                    'language_id' => $userLanguageInfo['id'],
                    'language_locale' => $userLanguageInfo['locale']
                ]
            ], 'responses/auth/2fa_verify', Response::HTTP_OK, true);
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logDebugException('twoFactorVerify', $e);
            $this->logger->error('Two-factor verification error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('two_factor_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.auth.two_factor_failed');
        }
    }

    /**
     * Refresh token endpoint
     * 
     * @route /auth/refresh-token
     * @method POST
     */
    public function refreshToken(Request $request): JsonResponse
    {
        try {
            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/refresh_token', $this->jsonSchemaValidationService);

            $refreshTokenString = $this->asStringField($data, 'refresh_token'); // Schema ensures 'refresh_token' exists

            $newTokens = $this->jwtService->processRefreshToken($refreshTokenString);

            return $this->responseFormatter->formatSuccess($newTokens, 'responses/auth/refresh_token', Response::HTTP_OK, true);
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (\InvalidArgumentException $e) {
            // Let the ApiExceptionListener handle this too
            throw $e;
        } catch (AuthenticationException $e) {
            return $this->responseFormatter->formatError('invalid_refresh_token', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.invalid_refresh_token');
        } catch (\JsonException $e) {
            $this->logger->info('Refresh token request with invalid JSON', ['exception' => $e->getMessage()]);
            return $this->responseFormatter->formatError('invalid_json', Response::HTTP_BAD_REQUEST, messageKey: 'server.auth.invalid_json');
        } catch (\Exception $e) {
            $this->logDebugException('refreshToken', $e);
            $this->logger->error('Token refresh error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('refresh_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.auth.refresh_failed');
        }
    }

    /**
     * Logout endpoint
     * 
     * @route /auth/logout
     * @method POST
     */
    public function logout(Request $request): JsonResponse
    {
        try {
            // 1. Blacklist the current access token
            $accessToken = $this->jwtService->getTokenFromRequest($request);
            if (!$accessToken) {
                return $this->responseFormatter->formatError('access_token_missing', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.access_token_missing');
            }

            try {
                $this->jwtService->blacklistAccessToken($accessToken);
            } catch (AuthenticationException $e) {
                // Token might be already invalid/expired, which is fine for logout.
                // Log this if necessary, but don't fail the logout.
            }

            // 2. Invalidate the refresh token if provided in the body
            $data = [];
            if ($request->getContent()) {
                try {
                    // Validate request against JSON schema
                    $data = $this->validateRequest($request, 'requests/auth/logout', $this->jsonSchemaValidationService);
                } catch (RequestValidationException $e) {
                    // For logout, we can continue even if validation fails
                    // Just log the error and proceed with empty data
                    $this->logger->warning('Logout request validation failed', [
                        'errors' => $e->getValidationErrors()
                    ]);
                } catch (\InvalidArgumentException $e) {
                    // Invalid JSON, just log and continue with empty data
                    $this->logger->warning('Invalid JSON in logout request', [
                        'message' => $e->getMessage()
                    ]);
                }
            }
            $refreshTokenString = $data['refresh_token'] ?? null;
            $deviceToken = $data['device_token'] ?? null;
            if (is_string($deviceToken) && $deviceToken !== '') {
                $currentUser = $this->userContextService->getCurrentUser();
                if ($currentUser !== null && $currentUser->getId() !== null) {
                    $this->devices->remove($currentUser->getId(), $deviceToken);
                }
            }

            if (!$refreshTokenString) {
                return $this->responseFormatter->formatSuccess([
                    'message' => 'Access token was blacklisted. No refresh token was sent.'
                ], 'responses/auth/logout', Response::HTTP_OK, true); // loggedIn status is now handled by ApiResponseFormatter
            }

            $this->jwtService->revokeRefreshToken(is_scalar($refreshTokenString) ? (string) $refreshTokenString : '');

            $this->tokenStorage->setToken(null); // Clear the security token

            return $this->responseFormatter->formatSuccess([
                'message' => 'Successfully logged out'
            ], 'responses/auth/logout', Response::HTTP_OK, false); // loggedIn status is now handled by ApiResponseFormatter
        } catch (\JsonException $e) {
            $this->logger->info('Logout request with invalid JSON', ['exception' => $e->getMessage()]);
            return $this->responseFormatter->formatError('invalid_refresh_token_json', Response::HTTP_BAD_REQUEST, messageKey: 'server.auth.invalid_refresh_token_json');
        } catch (\Exception $e) {
            $this->logDebugException('logout', $e);
            $this->logger->error('Logout error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('logout_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.auth.logout_failed');
        }
    }

    /**
     * Register endpoint
     *
     * @route /auth/register
     * @method POST
     */
    public function register(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/auth/register', $this->jsonSchemaValidationService);

            $pageId = is_int($data['page_id']) ? $data['page_id'] : 0;
            $email  = is_string($data['email'])  ? $data['email']  : '';
            $code   = is_string($data['code'] ?? null) ? (string) $data['code'] : null;

            $this->registrationService->register(
                pageId: $pageId,
                email: $email,
                code: $code,
            );

            return $this->responseFormatter->formatSuccess(
                ['registered' => true],
                'responses/auth/register',
                Response::HTTP_CREATED,
                false,
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Exception $e) {
            $this->logDebugException('register', $e);
            $this->logger->error('Registration error', ['exception' => $e->getMessage()]);
            return $this->responseFormatter->formatError('registration_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.registration.failed');
        }
    }

    /**
     * Forgot-password endpoint — sends a recovery email.
     *
     * Always returns a generic success regardless of whether the email belongs
     * to a known account, so the endpoint cannot be used to enumerate users.
     *
     * @route /auth/forgot-password
     * @method POST
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/auth/forgot_password', $this->jsonSchemaValidationService);
            $email = $this->asStringField($data, 'email');

            // Counted whether or not an account exists, so the 429 reveals
            // nothing about which emails are registered.
            $blocked = $this->authThrottle->recoveryBlockedBy($request, $email);
            if ($blocked !== null) {
                return $this->tooManyAttempts($blocked, 'server.auth.too_many_reset_requests');
            }

            $this->passwordResetService->requestReset($email);

            return $this->responseFormatter->formatSuccess(
                ['requested' => true],
                null,
                Response::HTTP_OK,
                false,
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logDebugException('forgotPassword', $e);
            $this->logger->error('Forgot-password error', ['exception' => $e->getMessage()]);

            return $this->responseFormatter->formatError('reset_request_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.password_reset.request_failed');
        }
    }

    /**
     * Reset-password endpoint — sets a new password from a recovery token.
     *
     * @route /auth/reset-password
     * @method POST
     */
    public function resetPassword(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/auth/reset_password', $this->jsonSchemaValidationService);
            $token = $this->asStringField($data, 'token');
            $password = $this->asStringField($data, 'password');

            $reset = $this->passwordResetService->resetPassword($token, $password);

            if (!$reset) {
                return $this->responseFormatter->formatError('reset_token_invalid', Response::HTTP_BAD_REQUEST, messageKey: 'server.password_reset.invalid_link');
            }

            return $this->responseFormatter->formatSuccess(
                ['reset' => true],
                null,
                Response::HTTP_OK,
                false,
            );
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Exception $e) {
            $this->logDebugException('resetPassword', $e);
            $this->logger->error('Reset-password error', ['exception' => $e->getMessage()]);

            return $this->responseFormatter->formatError('reset_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.password_reset.failed');
        }
    }

    /**
     * Set user language endpoint
     *
     * @route /auth/set-language
     * @method POST
     */
    public function setUserLanguage(Request $request): JsonResponse
    {
        try {
            // Get the authenticated user
            $userInterface = $this->getUser();
            if (!$userInterface instanceof User) {
                return $this->responseFormatter->formatError('not_authenticated', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.not_authenticated');
            }

            $user = $userInterface;

            // Validate request against JSON schema
            $data = $this->validateRequest($request, 'requests/auth/set_language', $this->jsonSchemaValidationService);

            $languageId = $this->asIntField($data, 'language_id');

            try {
                $result = $this->userDataService->setUserLanguage($user, $languageId);

                return $this->responseFormatter->formatSuccess($result, null, Response::HTTP_OK, true);
            } catch (ServiceException $e) {
                return $this->responseFormatter->formatException($e);
            }

        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener handle this
            throw $e;
        } catch (\InvalidArgumentException $e) {
            // Let the ApiExceptionListener handle this too
            throw $e;
        } catch (\Exception $e) {
            $this->logDebugException('setUserLanguage', $e);
            $this->logger->error('Set user language error', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return $this->responseFormatter->formatError('set_language_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.auth.set_language_failed');
        }
    }
}

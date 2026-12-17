<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\Core;

use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Plugin\RateLimit\PluginRateLimitedException;
use App\Service\System\MobileClientVersionService;
use App\Service\Text\MessageText;
use App\Service\Text\RequestLanguage;
use App\Service\Text\SystemTextResolver;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Bundle\SecurityBundle\Security;
use App\Service\JSON\JsonSchemaValidationService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * API response formatter service
 *
 * Formats API responses to match the existing format.
 *
 * Response-schema validation is opt-in via the `validate_response_schema`
 * container parameter (sourced from `VALIDATE_RESPONSE_SCHEMA` env, default
 * `false`). It is expensive — keep it off in prod and turn it on locally / in
 * CI when you want to catch a controller drifting from its declared response
 * schema. See `docs/developer/05-api-patterns.md` for the rationale.
 */
class ApiResponseFormatter
{
    public function __construct(
        private readonly Security $security,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly bool $validateResponseSchema = false,
        private readonly bool $debug = false,
        private readonly ?SystemTextResolver $systemTexts = null,
        private readonly ?RequestLanguage $requestLanguage = null,
    ) {}

    /**
     * Format a success response
     * 
     * @param mixed $data The response data
     * @param int $status The HTTP status code
     * @param bool $isLoggedIn Whether the user is logged in
     * @param string|null $responseSchemaName Optional name of the JSON schema to validate the response against (e.g., 'responses/auth_login_success')
     * @param bool $skipNormalization Skip Symfony serializer normalization (preserves stdClass empty maps for JSON objects)
     * @return JsonResponse The formatted response
     */
    public function formatSuccess($data = null, ?string $responseSchemaName = null, int $status = Response::HTTP_OK, bool $isLoggedIn = false, bool $skipNormalization = false): JsonResponse
    {
        $isLoggedIn = $isLoggedIn || $this->security->getUser() !== null;

        $data = $this->resolveMessageTexts($data);
        // Normalize any Doctrine entities in the data using Symfony Serializer
        $normalizedData = $skipNormalization ? $data : Utils::normalizeWithSymfonySerializer($data);
        
        $responseData = [
            'status' => $status,
            'message' => Response::$statusTexts[$status] ?? 'OK',
            'error' => null,
            'logged_in' => $isLoggedIn,
            'meta' => [
                'version' => 'v1', // Consider making this configurable
                'timestamp' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            ],
            'data' => $normalizedData,
            // validation field is not included in success responses
        ];

        // Opt-in via VALIDATE_RESPONSE_SCHEMA env (off in prod, on in CI/local debugging).
        if ($this->validateResponseSchema && $responseSchemaName !== null) {
            try {
                // Deep convert arrays to objects for proper JSON Schema validation
                // The response envelope is always an associative array, so the result is a stdClass.
                /** @var object $responseDataForValidation */
                $responseDataForValidation = $this->arrayToObject($responseData);

                // Validate the entire responseData object
                $validationErrors = $this->jsonSchemaValidationService->validate($responseDataForValidation, $responseSchemaName);

                if (!empty($validationErrors)) {
                    $this->logger->error('API Response Schema Validation Failed.', [
                        'schema' => $responseSchemaName,
                        'errors' => $validationErrors,
                        // 'data' => $responseData, // Be cautious with logging sensitive data
                    ]);

                    // Add debug info directly to the responseData for non-prod environments
                    $responseData['_debug'] = ['validation_errors' => $validationErrors];
                }
            } catch (\Exception $e) {
                $this->logger->error('Error during response schema validation.', [
                    'schema' => $responseSchemaName,
                    'exception' => $e->getMessage(),
                ]);
                $responseData['_debug'] = ['validation_exception' => $e->getMessage()];
            }
        }

        return new JsonResponse($responseData, $status);
    }
    
    /**
     * Format an error response
     * 
     * `error` is the code; `message` is the text of `$messageKey` in the caller's language
     * ({@see RequestLanguage::languageId()}), else `$message`, else the HTTP reason phrase; `meta.message_key` is the key
     * (null when none). Every {@see MessageText} inside `$data` is replaced by its text.
     *
     * @param string $error The error code
     * @param int $status The HTTP status code
     * @param mixed $data Additional error data
     * @param array<array-key, mixed>|null $validationErrors Optional validation errors
     * @param array<string, mixed> $meta Extra members of `meta` next to `version` and `timestamp` (those two cannot be replaced), for example `retry_after` of a 429
     * @param array<string, mixed> $messageParams a value may itself be a {@see MessageText}
     * @return JsonResponse The formatted response
     *
     * @throws \InvalidArgumentException when `$error` is not a code ({@see ServiceException::CODE_PATTERN})
     */
    public function formatError(string $error, int $status = Response::HTTP_BAD_REQUEST, $data = null, ?array $validationErrors = null, array $meta = [], ?string $message = null, ?string $messageKey = null, array $messageParams = []): JsonResponse
    {
        ServiceException::assertCode($error);
        $isLoggedIn = $this->security->getUser() !== null;
        $text = $messageKey !== null ? $this->resolveMessageText(new MessageText($messageKey, $messageParams)) : $message;

        if (is_array($data) && isset($data['path']) && is_string($data['path']) && !array_key_exists('path', $meta)) {
            $meta['path'] = $data['path'];
        }

        $responseData = [
            'status' => $status,
            'message' => $text ?? Response::$statusTexts[$status] ?? 'Unknown status',
            'error' => $error,
            'logged_in' => $isLoggedIn,
            'meta' => [
                'version' => 'v1',
                'timestamp' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            ] + $meta + ['message_key' => $messageKey],
            'data' => $this->resolveMessageTexts($data),
        ];
        
        // Add validation errors if provided
        if ($validationErrors !== null) {
            $responseData['validation'] = $validationErrors;
        }
        
        // Same opt-in toggle as the success path (error responses are envelope-validated
        // only when VALIDATE_RESPONSE_SCHEMA is enabled). Avoids paying the cost on prod.
        if ($this->validateResponseSchema) {
            try {
                // Deep convert arrays to objects for proper JSON Schema validation
                // The response envelope is always an associative array, so the result is a stdClass.
                /** @var object $responseDataForValidation */
                $responseDataForValidation = $this->arrayToObject($responseData);
                
                // Determine which schema to use based on status code
                $schemaName = 'responses/common/_error_response_envelope';
                
                // Use specific error schemas for common status codes
                if ($status === Response::HTTP_NOT_FOUND) {
                    $schemaName = 'responses/errors/not_found_error';
                } elseif ($status === Response::HTTP_BAD_REQUEST) {
                    $schemaName = 'responses/errors/bad_request_error';
                } elseif ($status === Response::HTTP_UNAUTHORIZED) {
                    $schemaName = 'responses/errors/unauthorized_error';
                } elseif ($status === Response::HTTP_FORBIDDEN) {
                    $schemaName = 'responses/errors/forbidden_error';
                } elseif ($status === Response::HTTP_UPGRADE_REQUIRED && $error === MobileClientVersionService::ERROR_UPDATE_REQUIRED) {
                    $schemaName = 'responses/frontend/client_version';
                } elseif ($status === Response::HTTP_INTERNAL_SERVER_ERROR) {
                    $schemaName = 'responses/errors/internal_server_error';
                }
                
                // Validate against the appropriate error response schema
                $validationErrors = $this->jsonSchemaValidationService->validate(
                    $responseDataForValidation, 
                    $schemaName
                );

                if (!empty($validationErrors)) {
                    $this->logger->error('API Error Response Schema Validation Failed.', [
                        'schema' => $schemaName,
                        'errors' => $validationErrors,
                    ]);

                    // Add debug info directly to the responseData for non-prod environments
                    $responseData['_debug'] = ['validation_errors' => $validationErrors];
                }
            } catch (\Exception $e) {
                $this->logger->error('Error during error response schema validation.', [
                    'exception' => $e->getMessage(),
                ]);
                $responseData['_debug'] = ['validation_exception' => $e->getMessage()];
            }
        }
        
        return new JsonResponse($responseData, $status);
    }
    
    /**
     * Format a service exception response
     * 
     * @param ServiceException $exception The exception
     * @return JsonResponse The formatted response
     */
    public function formatException(ServiceException $exception): JsonResponse
    {
        if ($exception instanceof PluginRateLimitedException) {
            return $this->formatRateLimited($exception);
        }

        // The logged_in status will be determined by formatError using $this->security->getUser()
        return $this->formatError(
            $exception->getMessage(),
            $exception->getCode(),
            $exception->getData(),
            message: $exception->getText(),
            messageKey: $exception->getMessageKey(),
            messageParams: $exception->getMessageParams(),
        );
    }

    /**
     * The answer to a spent plugin rate limit (contract C15): `429`, the error
     * `rate_limited`, and the seconds to wait in `meta.retry_after` and in the
     * `Retry-After` header.
     */
    public function formatRateLimited(PluginRateLimitedException $exception): JsonResponse
    {
        $retryAfter = $exception->getRetryAfterSeconds();
        $response = $this->formatError(
            $exception->getMessage(),
            Response::HTTP_TOO_MANY_REQUESTS,
            null,
            null,
            ['retry_after' => $retryAfter],
        );
        $response->headers->set('Retry-After', (string) $retryAfter);

        return $response;
    }

    public const GENERIC_UNEXPECTED_ERROR = 'Something went wrong, please try again.';

    /** The `error` of an unexpected failure; its `message` is {@see self::GENERIC_UNEXPECTED_ERROR}. */
    public const ERROR_INTERNAL = 'internal_error';

    /** The `error` of a request that fails its JSON schema; its `message` is {@see self::REQUEST_INVALID_TEXT}. */
    public const ERROR_REQUEST_INVALID = 'request_invalid';

    public const REQUEST_INVALID_TEXT = 'Request validation failed';

    /** The `error` of an `\InvalidArgumentException`; its `message` is the exception message. */
    public const ERROR_INVALID_ARGUMENT = 'invalid_argument';

    /**
     * Format any throwable into the standard error envelope.
     *
     * Centralises the error-handling concerns that used to be copy-pasted
     * across controller catch blocks:
     *   - keeps the intended status + message for domain {@see ServiceException}s
     *     and deliberate 4xx {@see \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface}s;
     *   - unexpected failures answer a generic 500 (F13) and are logged with the route.
     */
    public function formatThrowable(\Throwable $exception, ?string $routeName = null): JsonResponse
    {
        if ($exception instanceof PluginRateLimitedException) {
            return $this->formatRateLimited($exception);
        }

        if ($exception instanceof ServiceException) {
            $code = $exception->getCode();
            $status = ($code >= 100 && $code <= 599)
                ? $code
                : Response::HTTP_INTERNAL_SERVER_ERROR;

            return $this->formatError(
                $exception->getMessage(),
                $status,
                $exception->getData(),
                message: $exception->getText(),
                messageKey: $exception->getMessageKey(),
                messageParams: $exception->getMessageParams(),
            );
        }

        if ($exception instanceof RequestValidationException) {
            return $this->formatError(
                self::ERROR_REQUEST_INVALID,
                Response::HTTP_BAD_REQUEST,
                null,
                [
                    'schema' => $exception->getSchemaName(),
                    'errors' => $exception->getValidationErrors(),
                ],
                message: self::REQUEST_INVALID_TEXT,
            );
        }

        if ($exception instanceof \InvalidArgumentException) {
            return $this->formatError(
                self::ERROR_INVALID_ARGUMENT,
                Response::HTTP_BAD_REQUEST,
                message: $exception->getMessage() ?: null,
            );
        }

        if ($exception instanceof RequestExceptionInterface) {
            return $this->formatError(self::ERROR_REQUEST_INVALID, Response::HTTP_BAD_REQUEST, message: self::REQUEST_INVALID_TEXT);
        }

        if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            $status = $exception->getStatusCode();
            if ($status < Response::HTTP_INTERNAL_SERVER_ERROR) {
                return $this->formatError(
                    self::httpErrorCode($status),
                    $status,
                    message: $exception->getMessage() ?: null,
                );
            }
        }

        return $this->formatUnexpectedError($exception, $routeName);
    }

    /**
     * The `error` code of an HTTP status that carries no code of its own (an `HttpExceptionInterface`).
     */
    public static function httpErrorCode(int $status): string
    {
        return match ($status) {
            Response::HTTP_BAD_REQUEST => 'bad_request',
            Response::HTTP_UNAUTHORIZED => 'unauthorized',
            Response::HTTP_FORBIDDEN => 'forbidden',
            Response::HTTP_NOT_FOUND => 'not_found',
            Response::HTTP_METHOD_NOT_ALLOWED => 'method_not_allowed',
            Response::HTTP_CONFLICT => 'conflict',
            Response::HTTP_UNPROCESSABLE_ENTITY => 'unprocessable',
            Response::HTTP_TOO_MANY_REQUESTS => 'too_many_requests',
            default => 'http_' . $status,
        };
    }

    /**
     * Unexpected failure: always a generic 500, never the exception text (F13).
     */
    public function formatUnexpectedError(\Throwable $exception, ?string $routeName = null): JsonResponse
    {
        $this->logger->error('Unhandled API exception', [
            'exception' => $exception,
            'class' => $exception::class,
            'route' => $routeName,
        ]);

        return $this->formatError(self::ERROR_INTERNAL, Response::HTTP_INTERNAL_SERVER_ERROR, message: self::GENERIC_UNEXPECTED_ERROR);
    }
    
    /**
     * Replaces every {@see MessageText} inside the data (arrays walked recursively) by its text in the caller's
     * language.
     */
    private function resolveMessageTexts(mixed $data, ?int $languageId = null): mixed
    {
        if ($data instanceof MessageText) {
            return $this->resolveMessageText($data, $languageId);
        }
        if (!is_array($data)) {
            return $data;
        }
        foreach ($data as $key => $value) {
            if ($value instanceof MessageText || is_array($value)) {
                $languageId ??= $this->languageId();
                $data[$key] = $this->resolveMessageTexts($value, $languageId);
            }
        }

        return $data;
    }

    /**
     * The text of a system text; a parameter that is itself a system text is resolved first. A key the catalogue
     * does not know is a programming error: it is logged and the key itself is the text (never a 500).
     */
    private function resolveMessageText(MessageText $text, ?int $languageId = null): string
    {
        if ($this->systemTexts === null) {
            return $text->key;
        }
        $languageId ??= $this->languageId();
        $params = [];
        foreach ($text->params as $name => $value) {
            $params[(string) $name] = match (true) {
                $value instanceof MessageText => $this->resolveMessageText($value, $languageId),
                is_int($value), is_float($value), is_string($value) => $value,
                is_scalar($value) => (string) $value,
                default => '',
            };
        }

        try {
            return $this->systemTexts->resolve($text->key, $languageId, $params);
        } catch (\Throwable $e) {
            $this->logger->error('A message key could not be resolved.', ['key' => $text->key, 'exception' => $e->getMessage()]);

            return $text->key;
        }
    }

    private function languageId(): int
    {
        try {
            return $this->requestLanguage?->languageId() ?? 0;
        } catch (\Throwable $e) {
            $this->logger->error('The request language could not be read.', ['exception' => $e->getMessage()]);

            return 0;
        }
    }

    /**
     * Recursively converts arrays to objects for JSON Schema validation
     * 
     * This is necessary because PHP's json_encode treats associative arrays as JSON objects,
     * but the JsonSchema validator expects actual objects for validation against object schemas.
     * 
     * @param mixed $data The data to convert
     * @return mixed The converted data
     */
    private function arrayToObject($data)
    {
        // If it's an array, convert it
        if (is_array($data)) {
            // Check if it's an associative array (has string keys)
            $isAssoc = false;
            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $isAssoc = true;
                    break;
                }
            }
            
            // If associative, convert to object
            if ($isAssoc) {
                $obj = new \stdClass();
                foreach ($data as $key => $value) {
                    $obj->$key = $this->arrayToObject($value);
                }
                return $obj;
            } else {
                // If sequential, keep as array but convert each element
                return array_map([$this, 'arrayToObject'], $data);
            }
        }
        
        // If it's already an object, recursively convert its properties
        if (is_object($data)) {
            foreach (get_object_vars($data) as $key => $value) {
                $data->$key = $this->arrayToObject($value);
            }
        }
        
        // Otherwise, return as is
        return $data;
    }
    
   
}

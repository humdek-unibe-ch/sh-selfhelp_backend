<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\EventListener;

use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Plugin\RateLimit\PluginRateLimitedException;
use App\Service\Core\ApiResponseFormatter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Catches all exceptions for API routes and returns JSON responses using the standard API response envelope.
 */
class ApiExceptionListener
{
    public function __construct(
        private readonly ApiResponseFormatter $apiResponseFormatter,
        private readonly KernelInterface $kernel
    ) {}
    
    #[AsEventListener]
    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        // Check if it's an API route (adjust as needed)
        if (strpos($request->getPathInfo(), '/cms-api/') !== 0) {
            return;
        }

        $exception = $event->getThrowable();
        
        // Handle specific exception types
        if ($exception instanceof RequestValidationException) {
            // Create a detailed validation error response
            $validationData = [
                'schema' => $exception->getSchemaName(),
                'errors' => $exception->getValidationErrors(),
                'missing_fields' => $this->extractMissingFields($exception->getValidationErrors())
            ];
            
            // In non-production environments, include the request data for debugging
            if ($this->kernel->getEnvironment() !== 'prod') {
                $validationData['request_data'] = ApiRequestLoggerService::maskSecrets($exception->getRequestData());
            }
            
            $response = $this->apiResponseFormatter->formatError(
                ApiResponseFormatter::ERROR_REQUEST_INVALID,
                Response::HTTP_BAD_REQUEST,
                null, // No data field needed for validation errors
                $validationData, // Pass validation errors to the dedicated field
                message: ApiResponseFormatter::REQUEST_INVALID_TEXT,
            );
            $event->setResponse($response);
            return;
        }
        
        // Handle InvalidArgumentException (often used for JSON parsing errors)
        if ($exception instanceof \InvalidArgumentException) {
            $response = $this->apiResponseFormatter->formatError(
                ApiResponseFormatter::ERROR_INVALID_ARGUMENT,
                Response::HTTP_BAD_REQUEST,
                message: $exception->getMessage() ?: null,
            );
            $event->setResponse($response);
            return;
        }

        // A spent plugin rate limit (C15): 429 `rate_limited` with `meta.retry_after` and
        // the `Retry-After` header. Before the generic service exceptions it extends.
        if ($exception instanceof PluginRateLimitedException) {
            $event->setResponse($this->apiResponseFormatter->formatRateLimited($exception));
            return;
        }

        // Service-layer exceptions carry their intended HTTP status in the code.
        // Without this, an uncaught ServiceException (e.g. a controller action
        // that does not wrap the service call in try/catch) would be reported
        // as 500 even though the service signalled a 404/403/409/422.
        if ($exception instanceof ServiceException) {
            $code = $exception->getCode();
            $statusCode = ($code >= 100 && $code <= 599)
                ? $code
                : Response::HTTP_INTERNAL_SERVER_ERROR;
            // Keep the domain payload (`reason`, field errors, …) that
            // formatException would carry when a controller catches the same exception.
            $response = $this->apiResponseFormatter->formatError(
                $exception->getMessage(),
                $statusCode,
                $exception->getData(),
                message: $exception->getText(),
                messageKey: $exception->getMessageKey(),
                messageParams: $exception->getMessageParams(),
            );
            $event->setResponse($response);
            return;
        }

        // Default exception handling: an HTTP exception answers the code of its status, anything else is an
        // unexpected `internal_error`.
        if ($exception instanceof HttpExceptionInterface) {
            $statusCode = $exception->getStatusCode();
            $error = ApiResponseFormatter::httpErrorCode($statusCode);
        } else {
            $statusCode = Response::HTTP_INTERNAL_SERVER_ERROR;
            $error = ApiResponseFormatter::ERROR_INTERNAL;
        }
        $message = $exception->getMessage() ?: null;

        // Do not leak internal exception messages for server errors outside of
        // debug. Client (4xx) messages describe the request and are preserved;
        // the framework's error logger has already recorded the bubbled
        // exception, so no extra logging is needed here.
        if ($statusCode >= Response::HTTP_INTERNAL_SERVER_ERROR && !$this->kernel->isDebug()) {
            $message = ApiResponseFormatter::GENERIC_UNEXPECTED_ERROR;
        }

        // Use the ApiResponseFormatter for consistent error responses
        $response = $this->apiResponseFormatter->formatError($error, $statusCode, message: $message);
        $event->setResponse($response);
    }
    
    /**
     * Extract missing fields from validation errors
     *
     * @param list<string> $validationErrors The validation errors
     * @return list<string> The missing fields
     */
    private function extractMissingFields(array $validationErrors): array
    {
        $missingFields = [];
        
        foreach ($validationErrors as $error) {
            // Check for required property errors
            if (strpos($error, 'required property') !== false) {
                // Extract the property name from the error message
                // Example error: "The property field1 is required"
                preg_match('/property ([\w.]+)/', $error, $matches);
                if (isset($matches[1])) {
                    $missingFields[] = $matches[1];
                }
            }
        }
        
        return $missingFields;
    }
}

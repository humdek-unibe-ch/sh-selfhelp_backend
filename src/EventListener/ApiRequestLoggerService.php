<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\EventListener;

use App\Entity\ApiRequestLog;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * ApiRequestLoggerService
 * 
 * Service for logging API requests and responses
 */
class ApiRequestLoggerService
{
    /** Route parameters whose value is replaced in the stored path (F697). */
    public const SECRET_ROUTE_PARAMETERS = ['token'];

    /** Route names whose body is stored as `{"omitted":true}` (D323). P7 adds its route.
     *
     * @var list<string>
     */
    public const BODY_NOT_LOGGED_ROUTES = ['activity_events_ingest', 'activity_events_ingest_v1'];

    /**
     * @var EntityManagerInterface
     */
    private $entityManager;

    /**
     * @var TokenStorageInterface
     */
    private $tokenStorage;

    /**
     * @var array<string, array{hr: int, at: \DateTimeImmutable}> Request start times indexed by request hash
     */
    private $requestStartTimes = [];

    /**
     * Constructor
     * 
     * @param EntityManagerInterface $entityManager
     * @param TokenStorageInterface $tokenStorage
     */
    public function __construct(
        EntityManagerInterface $entityManager,
        TokenStorageInterface $tokenStorage,
        private readonly ClockInterface $clock,
    ) {
        $this->entityManager = $entityManager;
        $this->tokenStorage = $tokenStorage;
    }

    /**
     * Start timing an API request
     * 
     * @param Request $request HTTP request
     * @return string Request hash for identifying this request later
     */
    public function startRequest(Request $request): string
    {
        // Generate a unique hash for this request
        $requestHash = spl_object_hash($request);
        
        $this->requestStartTimes[$requestHash] = [
            'hr' => (int) hrtime(true),
            'at' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')),
        ];
        
        return $requestHash;
    }

    /**
     * Log an API request and response
     * 
     * @param Request $request HTTP request
     * @param Response $response HTTP response
     * @param string $requestHash Request hash from startRequest()
     * @param string|null $errorMessage Optional error message if request failed
     * @return ApiRequestLog The created log entity
     */
    public function logRequest(
        Request $request, 
        Response $response, 
        string $requestHash,
        ?string $errorMessage = null
    ): ApiRequestLog {
        $endHr = (int) hrtime(true);
        $endAt = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
        $start = $this->requestStartTimes[$requestHash] ?? ['hr' => $endHr, 'at' => $endAt];
        $duration = (int) round(($endHr - $start['hr']) / 1_000_000);
        
        unset($this->requestStartTimes[$requestHash]);
        
        // Get authenticated user ID if available
        $userId = null;
        $token = $this->tokenStorage->getToken();
        if ($token !== null) {
            $user = $token->getUser();
            if ($user instanceof UserInterface && method_exists($user, 'getId')) {
                $id = $user->getId();
                $userId = is_numeric($id) ? (int) $id : null;
            }
        }
        
        $requestDateTime = $start['at'];
        $responseDateTime = $endAt;

        // Prepare request parameters (safely handling file uploads)
        $routeName = $request->attributes->get('_route');
        $requestParams = is_string($routeName) && $this->routeOmitsBody($routeName)
            ? ['omitted' => true]
            : $this->sanitizeRequestParams($request);

        // Prepare response data (truncate if too large)
        $responseContent = $response->getContent();
        if ($responseContent === false) {
            $responseContent = '';
        }
        // Login/refresh responses carry tokens: never store them.
        $decoded = json_decode($responseContent, true);
        if (is_array($decoded)) {
            $responseContent = (string) json_encode(self::maskSecrets($decoded));
        }
        // A file download (zip, xlsx, an image) is not text: store what it was, not its bytes. A utf8mb4 column in a
        // strict MySQL refuses invalid UTF-8, and the failed write turned every binary export into a 500 (F432).
        if (!mb_check_encoding($responseContent, 'UTF-8')) {
            $responseContent = sprintf(
                '[binary %s, %d bytes]',
                (string) ($response->headers->get('Content-Type') ?? 'application/octet-stream'),
                strlen($responseContent)
            );
        }
        if (strlen($responseContent) > 10000) {
            // Cut on a character boundary, so the stored text stays valid UTF-8.
            $responseContent = mb_strcut($responseContent, 0, 10000, 'UTF-8') . '... [truncated]';
        }

        $requestParamsJson = json_encode($requestParams);
        $requestHeadersJson = json_encode($this->getHeadersArray($request));

        // Create log entity
        $log = new ApiRequestLog(\DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC')));
        $log->setRouteName(is_string($routeName) ? $routeName : null)
            ->setPath(self::redactPath($request->getPathInfo(), $request->attributes->get('_route_params', [])))
            ->setMethod($request->getMethod())
            ->setStatusCode($response->getStatusCode())
            ->setUserId($userId)
            ->setIpAddress($request->getClientIp())
            ->setRequestTime($requestDateTime)
            ->setResponseTime($responseDateTime)
            ->setDurationMs($duration)
            ->setRequestParams($requestParamsJson === false ? null : $requestParamsJson)
            ->setRequestHeaders($requestHeadersJson === false ? null : $requestHeadersJson)
            ->setResponseData($responseContent)
            ->setErrorMessage($errorMessage);
        
        // Persist the log
        $this->entityManager->persist($log);
        $this->entityManager->flush();
        
        return $log;
    }
    
    /**
     * Get request headers as array
     * 
     * @param Request $request
     * @return array<string, mixed>
     */
    private function getHeadersArray(Request $request): array
    {
        $headers = [];
        foreach ($request->headers->all() as $key => $value) {
            // Filter out sensitive headers
            if (!in_array(strtolower($key), ['authorization', 'cookie', 'x-api-key'])) {
                $headers[$key] = $value;
            }
        }
        // Other secrets (a plugin's guest key or claim token) by the same name rule as the parameters.
        return self::maskSecrets($headers);
    }
    
    /**
     * Sanitize request parameters, handling files and sensitive data
     * 
     * @param Request $request
     * @return array<string, mixed>
     */
    private function sanitizeRequestParams(Request $request): array
    {
        $params = [];
        
        // Get query parameters
        if ($request->query->count() > 0) {
            $params['query'] = $this->sanitizeData($request->query->all());
        }
        
        // Get request body parameters
        if ($request->request->count() > 0) {
            $params['request'] = $this->sanitizeData($request->request->all());
        }
        
        // Handle JSON content
        $content = $request->getContent();
        if (!empty($content) && $this->isJsonContent($request)) {
            try {
                $jsonParams = json_decode($content, true);
                if (is_array($jsonParams)) {
                    $params['json'] = $this->sanitizeData($jsonParams);
                }
            } catch (\Exception $e) {
                // Ignore JSON parsing errors
            }
        }
        
        // Handle file uploads (just log file info, not content)
        if ($request->files->count() > 0) {
            $params['files'] = [];
            foreach ($request->files->all() as $key => $file) {
                if (is_array($file)) {
                    $params['files'][$key] = '[multiple files]';
                } elseif ($file instanceof UploadedFile) {
                    $params['files'][$key] = [
                        'name' => $file->getClientOriginalName(),
                    ];
                }
            }
        }
        
        return $params;
    }
    
    /**
     * Check if the request content type is JSON
     * 
     * @param Request $request
     * @return bool
     */
    private function isJsonContent(Request $request): bool
    {
        $contentType = $request->headers->get('Content-Type', '');
        return strpos($contentType, 'json') !== false;
    }
    
    /**
     * Sanitize data, masking sensitive fields
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function sanitizeData(array $data): array
    {
        return self::maskSecrets($data);
    }

    /**
     * Mask secret values at any depth: keys containing password/token/secret
     * (refresh_token, new_password, ...), credential keys (api, guest, access,
     * private or session key, in any spelling: guest_key, X-Guest-Key,
     * guestKey) plus the exact key/card names.
     *
     * @template TKey of array-key
     * @param array<TKey, mixed> $data
     * @return array<TKey, mixed>
     */
    public static function maskSecrets(array $data): array
    {
        $exactFields = ['key', 'apikey', 'api_key', 'credit_card', 'creditcard', 'card_number', 'cardnumber', 'service_account'];

        foreach ($data as $key => $value) {
            $name = strtolower((string) $key);
            if (is_string($key) && (preg_match('/password|token|secret|(?:api|guest|access|private|session)[-_]?key$/', $name) === 1 || in_array($name, $exactFields, true))) {
                $data[$key] = '********';
            } elseif (is_array($value)) {
                $data[$key] = self::maskSecrets($value);
            }
        }

        return $data;
    }

    /**
     * @param mixed $routeParams
     */
    private static function redactPath(string $path, mixed $routeParams): string
    {
        if (!is_array($routeParams)) {
            return $path;
        }
        foreach (self::SECRET_ROUTE_PARAMETERS as $name) {
            $value = $routeParams[$name] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $segments = explode('/', $path);
            foreach ($segments as $i => $segment) {
                if ($segment === $value) {
                    $segments[$i] = '********';
                }
            }
            $path = implode('/', $segments);
        }

        return $path;
    }

    private function routeOmitsBody(string $routeName): bool
    {
        return in_array($routeName, $this->omittedBodyRoutes(), true);
    }

    /**
     * {@see BODY_NOT_LOGGED_ROUTES} names `activity_events_ingest` (D323).
     *
     * @return list<string>
     */
    private function omittedBodyRoutes(): array
    {
        return self::BODY_NOT_LOGGED_ROUTES;
    }
}

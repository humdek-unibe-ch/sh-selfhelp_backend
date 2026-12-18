<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What a service may know about the HTTP request it runs in, as plain values (rule 1.4b, concept "Request context").
 *
 * A service never takes a `Request` or a `RequestStack`: it asks this class, which reads the current request
 * through the `RequestStack` and answers with strings and arrays. It holds no business rule and calls no
 * service. Outside a request (a command, a queue worker, a test without a pushed request) every method says
 * "none": `null`, or `false` for {@see hasRequest()}.
 *
 * It is an infrastructure class of the Deptrac layer `Infrastructure`, the one place where the request is read
 * for the services. It has no state of its own (the stack is read on every call), so it needs no reset.
 */
final class RequestContext
{
    /** The request attribute under which the token authenticator keeps the decoded JWT payload. */
    public const TOKEN_PAYLOAD_ATTRIBUTE = '_jwt_payload';

    /**
     * The request attribute under which the token authenticator keeps the integer id of the
     * administrator behind an impersonation token (resolved once from `act.sub`).
     */
    public const IMPERSONATOR_ID_ATTRIBUTE = '_impersonator_user_id';

    /** The header the clients send to say what they are: `web`, `mobile` or `mobile_and_web`. */
    public const CLIENT_TYPE_HEADER = 'X-Client-Type';

    /** The header the clients send with the app or site version that reported an activity event. */
    public const CLIENT_VERSION_HEADER = 'X-Client-Version';

    /** The header the web client sends with the host the visitor came from. */
    public const REFERRER_HOST_HEADER = 'X-Referrer-Host';

    public function __construct(private readonly RequestStack $requests)
    {
    }

    /** Whether the code runs for a web request (any request on the stack). */
    public function hasRequest(): bool
    {
        return $this->requests->getMainRequest() !== null;
    }

    /**
     * The decoded JWT payload the token authenticator stashed on the request, or null for a request without a
     * (valid) token and for no request at all.
     *
     * @return array<array-key, mixed>|null
     */
    public function tokenPayload(): ?array
    {
        $payload = $this->current()?->attributes->get(self::TOKEN_PAYLOAD_ATTRIBUTE);

        return is_array($payload) ? $payload : null;
    }

    /**
     * The integer id of the administrator behind an impersonation token, or null when the
     * request is not impersonating / has no request. The authenticator resolved it from
     * `act.sub` once.
     */
    public function impersonatorUserId(): ?int
    {
        $value = $this->current()?->attributes->get(self::IMPERSONATOR_ID_ATTRIBUTE);

        return is_int($value) && $value > 0 ? $value : null;
    }

    /** The HTTP method (`GET`, `POST`, ...). */
    public function method(): ?string
    {
        return $this->current()?->getMethod();
    }

    /**
     * The request path: base URL plus path info, never the query string (it may carry a secret, a guest key or
     * a claim token).
     */
    public function path(): ?string
    {
        $request = $this->current();

        return $request === null ? null : $request->getBaseUrl() . $request->getPathInfo();
    }

    /** The path info alone, the part the router matches. */
    public function pathInfo(): ?string
    {
        return $this->current()?->getPathInfo();
    }

    /** The host the request was sent to. */
    public function host(): ?string
    {
        return $this->current()?->getHost();
    }

    /** The raw request body. */
    public function body(): ?string
    {
        return $this->current()?->getContent();
    }

    /**
     * The address of the client as Symfony resolves it: the peer address, or the address a trusted proxy (the
     * `trusted_proxies` setting) passed in `X-Forwarded-For`. A forwarding header of a peer that is not a trusted
     * proxy is ignored. The stricter "is this really a visitor's address" rule of the login throttle stays in
     * {@see \App\Security\AuthThrottleService::visitorAddress()}.
     */
    public function clientAddress(): ?string
    {
        return $this->current()?->getClientIp();
    }

    /** The `User-Agent` header. */
    public function userAgent(): ?string
    {
        return $this->header('User-Agent');
    }

    /** The `X-Client-Type` header as sent. */
    public function clientType(): ?string
    {
        return $this->header(self::CLIENT_TYPE_HEADER);
    }

    /** The `X-Client-Version` header as sent. */
    public function clientVersion(): ?string
    {
        $value = $this->header(self::CLIENT_VERSION_HEADER);
        if ($value === null || $value === '') {
            return null;
        }

        return $value;
    }

    /**
     * The language the caller asked for: the `language_id` query parameter as a positive whole number, else null
     * (no request, no parameter, or not a positive whole number).
     */
    public function requestedLanguageId(): ?int
    {
        $value = $this->current()?->query->all()['language_id'] ?? null;
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return ($id !== false && $id > 0) ? $id : null;
    }

    /** The `X-Referrer-Host` header as sent. */
    public function referrerHost(): ?string
    {
        return $this->header(self::REFERRER_HOST_HEADER);
    }

    private function header(string $name): ?string
    {
        return $this->current()?->headers->get($name);
    }

    private function current(): ?Request
    {
        return $this->requests->getCurrentRequest();
    }
}

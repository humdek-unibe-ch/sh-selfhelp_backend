<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Security;

use App\Entity\User;
use App\Http\RequestContext;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\PublicId;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

class JWTTokenAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly JWTService $jwtService,
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheService $cache
    ) {
    }

    public function supports(Request $request): ?bool
    {
        $pathInfo = $request->getPathInfo();
        $isApiRoute = str_starts_with($pathInfo, '/cms-api/v1/');

        if (!$isApiRoute) {
            return false;
        }

        // Check for Authorization header in multiple ways (for Apache compatibility).
        // ServerBag::get() returns mixed, so narrow to string before str_starts_with().
        $httpAuth = $request->server->get('HTTP_AUTHORIZATION', '');
        $redirectAuth = $request->server->get('REDIRECT_HTTP_AUTHORIZATION', '');
        $hasAuth = $request->headers->has('Authorization') && str_starts_with($request->headers->get('Authorization', ''), 'Bearer ');
        $hasHttpAuth = is_string($httpAuth) && str_starts_with($httpAuth, 'Bearer ');
        $hasRedirectAuth = is_string($redirectAuth) && str_starts_with($redirectAuth, 'Bearer ');

        $hasToken = $hasAuth || $hasHttpAuth || $hasRedirectAuth;

        return $hasToken;
    }

    public function authenticate(Request $request): Passport
    {
        $token = $this->jwtService->getTokenFromRequest($request);

        if (null === $token) {
            throw new CustomUserMessageAuthenticationException('No API token provided');
        }

        try {
            $payload = $this->jwtService->verifyAndDecodeAccessToken($token, true); // Ensure blacklist is checked
        } catch (AuthenticationException $e) {
            throw new CustomUserMessageAuthenticationException('Invalid API Token: ' . $e->getMessage());
        }

        // Stash the decoded payload + raw token on the request so downstream
        // listeners (e.g. ApiSecurityListener for the impersonation audit
        // log) can read claims without re-decoding the JWT a second time.
        $request->attributes->set(RequestContext::TOKEN_PAYLOAD_ATTRIBUTE, $payload);
        $request->attributes->set('_jwt_token', $token);

        $users = $this->entityManager->getRepository(User::class);
        $publicId = $payload['sub'] ?? null;
        if (!is_string($publicId) || !PublicId::isValid($publicId)) {
            throw new CustomUserMessageAuthenticationException('User identifier in token payload is missing or invalid.');
        }
        $userId = $users->findIdByPublicId($publicId);
        if ($userId === null) {
            throw new CustomUserMessageAuthenticationException('User of the token not found.');
        }
        if ($this->jwtService->isImpersonationPayload($payload)) {
            $adminPublicId = $this->jwtService->getImpersonatorPublicId($payload);
            $adminId = $adminPublicId === null ? null : $users->findIdByPublicId($adminPublicId);
            if ($adminId === null) {
                throw new CustomUserMessageAuthenticationException('The administrator of the impersonation token not found.');
            }
            $request->attributes->set(RequestContext::IMPERSONATOR_ID_ATTRIBUTE, $adminId);
        }

        $user = $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->getItem("user_profile", fn() => $users->findOneBy(['id' => $userId]));

        if (null === $user) {
            throw new CustomUserMessageAuthenticationException(sprintf('User "%d" not found.', $userId));
        }

        return new SelfValidatingPassport(new UserBadge((string) $userId, function () use ($user) {
            // This callable is used to load the user from the UserBadge's identifier.
            // Since we already loaded the user, we can just return it.
            // Or, ensure UserBadge is constructed with the User object itself if your UserProvider supports it.
            // For simplicity with SelfValidatingPassport, providing the user directly to UserBadge is often done
            // or by ensuring the UserProvider can load by the identifier in UserBadge.
            // Let's assume UserBadge with identifier is sufficient for UserProvider configured in security.yaml
            return $user;
        }));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // on success, let the request continue
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // If an AuthenticationException occurs, it means the token provided was problematic
        // (e.g., invalid, expired, blacklisted). In this case, we return null.
        // This allows Symfony's security system to proceed as if the user is anonymous.
        // The access_control rules in security.yaml will then determine if anonymous
        // access is permitted for the requested path.
        //
        // This simplifies the authenticator by removing path-specific logic.
        // For PUBLIC_ACCESS routes, the user will get anonymous access.
        // For protected routes, Symfony will deny access if the (now anonymous) user lacks roles.
        return null;
    }
}

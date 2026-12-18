<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\Auth;

use App\Entity\Language;
use App\Entity\Lookup;
use App\Entity\User;
use App\Repository\LanguageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\LiveLanguages;
use App\Service\CMS\UserPermissionService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\UserRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Activity\ActivityPolicy;
use App\Service\Auth\UserContextService;
use App\Service\Sync\AclStampService;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;
use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for retrieving comprehensive user data including roles, permissions, and language
 * This replaces the data that was previously embedded in JWT tokens
 */
class UserDataService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPermissionService $userPermissionService,
        private readonly CacheService $cache,
        private readonly TransactionService $transactionService,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly LookupService $lookupService,
        private readonly AclStampService $aclStamp,
        private readonly LanguageRepository $languageRepository,
        private readonly LiveLanguages $liveLanguages,
        private readonly RevisionRecorder $recorder,
        private readonly UserRevisionAdapter $userAdapter,
        private readonly ActivityPolicy $activityPolicy,
        private readonly UserContextService $userContext,
    ) {
    }

    /**
     * Get comprehensive user data including roles, permissions, and language
     *
     * Enhanced caching with entity scopes for roles and groups to ensure
     * proper invalidation when role/group permissions change.
     *
     * @return array<string, mixed>
     */
    public function getUserData(User $user): array
    {
        $cacheKey = 'user_data_v2_' . $user->getId();

        // Fetch user with roles and groups to build entity scopes
        $user = $this->entityManager->getRepository(User::class)->find($user->getId()) ?? $user;

        // Build entity scopes for all roles and groups this user has
        $cacheBuilder = $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, (int) $user->getId());

        // Add entity scopes for each role
        foreach ($user->getUserRoles() as $role) {
            $cacheBuilder = $cacheBuilder->withEntityScope(CacheService::ENTITY_SCOPE_ROLE, (int) $role->getId());
        }

        // Add entity scopes for each group
        foreach ($user->getGroups() as $group) {
            $cacheBuilder = $cacheBuilder->withEntityScope(CacheService::ENTITY_SCOPE_GROUP, (int) $group->getId());
        }

        $data = $cacheBuilder->getList($cacheKey, function () use ($user) {
            return [
                'id' => $user->getPublicId(),
                'email' => $user->getEmail(),
                'name' => $user->getName(),
                'user_name' => $user->getUserName(),
                'blocked' => $user->isBlocked(),
                'acl_version' => $user->getAclVersion(),
                'receives_notifications' => $user->receivesNotifications(),
                'receives_emails' => $user->receivesEmails(),
                'language' => $this->getUserLanguageInfo($user),
                'timezone' => $this->getUserTimezoneInfo($user),
                'roles' => $this->getUserRoles($user),
                'permissions' => $this->getUserPermissions($user),
                'groups' => $this->getUserGroups($user)
            ];
        });

        // The stamp is read fresh, never cached: it must equal the X-Acl-Stamp header of this very reply, or a
        // client that compares the two would refetch user data on every response.
        $data['acl_stamp'] = $this->aclStamp->stampFor($user);

        // Per caller and per request: tracking follows the layers of D321 and is off while impersonating.
        $data['activity'] = $this->activityPolicy->decide($user, $this->userContext->isImpersonating())->toUserData();

        return $data;
    }

    /**
     * Get user language information with fallback to CMS preferences
     *
     * @return array<string, mixed>
     */
    public function getUserLanguageInfo(User $user): array
    {
        $userLanguageId = null;
        $userLanguageLocale = null;
        $userLanguageName = null;

        // A marked language counts as missing: show the effective default until they pick another (D268).
        $resolvedId = $this->liveLanguages->liveOrDefault($user->getLanguage()?->getId());
        $language = $this->languageRepository->findLive($resolvedId);
        if ($language !== null) {
            return [
                'id' => $language->getId(),
                'locale' => $language->getLocale(),
                'name' => $language->getLanguage(),
            ];
        }

        return [
            'id' => $userLanguageId,
            'locale' => $userLanguageLocale,
            'name' => $userLanguageName,
        ];
    }

    /**
     * Get user timezone information
     *
     * @return array<string, mixed>|null
     */
    public function getUserTimezoneInfo(User $user): ?array
    {
        if ($user->getTimezone()) {
            return [
                'id' => $user->getTimezone()->getId(),
                'code' => $user->getTimezone()->getLookupCode(),
                'name' => $user->getTimezone()->getLookupValue(),
                'description' => $user->getTimezone()->getLookupDescription()
            ];
        }

        // User doesn't have timezone set, use CMS default
        try {
            $defaultTimezoneId = $this->cmsPreferenceService->getDefaultTimezoneId();
            if ($defaultTimezoneId) {
                $timezoneLookup = $this->lookupService->findById($defaultTimezoneId);
                if ($timezoneLookup) {
                    return [
                        'id' => $timezoneLookup->getId(),
                        'code' => $timezoneLookup->getLookupCode(),
                        'name' => $timezoneLookup->getLookupValue(),
                        'description' => $timezoneLookup->getLookupDescription()
                    ];
                }
            }

            // If CMS timezone not found or not set, try to find Europe/Zurich as fallback
            $zurichTimezone = $this->entityManager->getRepository(Lookup::class)->findOneBy([
                'typeCode' => 'timezones',
                'lookupCode' => 'Europe/Zurich'
            ]);

            if ($zurichTimezone) {
                return [
                    'id' => $zurichTimezone->getId(),
                    'code' => $zurichTimezone->getLookupCode(),
                    'name' => $zurichTimezone->getLookupValue(),
                    'description' => $zurichTimezone->getLookupDescription()
                ];
            }

        } catch (\Exception $e) {
            // If there's an error getting the default timezone, continue without it
        }

        return null;
    }

    /**
     * Get user roles
     *
     * @return array<int, array<string, mixed>>
     */
    private function getUserRoles(User $user): array
    {
        return array_map(function ($role) {
            return [
                'id' => $role->getId(),
                'name' => $role->getName(),
                'description' => $role->getDescription(),
                // Rule 4.11 / F10: the client reads "superuser" from this
                // flag, never from the role name.
                'is_superuser' => $role->isSuperuser(),
            ];
        }, $user->getUserRoles()->toArray());
    }

    /**
     * Get user permissions via the specialized cache service
     *
     * @return list<string>
     */
    private function getUserPermissions(User $user): array
    {
        return $this->userPermissionService->getUserPermissions($user);
    }

    /**
     * Get user groups
     *
     * @return array<int, array<string, mixed>>
     */
    private function getUserGroups(User $user): array
    {
        return array_map(function ($group) {
            return [
                'id' => $group->getId(),
                'name' => $group->getName(),
                'description' => $group->getDescription()
            ];
        }, $user->getGroups()->toArray());
    }

    /**
     * Set user language preference
     *
     * @param User $user
     * @param int $languageId
     * @return array<string, mixed> Response data containing language information
     * @throws \App\Exception\ServiceException 400 `invalid_language` when the language is not found
     */
    public function setUserLanguage(User $user, int $languageId): array
    {
        $this->entityManager->beginTransaction();

        try {
            // Ensure we have a managed entity by fetching fresh from database
            $user = $this->entityManager->find(User::class, $user->getId());
            if (!$user) {
                throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_BAD_REQUEST);
            }

            // Validate that the language exists and is live (a marked language cannot be chosen)
            $language = $this->languageRepository->findLive($languageId);
            if (!$language) {
                throw ServiceException::keyed('invalid_language', 'server.auth.invalid_language', Response::HTTP_BAD_REQUEST);
            }

            $this->recorder->around($this->userAdapter, (int) $user->getId(), new RevisionWrite(), function () use ($user, $language): void {
                // Update user's language
                $user->setLanguage($language);
                $this->entityManager->flush();

                // Log the transaction
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'user',
                    $user->getId(),
                    $user,
                    'User language updated to: ' . $language->getLanguage() . ' (' . $language->getLocale() . ')'
                );
            });

            $this->entityManager->commit();

            $this->cache
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, (int) $user->getId());

            $this->cache
                ->withCategory(CacheService::CATEGORY_USERS)
                ->invalidateAllListsInCategory();

            return [
                'message' => 'User language updated successfully',
                'language_id' => $languageId,
                'language_locale' => $language->getLocale(),
                'language_name' => $language->getLanguage(),
            ];
        } catch (Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

}

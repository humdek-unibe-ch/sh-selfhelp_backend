<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\Auth;

use App\Entity\Lookup;
use App\Entity\User;
use App\Plugin\Event\Domain\PluginDomainEventDispatcher;
use App\Plugin\Event\Domain\UserDeletedEvent;
use App\Service\Activity\ActivitySettings;
use App\Service\Activity\ActivitySettingsService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\UserRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Core\QueuedJobTimezoneAdjustmentService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserDataCleanerService;
use App\Service\Cache\Core\CacheService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for handling user profile operations
 */
class ProfileService extends BaseService
{
    public function __construct(
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly TransactionService $transactionService,
        private readonly CacheService $cache,
        private readonly EntityManagerInterface $entityManager,
        private readonly QueuedJobTimezoneAdjustmentService $timezoneAdjustmentService,
        private readonly UserDataCleanerService $userDataCleaner,
        private readonly PluginDomainEventDispatcher $pluginEvents,
        private readonly ClockInterface $clock,
        private readonly RevisionRecorder $recorder,
        private readonly UserRevisionAdapter $userAdapter,
        private readonly ActivitySettingsService $activitySettings,
    ) {
    }

    /**
     * Store whether the signed-in person shares activity. `409 activity_choice_fixed` when the
     * instance setting is `none` (always on).
     */
    public function setActivityChoice(int $userId, bool $share): void
    {
        $settings = $this->activitySettings->current();
        if ($settings->personalChoice === ActivitySettings::CHOICE_NONE) {
            throw ServiceException::withText(
                'activity_choice_fixed',
                'Activity sharing is always on for this instance.',
                Response::HTTP_CONFLICT,
            );
        }

        $this->executeInTransaction(function () use ($userId, $share): void {
            $managedUser = $this->entityManager->find(User::class, $userId);
            if (!$managedUser) {
                throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_BAD_REQUEST);
            }

            $this->recorder->around($this->userAdapter, $userId, new RevisionWrite(), function () use ($managedUser, $share): void {
                $old = $managedUser->getActivityChoice();
                $managedUser->setActivityChoice($share ? 1 : 0);
                $this->entityManager->flush();

                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'users',
                    $managedUser->getId(),
                    false,
                    json_encode([
                        'action' => 'activity_choice_changed',
                        'old_activity_choice' => $old,
                        'new_activity_choice' => $share ? 1 : 0,
                    ]) ?: null
                );
            });
        });

        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
    }

    /**
     * Update user name
     *
     * @param User $user The user entity
     * @param string $newName The new name
     * @return User The updated user entity
     */
    public function updateName(User $user, string $newName): User
    {
        return $this->executeInTransaction(function () use ($user, $newName) {
            // Fetch fresh managed entity to ensure proper change tracking
            $managedUser = $this->entityManager->find(User::class, $user->getId());
            if (!$managedUser) {
                throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_BAD_REQUEST);
            }

            $this->recorder->around($this->userAdapter, (int) $managedUser->getId(), new RevisionWrite(), function () use ($managedUser, $newName): void {
                $oldName = $managedUser->getName();
                $managedUser->setName($newName);
                $this->entityManager->flush();

                // Log the transaction
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'users',
                    $managedUser->getId(),
                    false,
                    json_encode([
                        'action' => 'name_changed',
                        'old_name' => $oldName,
                        'new_name' => $newName,
                        'user_email' => $managedUser->getEmail()
                    ]) ?: null
                );
            });

            // Invalidate user caches
            $this->invalidateUserCaches((int) $managedUser->getId());

            return $managedUser;
        });
    }

    /**
     * Update user timezone
     *
     * @param User $user The user entity
     * @param int $timezoneId The ID of the timezone lookup entry
     * @return User The updated user entity
     */
    public function updateTimezone(User $user, int $timezoneId): User
    {
        return $this->executeInTransaction(function () use ($user, $timezoneId) {
            // Fetch fresh managed entity to ensure proper change tracking
            $managedUser = $this->entityManager->find(User::class, $user->getId());
            if (!$managedUser) {
                throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_BAD_REQUEST);
            }

            // Validate that the timezone lookup exists
            $timezone = $this->cache
                ->withCategory(CacheService::CATEGORY_LOOKUPS)
                ->getItem(
                    "lookup_by_id_{$timezoneId}",
                    function () use ($timezoneId) {
                        return $this->entityManager->getRepository(Lookup::class)->find($timezoneId);
                    }
                );

            if (!$timezone) {
                throw ServiceException::keyed('invalid_timezone', 'server.profile.invalid_timezone', Response::HTTP_BAD_REQUEST);
            }

            // Validate that it's actually a timezone lookup
            if ($timezone->getTypeCode() !== 'timezones') {
                throw ServiceException::keyed('not_a_timezone', 'server.profile.not_a_timezone', Response::HTTP_BAD_REQUEST);
            }

            $this->recorder->around($this->userAdapter, (int) $managedUser->getId(), new RevisionWrite(), function () use ($managedUser, $timezoneId, $timezone): void {
                $oldTimezoneId = $managedUser->getTimezone()?->getId();
                // The cached lookup can be a detached instance (deserialized from a
                // previous request's cache entry); associate a managed reference so
                // flush() does not treat it as a new entity to cascade-persist.
                $managedUser->setTimezone($this->entityManager->getReference(Lookup::class, $timezoneId));
                $this->entityManager->flush();

                // Log the transaction
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'users',
                    $managedUser->getId(),
                    false,
                    json_encode([
                        'action' => 'timezone_changed',
                        'old_timezone_id' => $oldTimezoneId,
                        'new_timezone_id' => $timezoneId,
                        'new_timezone_code' => $timezone->getLookupCode(),
                        'new_timezone_value' => $timezone->getLookupValue(),
                        'user_email' => $managedUser->getEmail()
                    ]) ?: null
                );
            });

            // Slice T: recalculate this user's queued future wall-clock jobs so
            // their intended local delivery time is preserved in the new timezone.
            $this->timezoneAdjustmentService->adjustForUser(
                (int) $managedUser->getId(),
                (string) ($timezone->getLookupCode() ?? '')
            );

            // Invalidate user caches
            $this->invalidateUserCaches((int) $managedUser->getId());

            return $managedUser;
        });
    }

    /**
     * Update the user's communication (email/notification) delivery preferences.
     *
     * Scheduled email and notification jobs that respect user preferences are
     * skipped at delivery time when the matching flag is disabled (issue #29).
     *
     * @param User $user The user entity
     * @param bool $receivesNotifications Whether the user accepts push notifications
     * @param bool $receivesEmails Whether the user accepts platform emails
     * @return User The updated managed user entity
     */
    public function updateCommunicationPreferences(User $user, bool $receivesNotifications, bool $receivesEmails): User
    {
        return $this->executeInTransaction(function () use ($user, $receivesNotifications, $receivesEmails) {
            // Fetch fresh managed entity to ensure proper change tracking
            $managedUser = $this->entityManager->find(User::class, $user->getId());
            if (!$managedUser) {
                throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_BAD_REQUEST);
            }

            $this->recorder->around($this->userAdapter, (int) $managedUser->getId(), new RevisionWrite(), function () use ($managedUser, $receivesNotifications, $receivesEmails): void {
                $oldReceivesNotifications = $managedUser->receivesNotifications();
                $oldReceivesEmails = $managedUser->receivesEmails();

                $managedUser->setReceivesNotifications($receivesNotifications);
                $managedUser->setReceivesEmails($receivesEmails);
                $this->entityManager->flush();

                // Log the transaction
                $this->transactionService->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'users',
                    $managedUser->getId(),
                    false,
                    json_encode([
                        'action' => 'communication_preferences_changed',
                        'old_receives_notifications' => $oldReceivesNotifications,
                        'new_receives_notifications' => $receivesNotifications,
                        'old_receives_emails' => $oldReceivesEmails,
                        'new_receives_emails' => $receivesEmails,
                        'user_email' => $managedUser->getEmail(),
                    ]) ?: null
                );
            });

            // Invalidate user caches (bumps acl_version so the BFF refreshes user-data)
            $this->invalidateUserCaches((int) $managedUser->getId());

            return $managedUser;
        });
    }

    /**
     * Update user password
     *
     * @param User $user The user entity
     * @param string $currentPassword The current password for verification
     * @param string $newPassword The new password
     * @throws \App\Exception\ServiceException 400 `wrong_password` when the current password is wrong
     */
    public function updatePassword(User $user, string $currentPassword, string $newPassword): void
    {
        // Verify current password
        if (!$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
            throw ServiceException::keyed('wrong_password', 'server.profile.wrong_password', Response::HTTP_BAD_REQUEST);
        }

        $this->executeInTransaction(function () use ($user, $newPassword) {
            // Fetch fresh managed entity to ensure proper change tracking
            $managedUser = $this->entityManager->find(User::class, $user->getId());
            if (!$managedUser) {
                throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_BAD_REQUEST);
            }

            // Hash and set new password
            $hashedPassword = $this->passwordHasher->hashPassword($managedUser, $newPassword);
            $managedUser->setPassword($hashedPassword);
            $this->entityManager->flush();

            // Log the transaction
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'users',
                $managedUser->getId(),
                false,
                json_encode([
                    'action' => 'password_changed',
                    'user_email' => $managedUser->getEmail(),
                    'user_name' => $managedUser->getUserName()
                ]) ?: null
            );

            // Invalidate user caches
            $this->invalidateUserCaches((int) $managedUser->getId());
        });
    }

    /**
     * Delete user account
     *
     * @param User $user The user entity
     * @param string $emailConfirmation Email confirmation for safety
     * @throws \App\Exception\ServiceException 400 `email_mismatch` / `system_account`
     */
    public function deleteAccount(User $user, string $emailConfirmation): void
    {
        // Verify email confirmation matches user's email
        if (strtolower(trim($emailConfirmation)) !== strtolower(trim($user->getEmail() ?? ''))) {
            throw ServiceException::keyed('email_mismatch', 'server.profile.email_mismatch', Response::HTTP_BAD_REQUEST);
        }

        $outcome = $this->executeInTransaction(function () use ($user) {
            // Fetch fresh managed entity to ensure proper change tracking
            $managedUser = $this->entityManager->find(User::class, $user->getId());
            if (!$managedUser) {
                throw ServiceException::keyed('user_not_found', 'server.auth.user_not_found', Response::HTTP_BAD_REQUEST);
            }

            // Prevent deletion of system users
            if ($managedUser->isSystem()) {
                throw ServiceException::keyed('system_account', 'server.profile.system_account', Response::HTTP_BAD_REQUEST);
            }

            // Group lists show member counts, so they change with the user.
            $groupIds = [];
            foreach ($managedUser->getGroups() as $group) {
                $groupIds[] = (int) $group->getId();
            }

            // Log the transaction before deletion
            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'users',
                $managedUser->getId(),
                false,
                json_encode([
                    'action' => 'account_deleted',
                    'user_email' => $managedUser->getEmail(),
                    'user_name' => $managedUser->getUserName(),
                    'deleted_at' => $this->clock->now()->format('Y-m-d H:i:s')
                ]) ?: null
            );

            // Get user ID before deletion for cache invalidation
            $userId = (int) $managedUser->getId();

            // Removing a user removes their data (F24): the same cleaner every
            // delete path uses, inside this transaction so a failure below
            // rolls the erasure back too. Audit rows stay, detached. It runs
            // AFTER the log above, because the user deletes their own account:
            // the log row is attributed to them and must be cut loose from
            // them like every other audit row.
            $cleanup = $this->userDataCleaner->removeData($userId);

            // Delete the user (database cascades handle memberships and the
            // like; audit rows are kept and only lose the link to the user)
            $this->entityManager->remove($managedUser);
            $this->entityManager->flush();

            return ['userId' => $userId, 'cleanup' => $cleanup, 'groupIds' => $groupIds];
        });

        // After the commit: files cannot roll back and caches must not be
        // cleared before the data is really gone.
        $this->userDataCleaner->finishAfterCommit($outcome['userId'], $outcome['cleanup']);
        $this->invalidateUserCaches($outcome['userId']);
        if ($outcome['groupIds'] !== []) {
            $groupCache = $this->cache->withCategory(CacheService::CATEGORY_GROUPS);
            $groupCache->invalidateEntityScopes(CacheService::ENTITY_SCOPE_GROUP, $outcome['groupIds']);
            $groupCache->invalidateAllListsInCategory();
        }

        // The account and its data are gone for good: plugin listeners may clean up (C24).
        $this->pluginEvents->dispatchAfterCommit(new UserDeletedEvent($outcome['userId']));
    }


    /**
     * Execute operation within a database transaction
     */
    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function executeInTransaction(callable $operation): mixed
    {
        $this->entityManager->beginTransaction();

        try {
            $result = $operation();
            $this->entityManager->commit();
            return $result;
        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Invalidate user-related caches and bump the user's acl_version so the
     * frontend BFF can detect ACL/permission changes and surgically invalidate
     * its navigation cache.
     *
     * @param int $userId The user ID
     */
    private function invalidateUserCaches(int $userId): void
    {
        $user = $this->entityManager->getRepository(User::class)->find($userId);
        if ($user !== null) {
            $user->bumpAclVersion();
            $this->entityManager->flush();
        }

        // Invalidate all user lists
        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->invalidateAllListsInCategory();

        // Invalidate entity scope (affects all cache depending on this user)
        $this->cache
            ->withCategory(CacheService::CATEGORY_USERS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Language;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Plugin\Event\Domain\PluginDomainEventDispatcher;
use App\Plugin\Event\Domain\UserCreatedEvent;
use App\Plugin\Event\Domain\UserDeletedEvent;
use App\Repository\UserRepository;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\PublicId;
use App\Service\Core\UserDataCleanerService;
use App\Service\Membership\MembershipRecorder;
use App\Service\Revision\Kind\UserRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use App\Util\IdList;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * One user account in the admin panel: create, update, delete, block and erase the data of a user. The rights are
 * {@see AdminUserGuard}; the groups and roles are {@see AdminUserMembershipService}; reading is {@see AdminUserReader};
 * the validation code and the activation mail are {@see AdminUserActivationService}; many users at once are
 * {@see AdminUserBatchService}. ENTITY RULE
 */
class AdminUserService extends BaseService
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly LookupService $lookupService,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserDataCleanerService $userDataCleaner,
        private readonly PluginDomainEventDispatcher $pluginEvents,
        private readonly MembershipRecorder $membershipRecorder,
        private readonly AdminUserGuard $guard,
        private readonly AdminUserReader $reader,
        private readonly AdminUserMembershipService $memberships,
        private readonly AdminUserActivationService $activation,
        private readonly AdminUserCacheInvalidator $invalidator,
        private readonly AdminUserWriteRunner $writes,
        private readonly ClockInterface $clock,
        private readonly RevisionRecorder $recorder,
        private readonly UserRevisionAdapter $userAdapter,
    ) {
    }

    /**
     * Create new user
     * Every user created will automatically require validation unless specified otherwise
     *
     * The caller needs the CREATE right on every group the new user is put in,
     * and (unless admin) may only hand out roles it holds itself.
     *
     * @param array<string, mixed> $userData
     * @param string $source the door of the user's first groups and roles in the `membership` history (the CSV import passes `import`)
     * @return array<string, mixed>
     */
    public function createUser(int $currentUserId, array $userData, string $source = LookupService::DATA_REVISION_SOURCES_ADMIN): array
    {
        if (isset($userData['group_ids']) && is_array($userData['group_ids'])) {
            $this->guard->assertMayCreateUsersInGroups($currentUserId, IdList::normalize($userData['group_ids']));
        }
        if (isset($userData['role_ids']) && is_array($userData['role_ids'])) {
            $this->guard->assertMayAssignRoles($currentUserId, IdList::normalize($userData['role_ids']));
        }

        $created = $this->writes->run(function () use ($userData, $source) {
            $this->validateUserData($userData, true);

            $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
            $user = $this->buildUserFromData(new User($now, PublicId::generate()), $userData);
            $password = $userData['password'] ?? null;
            $hasPassword = is_string($password) && $password !== '';
            $active = $user->getStatus()?->getLookupCode() === LookupService::USER_STATUS_ACTIVE;
            if ($hasPassword && $active) {
                $user->markActivated($now);
            }
            $this->entityManager->persist($user);
            $this->entityManager->flush();

            // Handle validation code
            if (isset($userData['validation_code'])) {
                $this->activation->handleValidationCode($user, $this->asString($userData['validation_code']));
            }

            // Handle relationships: the user's first groups and roles are the first `membership` revision.
            $this->membershipRecorder->around(
                (int) $user->getId(),
                $source,
                fn () => $this->memberships->syncRelationships($user, $userData),
            );
            $this->entityManager->flush();

            // Setup validation
            $validationResult = $this->activation->setupUserValidation($user, $userData);

            $scope = $this->recorder->begin($this->userAdapter, (int) $user->getId(), []);
            // Log transaction
            $this->writes->log(
                LookupService::TRANSACTION_TYPES_INSERT,
                $user,
                $this->activation->buildCreateLogMessage($user, $validationResult)
            );
            $this->recorder->finish($scope, new RevisionWrite(
                operation: LookupService::DATA_REVISION_OPERATIONS_CREATE,
            ));

            // Get fresh data before invalidating caches
            $result = $this->reader->formatUserForDetail($user, true);

            // Add validation info to response
            if ($validationResult) {
                $result['validation'] = $this->activation->formatValidationResult($validationResult);
            }

            // Invalidate caches
            $this->invalidator->invalidateUserCaches((int) $user->getId());

            // Plugin listeners hear about the new user once this transaction has
            // committed, and never when it rolls back (C24). Single creates, bulk
            // creates and the CSV import all pass through here.
            $this->pluginEvents->dispatchAfterCommit(new UserCreatedEvent((int) $user->getId()));

            return [
                'user' => $result,
                'validation' => $validationResult,
            ];
        });

        $result = $created['user'];
        $validationResult = $created['validation'] ?? null;

        // After the commit: the validation email that was queued with the user goes out now.
        return $this->activation->sendQueuedValidationMail($result, $validationResult);
    }

    /**
     * Update existing user
     *
     * @param array<string, mixed> $userData
     * @return array<string, mixed>
     */
    public function updateUser(int $currentUserId, int $userId, array $userData): array
    {
        // Check permission before any operations
        $this->guard->assertMayUpdateUser($currentUserId, $userId);

        // Changed groups and roles need a right of their own, not just the
        // right to update the user. Checked before the transaction opens so a
        // refusal is audited and not rolled back with it.
        $this->guard->assertRelationshipChangesAllowed($currentUserId, $this->reader->findUserOrThrow($userId), $userData);

        return $this->writes->run(function () use ($userId, $userData) {
            $user = $this->reader->findUserOrThrow($userId);
            $this->validateUserData($userData, false, $user);

            $this->recorder->around($this->userAdapter, $userId, new RevisionWrite(), function () use ($user, $userId, $userData): void {
                $this->updateUserFromData($user, $userData);
                $this->membershipRecorder->around(
                    $userId,
                    LookupService::DATA_REVISION_SOURCES_ADMIN,
                    fn () => $this->memberships->syncRelationships($user, $userData),
                );
                $this->entityManager->flush();

                // Log transaction
                $this->writes->log(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    $user,
                    'User updated: ' . $user->getEmail()
                );
            });

            // Get fresh data before invalidating caches
            $result = $this->reader->formatUserForDetail($user, true);

            // Invalidate caches
            $this->invalidator->invalidateUserCaches($userId);

            // Only invalidate related caches if the relationships were actually updated
            $this->invalidator->invalidateRelatedLists($userData);

            return $result;
        });
    }

    /**
     * Delete user
     */
    public function deleteUser(int $currentUserId, int $userId): bool
    {
        // Check permission before any operations
        if (!$this->guard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_DELETE)) {
            throw ServiceException::withText('access_denied', 'Insufficient permissions to delete user', Response::HTTP_FORBIDDEN);
        }

        $outcome = $this->writes->run(function () use ($userId) {
            $user = $this->reader->findUserOrThrow($userId);

            // Prevent deletion of system users
            if ($user->isSystem()) {
                throw ServiceException::withText('cannot_delete_system_users', 'Cannot delete system users', Response::HTTP_FORBIDDEN);
            }

            // Log transaction before deletion
            $this->writes->log(
                LookupService::TRANSACTION_TYPES_DELETE,
                $user,
                'User deleted: ' . $user->getEmail()
            );

            // Removing a user removes their data (F24): the same cleaner the
            // "clean data" action uses, inside this transaction so a failure
            // below rolls the erasure back too. Audit rows stay, detached. It
            // runs AFTER the log above so that, if an admin deletes their own
            // account, the log row is cut loose from them like the others.
            $cleanup = $this->userDataCleaner->removeData($userId);

            // Group lists show member counts, so they change with the user.
            $groupIds = [];
            foreach ($user->getGroups() as $group) {
                $groupIds[] = (int) $group->getId();
            }

            $this->entityManager->remove($user);
            $this->entityManager->flush();

            return ['cleanup' => $cleanup, 'groupIds' => $groupIds];
        });

        // After the commit: files cannot roll back and caches must not be
        // cleared before the data is really gone.
        $this->userDataCleaner->finishAfterCommit($userId, $outcome['cleanup']);
        $this->invalidator->invalidateUserCaches($userId);
        $this->invalidator->invalidateUserGroupCaches($userId, $outcome['groupIds']);

        // The user and their data are gone for good: plugin listeners may clean up (C24).
        $this->pluginEvents->dispatchAfterCommit(new UserDeletedEvent($userId));

        return true;
    }

    /**
     * Block/Unblock user
     *
     * @return array<string, mixed>
     */
    public function toggleUserBlock(int $userId, bool $blocked): array
    {
        return $this->writes->run(function () use ($userId, $blocked) {
            $user = $this->reader->findUserOrThrow($userId);

            $this->recorder->around($this->userAdapter, $userId, new RevisionWrite(), function () use ($user, $blocked): void {
                $user->setBlocked($blocked);
                $this->entityManager->flush();

                // Log transaction
                $this->writes->log(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    $user,
                    'User ' . ($blocked ? 'blocked' : 'unblocked') . ': ' . $user->getEmail()
                );
            });

            // Get fresh data before invalidating caches
            $result = $this->reader->formatUserForDetail($user, true);

            // Invalidate caches
            $this->invalidator->invalidateUserCaches($userId);

            return $result;
        });
    }

    /**
     * Erase the content a user produced while keeping the account itself.
     *
     * This is the GDPR "erase what I produced, keep the (inactive) account"
     * path — deliberately not deleteUser(). Restores the behaviour of the
     * TPF Workbench v1 UserModel::clean_user_data().
     *
     * The erasure itself is {@see UserDataCleanerService} (the same function
     * deleteUser() and the self-service account deletion call). Scope decisions:
     * - Transactions and data-access audits are KEPT as the audit trail: the
     *   rows stay and only the link to the user is cleared, so the admin Users
     *   list "Activity" column drops to 0 while the history of what changed
     *   survives. (`transactions.id_users` holds the ACTING user, so this cuts
     *   loose what the user DID; admin actions performed ON them stay
     *   attributed to that admin.) This operation writes its own transaction
     *   entry AFTER the wipe so the erasure itself stays audited.
     * - The user's API request log rows ARE erased (URLs and parameters can
     *   carry personal data).
     * - Session/auth state (RefreshToken, Users2faCode, ValidationCode,
     *   UserNavigationState) is out of scope — it is not user-produced content
     *   and dies with the account or expires on its own.
     * - PageView/PageViewReferrer hold no id_users (pseudonymous daily
     *   aggregates), so there is nothing per-user to erase there.
     * - Form files the user uploaded (`var/form-files/user_<id>/`) ARE erased,
     *   after the DB transaction commits (`removed.form_files`).
     * - Tables a plugin owns itself are cleaned by the plugin, which listens to
     *   {@see \App\Plugin\Event\UserDataCleanupEvent} (F83); `removed` counts
     *   core rows only.
     *
     * @return array{cleaned: bool, removed: array<string, int>}
     */
    public function cleanUserData(int $currentUserId, int $userId): array
    {
        // The ROUTE permission stays `admin.user.update` (see the api_routes
        // row) and must not be raised — the frontend's client-side gate is
        // pinned to it, so moving the route to `admin.user.delete` would lock
        // out admins the UI still offers the action to. This is an ADDITIONAL
        // resource-side check on top of it: erasure is irreversible, so the
        // caller must also have delete-level access to this particular user.
        if (!$this->guard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_DELETE)) {
            throw ServiceException::withText('access_denied', 'Insufficient permissions to clean user data', Response::HTTP_FORBIDDEN);
        }

        $outcome = $this->writes->run(function () use ($userId) {
            $user = $this->reader->findUserOrThrow($userId);

            if ($user->isSystem()) {
                throw ServiceException::withText('cannot_clean_system_users', 'Cannot clean data of system users', Response::HTTP_FORBIDDEN);
            }

            // Phase 1 of the shared erasure, inside this transaction: jobs,
            // data rows and cells, request log; audit rows are detached.
            $cleanup = $this->userDataCleaner->removeData($userId);
            $removed = $cleanup->removed;

            // Written AFTER the wipe and inside the same DB transaction, so a
            // failure here rolls the whole erasure back rather than leaving it
            // unlogged. It is attributed to the ACTING admin, not the user.
            $this->writes->log(
                LookupService::TRANSACTION_TYPES_DELETE,
                $user,
                'User data cleaned: ' . $user->getEmail() . ' (' . implode(', ', array_map(
                    static fn(string $key, int $count): string => $key . '=' . $count,
                    array_keys($removed),
                    array_values($removed)
                )) . ')'
            );

            $this->entityManager->flush();

            return ['cleanup' => $cleanup];
        });

        // Phase 2, after the commit: files cannot roll back, so they go only
        // once the rows are gone; the data-table caches are cleared with them.
        $removed = $outcome['cleanup']->removed;
        $removed['form_files'] = $this->userDataCleaner->finishAfterCommit($userId, $outcome['cleanup']);

        // The Users list caches the activity count, so the list caches must
        // go too (invalidateUserCaches covers both list + entity).
        $this->invalidator->invalidateUserCaches($userId);

        return ['cleaned' => true, 'removed' => $removed];
    }

    /**
     * Build user entity from data
     *
     * @param array<string, mixed> $userData
     */
    private function buildUserFromData(User $user, array $userData): User
    {
        $user->setEmail($this->asString($userData['email']));
        $user->setName($this->asStringOrNull($userData['name'] ?? null));
        $user->setUserName($this->asStringOrNull($userData['user_name'] ?? null));

        if (isset($userData['password'])) {
            $hashedPassword = $this->passwordHasher->hashPassword($user, $this->asString($userData['password']));
            $user->setPassword($hashedPassword);
        }

        if (isset($userData['blocked'])) {
            $user->setBlocked((bool) $userData['blocked']);
        }

        // A test participant (C11); the clock offset of a test user is set through the test-clock route, not here.
        if (isset($userData['is_test'])) {
            $user->setIsTest((bool) $userData['is_test']);
        }

        if (isset($userData['receives_notifications'])) {
            $user->setReceivesNotifications((bool) $userData['receives_notifications']);
        }

        if (isset($userData['receives_emails'])) {
            $user->setReceivesEmails((bool) $userData['receives_emails']);
        }

        // Optional explicit initial status (CSV import sets `imported`).
        if (isset($userData['status_code'])) {
            $status = $this->lookupService->findByTypeAndCode(
                LookupService::USER_STATUS,
                $this->asString($userData['status_code'])
            );
            if (!$status) {
                throw ServiceException::withText('invalid_user_status', 'Invalid user status', Response::HTTP_BAD_REQUEST);
            }
            $user->setStatus($status);
        }

        $this->setUserRelatedEntities($user, $userData);

        return $user;
    }

    /**
     * Update user entity from data
     *
     * @param array<string, mixed> $userData
     */
    private function updateUserFromData(User $user, array $userData): void
    {
        if (isset($userData['email'])) {
            $user->setEmail($this->asString($userData['email']));
        }
        if (isset($userData['name'])) {
            $user->setName($this->asStringOrNull($userData['name']));
        }
        if (isset($userData['user_name'])) {
            $user->setUserName($this->asStringOrNull($userData['user_name']));
        }
        if (isset($userData['password']) && !empty($userData['password'])) {
            $hashedPassword = $this->passwordHasher->hashPassword($user, $this->asString($userData['password']));
            $user->setPassword($hashedPassword);
        }
        if (isset($userData['blocked'])) {
            $user->setBlocked((bool) $userData['blocked']);
        }
        if (isset($userData['is_test'])) {
            $user->setIsTest((bool) $userData['is_test']);
            if (!$user->isTest()) {
                // The offset only has a meaning for a test user (C11): a person who is no test user runs on the real clock.
                $user->setTestClockOffsetSeconds(0);
            }
        }
        if (isset($userData['receives_notifications'])) {
            $user->setReceivesNotifications((bool) $userData['receives_notifications']);
        }
        if (isset($userData['receives_emails'])) {
            $user->setReceivesEmails((bool) $userData['receives_emails']);
        }

        $this->setUserRelatedEntities($user, $userData);
    }

    /**
     * Set user related entities (language, user type)
     *
     * @param array<string, mixed> $userData
     */
    private function setUserRelatedEntities(User $user, array $userData): void
    {
        if (isset($userData['id_languages'])) {
            $languageId = $this->asInt($userData['id_languages']);
            $language = $this->entityManager->getRepository(Language::class)->findLive($languageId);
            if (!$language instanceof Language) {
                throw ServiceException::withText('language_unknown', 'Language not found', Response::HTTP_BAD_REQUEST);
            }
            $user->setLanguage($language);
        }

        if (isset($userData['user_type_id'])) {
            $userType = $this->lookupService->findById($this->asInt($userData['user_type_id']));
            if (!$userType || $userType->getTypeCode() !== LookupService::USER_TYPES) {
                throw ServiceException::withText('invalid_user_type', 'Invalid user type', Response::HTTP_BAD_REQUEST);
            }
            $user->setUserType($userType);
        } elseif (!$user->getUserType()) {
            // A new user gets the default type by code; the column has no database default.
            $user->setUserType($this->lookupService->getDefaultUserType());
        }
    }

    /**
     * Validate user data for create/update operations
     *
     * @param array<string, mixed> $data
     */
    private function validateUserData(array $data, bool $isCreate, ?User $existingUser = null): void
    {
        if ($isCreate && empty($data['email'])) {
            throw ServiceException::withText('email_required', 'Email is required', Response::HTTP_BAD_REQUEST);
        }

        $this->validateUniqueEmail($data, $existingUser);
        $this->validateUniqueUserName($data, $existingUser);
    }

    /**
     * Validate email uniqueness
     *
     * @param array<string, mixed> $data
     */
    private function validateUniqueEmail(array $data, ?User $existingUser): void
    {
        if (!isset($data['email'])) {
            return;
        }

        $existingUserWithEmail = $this->userRepository->findOneByEmail($this->asString($data['email']));
        if ($existingUserWithEmail && (!$existingUser || $existingUserWithEmail->getId() !== $existingUser->getId())) {
            throw ServiceException::withText('email_taken', 'Email already exists', Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Validate username uniqueness
     *
     * @param array<string, mixed> $data
     */
    private function validateUniqueUserName(array $data, ?User $existingUser): void
    {
        if (!isset($data['user_name']) || empty($data['user_name'])) {
            return;
        }

        $existingUserWithUserName = $this->userRepository->findOneBy(['user_name' => $data['user_name']]);
        if ($existingUserWithUserName && (!$existingUser || $existingUserWithUserName->getId() !== $existingUser->getId())) {
            throw ServiceException::withText('username_taken', 'Username already exists', Response::HTTP_BAD_REQUEST);
        }
    }
}

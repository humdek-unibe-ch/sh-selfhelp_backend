<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Group;
use App\Exception\ServiceException;
use App\Repository\UserRepository;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Util\IdList;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * One user operation for many users at once, reporting each failure on its own: the bulk delete, the bulk add to and
 * remove from groups, the bulk activation mail, and the import of users from a parsed CSV. A bad id or a bad row
 * never fails the rest. The single-user rules stay in {@see AdminUserService}, {@see AdminUserMembershipService} and
 * {@see AdminUserActivationService}, which this class calls once per user.
 */
class AdminUserBatchService
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly AdminUserService $users,
        private readonly AdminUserMembershipService $memberships,
        private readonly AdminUserActivationService $activation,
        private readonly AdminUserGuard $guard,
        private readonly AdminUserReader $reader,
    ) {
    }

    /**
     * Delete several users, collecting per-user failures instead of aborting.
     *
     * Partial success is the contract: a single bad id must not fail the whole
     * request, so the admin's other selections still apply. Also used for the
     * single-delete case (a one-element array) so bulk and single behave
     * identically.
     *
     * @param array<mixed> $userIds
     * @return array{succeeded: list<int>, failed: list<array{id: int, reason: string}>}
     */
    public function bulkDeleteUsers(int $currentUserId, array $userIds): array
    {
        return $this->processBulk(
            $userIds,
            function (int $userId) use ($currentUserId): void {
                // Guard the caller's own account: deleting yourself mid-session
                // is unrecoverable and never intentional in a bulk selection.
                if ($userId === $currentUserId) {
                    throw ServiceException::withText('cannot_delete_own_account', 'Cannot delete your own account', Response::HTTP_FORBIDDEN);
                }

                $this->users->deleteUser($currentUserId, $userId);
            }
        );
    }

    /**
     * Add every listed user to every listed group.
     *
     * Idempotent — an existing membership is a success, not a failure, and
     * creates no duplicate row (assignGroupsToUser skips existing links).
     * Unknown group IDs fail the whole request: that is a caller bug, not a
     * per-user outcome.
     *
     * @param array<mixed> $userIds
     * @param array<mixed> $groupIds
     * @return array{succeeded: list<int>, failed: list<array{id: int, reason: string}>}
     */
    public function bulkAddUsersToGroups(int $currentUserId, array $userIds, array $groupIds): array
    {
        $normalizedGroupIds = IdList::normalize($groupIds);
        $this->memberships->assertGroupsExist($normalizedGroupIds);
        // The group side is the same for every user, so it fails the whole
        // request up front; the user side is checked per user by addGroupsToUser().
        $this->guard->assertMayChangeGroupMembership($currentUserId, $normalizedGroupIds);

        return $this->processBulk(
            $userIds,
            function (int $userId) use ($currentUserId, $normalizedGroupIds): void {
                $this->memberships->addGroupsToUser($currentUserId, $userId, $normalizedGroupIds);
            }
        );
    }

    /**
     * Remove every listed user from every listed group.
     *
     * Mirror of bulkAddUsersToGroups(): same request shape, same
     * partial-success contract, opposite verb. Idempotent — a user who is not
     * in the group is a success, not a failure (removeGroupsFromUser() simply
     * finds no relationship to delete). Unknown group IDs fail the whole
     * request: that is a caller bug, not a per-user outcome.
     *
     * NO self-lockout guard, deliberately: admin access comes from the `admin`
     * ROLE (rel_roles_users), not from group membership — see
     * DataAccessSecurityService::userHasAdminRole(), which joins u.roles and
     * short-circuits hasPermission() before any group is consulted. So an
     * admin removing themselves from every group keeps full admin access and
     * can re-add themselves. Unlike bulk-delete (irreversible), this is
     * recoverable, so a guard would block a legitimate action for no safety
     * gain. If admin ever becomes group-derived, this needs revisiting.
     *
     * @param array<mixed> $userIds
     * @param array<mixed> $groupIds
     * @return array{succeeded: list<int>, failed: list<array{id: int, reason: string}>}
     */
    public function bulkRemoveUsersFromGroups(int $currentUserId, array $userIds, array $groupIds): array
    {
        $normalizedGroupIds = IdList::normalize($groupIds);
        $this->memberships->assertGroupsExist($normalizedGroupIds);
        // Same as the bulk add: the group side fails the whole request up front.
        $this->guard->assertMayChangeGroupMembership($currentUserId, $normalizedGroupIds);

        return $this->processBulk(
            $userIds,
            function (int $userId) use ($currentUserId, $normalizedGroupIds): void {
                $this->memberships->removeGroupsFromUser($currentUserId, $userId, $normalizedGroupIds);
            }
        );
    }

    /**
     * Send the activation mail to several users.
     *
     * Reuses sendActivationMail() so bulk and single-user sends share one mail
     * path. An already-active user is reported as a failure with a readable
     * reason so the admin understands why the success count is lower than
     * their selection.
     *
     * @param array<mixed> $userIds
     * @return array{succeeded: list<int>, failed: list<array{id: int, reason: string}>}
     */
    public function bulkSendActivationMail(int $currentUserId, array $userIds): array
    {
        return $this->processBulk(
            $userIds,
            function (int $userId) use ($currentUserId): void {
                if (!$this->guard->canAccessUser($currentUserId, $userId, DataAccessSecurityService::PERMISSION_UPDATE)) {
                    throw ServiceException::withText('access_denied', 'Insufficient permissions to update user', Response::HTTP_FORBIDDEN);
                }

                $user = $this->reader->findUserOrThrow($userId);
                if ($user->getStatus()?->getLookupCode() === LookupService::USER_STATUS_ACTIVE) {
                    throw ServiceException::withText('user_already_active', 'User is already active', Response::HTTP_BAD_REQUEST);
                }

                $this->activation->sendActivationMail($userId);
            }
        );
    }

    /**
     * Import users from a parsed CSV.
     *
     * NOT atomic by design: valid rows import even when others fail, so a
     * single typo does not discard a large file. Imported users are created
     * WITHOUT an activation email (`enable_validation = false`) — a 200-row
     * import must not fire 200 unrecallable emails; the admin invites them
     * deliberately via the bulk send-activation action.
     *
     * Same group rule as a single create: every group named on a row needs
     * CREATE access for the caller, otherwise that row fails.
     *
     * @param list<array<string, string>> $rows       parsed data rows (header excluded)
     * @param int                         $rowOffset  file line number of the first data row
     * @return array{imported: int, skipped: int, errors: list<array{row: int, message: string}>}
     */
    public function importUsers(int $currentUserId, array $rows, int $rowOffset = 2): array
    {
        $imported = 0;
        $skipped = 0;
        $errors = [];

        foreach ($rows as $index => $row) {
            // Report the row number as the admin sees it in their spreadsheet
            // (1-based, header included) so they can find the bad line.
            $rowNumber = $rowOffset + $index;

            try {
                $email = trim($row['email'] ?? '');
                if ($email === '') {
                    throw ServiceException::withText('email_required', 'Email is required', Response::HTTP_BAD_REQUEST);
                }

                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw ServiceException::withText('invalid_email_address', 'Invalid email address', Response::HTTP_BAD_REQUEST);
                }

                // An existing email is a skip, not an error: re-importing a
                // superset of an earlier file is a normal admin workflow.
                if ($this->userRepository->findOneByEmail($email) !== null) {
                    $skipped++;
                    continue;
                }

                // createUser() enforces the CREATE right on every group named on the row.
                $groupIds = $this->resolveGroupNames($row['groups'] ?? null);

                $this->users->createUser($currentUserId, [
                    'email' => $email,
                    'name' => $this->nullIfBlank($row['name'] ?? null),
                    'user_name' => $this->nullIfBlank($row['user_name'] ?? null),
                    'group_ids' => $groupIds,
                    'enable_validation' => false,
                    // Mark CSV-created users as `imported` (duplicates are skipped above).
                    'status_code' => LookupService::USER_STATUS_IMPORTED,
                ], LookupService::DATA_REVISION_SOURCES_IMPORT);

                $imported++;
            } catch (\Exception $e) {
                $errors[] = ['row' => $rowNumber, 'message' => $this->describeFailure($e)];
            }
        }

        return ['imported' => $imported, 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * Run a per-id operation, collecting successes and readable failures.
     *
     * Shared by the bulk endpoints so they report partial success identically.
     *
     * @param array<mixed>        $ids
     * @param callable(int): void $operation
     * @return array{succeeded: list<int>, failed: list<array{id: int, reason: string}>}
     */
    private function processBulk(array $ids, callable $operation): array
    {
        $succeeded = [];
        $failed = [];

        foreach (IdList::normalize($ids) as $id) {
            try {
                $operation($id);
                $succeeded[] = $id;
            } catch (\Exception $e) {
                $failed[] = ['id' => $id, 'reason' => $this->describeFailure($e)];
            }
        }

        return ['succeeded' => $succeeded, 'failed' => $failed];
    }

    /**
     * Turn an exception into a message an admin can act on.
     *
     * ServiceException messages are already written for humans and are shown
     * verbatim. Anything else is an unexpected fault, so we log it and return
     * a generic line rather than leaking an exception class or stack detail
     * into the admin UI.
     */
    private function describeFailure(\Exception $e): string
    {
        if ($e instanceof ServiceException) {
            return $e->displayText();
        }

        $this->logger->error('Unexpected failure during bulk user operation', [
            'exception' => $e->getMessage(),
        ]);

        return 'Unexpected error. Please try again or check the logs.';
    }

    /**
     * Resolve `;`-separated group names from a CSV cell to group IDs.
     *
     * An unknown name errors the row: silently creating groups from a CSV
     * would let a typo spawn a permanent group.
     *
     * @return list<int>
     */
    private function resolveGroupNames(?string $groupNames): array
    {
        $names = array_values(array_filter(array_map('trim', explode(';', $groupNames ?? ''))));
        if (empty($names)) {
            return [];
        }

        /** @var list<Group> $groups */
        $groups = $this->entityManager->getRepository(Group::class)
            ->createQueryBuilder('g')
            ->where('g.name IN (:names)')
            ->andWhere('g.deletedAt IS NULL')
            ->setParameter('names', $names)
            ->getQuery()
            ->getResult();

        $idsByName = [];
        foreach ($groups as $group) {
            $idsByName[(string) $group->getName()] = (int) $group->getId();
        }

        $missing = array_values(array_diff($names, array_keys($idsByName)));
        if (!empty($missing)) {
            throw ServiceException::withText(
                'unknown_group_name',
                'Unknown group name(s): ' . implode(', ', $missing),
                Response::HTTP_BAD_REQUEST
            );
        }

        return array_values($idsByName);
    }

    /**
     * Normalize an optional CSV cell to a trimmed string or null.
     */
    private function nullIfBlank(?string $value): ?string
    {
        $trimmed = trim($value ?? '');
        return $trimmed === '' ? null : $trimmed;
    }
}

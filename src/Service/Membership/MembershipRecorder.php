<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Membership;

use App\Service\Revision\ActorKind;
use App\Service\Revision\Kind\MembershipRevisionAdapter;
use App\Service\Revision\RevisionPart;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The one way to change the groups or the roles of a user (contract C2, F292, F294): the change is written, the
 * `membership` revision of the user records it with its door and actor, and the {@see MembershipChangeHook}s are
 * called, all inside one transaction. Every path that moves a user in or out of a group or a role goes through
 * {@see around()}: the admin screens (one user, bulk, CSV import), task jobs, registration and the command line.
 *
 * The transaction is the caller's when it has one; otherwise it is opened here, so the hooks always run before
 * the commit, and a hook that throws rolls the membership change and its revision back together.
 */
final class MembershipRecorder
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionRecorder $recorder,
        private readonly MembershipRevisionAdapter $adapter,
        private readonly MembershipChangeHooks $hooks,
    ) {
    }

    /**
     * Run a change of one user's groups and roles and record it.
     *
     * Nested in a change of the same user the inner call only runs the mutation: the outermost call records the
     * whole change once and calls the hooks once.
     *
     * @template T
     * @param string $door which door the change came through (`LookupService::DATA_REVISION_SOURCES_*`)
     * @param callable(): T $mutation changes the groups or roles (it may flush)
     * @param bool $registration the change is a registration: the hooks hear it as {@see RegistrationCompleted}
     * @param bool $interactive the change is a person's request (a visitor without an account still counts)
     * @return T whatever the mutation returned
     */
    public function around(
        int $userId,
        string $door,
        callable $mutation,
        bool $registration = false,
        bool $interactive = true,
        ?ActorKind $actorKind = null,
    ): mixed {
        $connection = $this->entityManager->getConnection();
        $ownTransaction = !$connection->isTransactionActive();
        if ($ownTransaction) {
            $connection->beginTransaction();
        }

        $scope = null;
        try {
            $scope = $this->recorder->begin($this->adapter, $userId);
            $result = $mutation();

            if (!$scope->isNested()) {
                $this->entityManager->flush();
                $version = $this->recorder->finish($scope, new RevisionWrite(
                    source: $door,
                    interactive: $interactive,
                    actorKind: $actorKind,
                    ownerUserId: $userId,
                ));
                if ($version !== null) {
                    $this->callHooks($userId, $door, $version, $scope->before ?? [], $registration);
                }
            }

            if ($ownTransaction) {
                $connection->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($scope !== null) {
                $this->recorder->abandon($scope);
            }
            if ($ownTransaction && $connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, RevisionPart> $before
     */
    private function callHooks(int $userId, string $door, int $version, array $before, bool $registration): void
    {
        $after = $this->adapter->liveState($userId);
        $ref = MembershipRevisionAdapter::refOf($userId, $version);

        // The state is keyed by the identity of its parts (`path|language`), not by the bare path.
        $groupsKey = RevisionPart::identityOf('groups', null);
        $rolesKey = RevisionPart::identityOf('roles', null);

        $groupsBefore = $this->idsOf($before[$groupsKey] ?? null);
        $groupsAfter = $this->idsOf($after[$groupsKey] ?? null);
        if ($registration) {
            $this->hooks->registered(new RegistrationCompleted($userId, $groupsAfter, $ref));

            return;
        }

        $rolesBefore = $this->idsOf($before[$rolesKey] ?? null);
        $rolesAfter = $this->idsOf($after[$rolesKey] ?? null);
        $this->hooks->changed(new MembershipChanged(
            $userId,
            array_values(array_diff($groupsAfter, $groupsBefore)),
            array_values(array_diff($groupsBefore, $groupsAfter)),
            array_values(array_diff($rolesAfter, $rolesBefore)),
            array_values(array_diff($rolesBefore, $rolesAfter)),
            $door,
            $ref,
        ));
    }

    /**
     * @return list<int>
     */
    private function idsOf(?RevisionPart $part): array
    {
        if ($part === null) {
            return [];
        }

        $decoded = json_decode($part->value, true);
        if (!is_array($decoded)) {
            return [];
        }

        $ids = [];
        foreach ($decoded as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }
}

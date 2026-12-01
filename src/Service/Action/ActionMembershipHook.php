<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Service\Core\LookupService;
use App\Service\Membership\MembershipChanged;
use App\Service\Membership\MembershipChangeHook;
use App\Service\Membership\RegistrationCompleted;

/**
 * The actions' side of the in-transaction membership hook (contracts C2, C5, C16; rule 6.2d).
 *
 * It runs inside the transaction of the membership change or of the registration, so a process that dies right after the
 * commit still has the planning job: the job is part of the same commit, and a rolled-back change leaves neither the
 * change nor the job. Per event it
 *
 *  - cancels the queued jobs of the actions that stop when the person leaves a group (`group_left` stop rule), before
 *    anything new is queued,
 *  - queues one `action_plan` job for the `group_joined`, `group_left` and `user_registered` actions that match, each pinned
 *    to the version it has now, and
 *  - asks for the in-process run after the commit (the scheduler wake stays after the commit as well, see
 *    {@see \App\Service\Core\ScheduledJobWakeSignal}).
 */
final class ActionMembershipHook implements MembershipChangeHook
{
    public function __construct(
        private readonly ActionPlanQueue $queue,
        private readonly ActionStopRuleService $stopRules,
    ) {
    }

    public function onChanged(MembershipChanged $event): void
    {
        foreach ($event->removedGroupIds as $groupId) {
            $this->stopRules->onGroupLeft($event->userId, $groupId, LookupService::TRANSACTION_BY_BY_SYSTEM);
        }

        $planJobIds = [];
        foreach ($event->addedGroupIds as $groupId) {
            $planJobIds[] = $this->queue->queueForUser(
                LookupService::ACTION_TRIGGER_TYPES_GROUP_JOINED,
                $event->userId,
                LookupService::TRANSACTION_BY_BY_SYSTEM,
                ['group_id' => $groupId, 'membership_ref' => $event->membershipRef],
            );
        }
        foreach ($event->removedGroupIds as $groupId) {
            $planJobIds[] = $this->queue->queueForUser(
                LookupService::ACTION_TRIGGER_TYPES_GROUP_LEFT,
                $event->userId,
                LookupService::TRANSACTION_BY_BY_SYSTEM,
                ['group_id' => $groupId, 'membership_ref' => $event->membershipRef],
            );
        }

        $this->queue->runAfterCommit($planJobIds, LookupService::TRANSACTION_BY_BY_SYSTEM);
    }

    public function onRegistered(RegistrationCompleted $event): void
    {
        $planJobId = $this->queue->queueForUser(
            LookupService::ACTION_TRIGGER_TYPES_USER_REGISTERED,
            $event->userId,
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            ['group_ids' => $event->groupIds, 'membership_ref' => $event->membershipRef],
        );

        $this->queue->runAfterCommit([$planJobId], LookupService::TRANSACTION_BY_BY_SYSTEM);
    }
}

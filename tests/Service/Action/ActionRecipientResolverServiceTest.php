<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Tests\Service\Action;

use App\Repository\UserRepository;
use App\Service\Action\ActionConfig;
use App\Service\Action\ActionRecipientResolverService;
use PHPUnit\Framework\TestCase;

/**
 * Covers recipient resolution: the triggering user, or the members of the selected groups, and nothing a submission
 * can change (contract C6, F344: the impersonation by validation code is gone).
 */
class ActionRecipientResolverServiceTest extends TestCase
{
    /**
     * Ensure the source user remains the recipient when no overrides apply.
     */
    public function testResolveReturnsSourceUserWhenNoOverridesApply(): void
    {
        $userRepository = $this->createStub(UserRepository::class);
        $service = new ActionRecipientResolverService($userRepository);

        $recipients = $service->resolve([], [], 42);

        $this->assertSame([42], $recipients);
    }

    /**
     * A value of the record named like the removed impersonation variable changes nothing: not the recipient, and no
     * lookup of a user by code happens.
     */
    public function testResolveIgnoresAValueThatUsedToImpersonateAUser(): void
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->expects($this->never())->method('findIdsByGroupNames');
        $userRepository->expects($this->never())->method('findIdByValidationCode');

        $service = new ActionRecipientResolverService($userRepository);
        $recipients = $service->resolve(
            [
                ActionConfig::OVERWRITE_VARIABLES => true,
                ActionConfig::SELECTED_OVERWRITE_VARIABLES => ['impersonate_user_code'],
            ],
            ['impersonate_user_code' => 'abc123'],
            42
        );

        $this->assertSame([42], $recipients);
    }

    /**
     * Target groups replace the source user by the members of the groups, each once.
     */
    public function testResolveReturnsTheMembersOfTheSelectedGroups(): void
    {
        $userRepository = $this->createMock(UserRepository::class);
        $userRepository
            ->expects($this->once())
            ->method('findIdsByGroupNames')
            ->with(['qa_group_a', 'qa_group_b'])
            ->willReturn([7, 8, 7, 0]);

        $service = new ActionRecipientResolverService($userRepository);
        $recipients = $service->resolve(
            [
                ActionConfig::TARGET_GROUPS => true,
                ActionConfig::SELECTED_TARGET_GROUPS => ['qa_group_a', '', 'qa_group_b'],
            ],
            [],
            42
        );

        $this->assertSame([7, 8], $recipients);
    }
}

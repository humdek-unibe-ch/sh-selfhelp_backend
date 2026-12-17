<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Plugin\Users;

use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Users\PluginRecordWriterInterface;
use App\Service\Auth\UserContextService;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\RoleDataAccessFactory;
use App\Tests\Support\Factories\ScheduledJobFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\Plugin\QaUsersPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Plugin `saveFor(..., prompt:)` stores `prompt_ref` only when the owner writes and is the recipient (P6-A4).
 */
final class PluginRecordWriterPromptTest extends QaKernelTestCase
{
    private const TABLE = 'qa_users_prompt';

    private PluginRecordWriterInterface $writer;
    private PluginCacheInvalidator $invalidator;
    private int $participantId;
    private int $managerId;
    private ScheduledJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->writer = $this->service(PluginRecordWriterInterface::class);
        $this->invalidator = $this->service(PluginCacheInvalidator::class);
        QaUsersPluginFixture::install($this->em, $this->invalidator);

        $users = new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class), $this->service(ClockInterface::class));
        $groups = new GroupFactory($this->em);
        $access = new RoleDataAccessFactory($this->em, $this->service(LookupService::class), $this->service(DataAccessSecurityService::class));

        $group = $groups->createGroup('qa_p6_prompt_granted');
        $role = $access->createRole('qa_p6_prompt_manager');
        $access->grantGroupAccess($role, (int) $group->getId(), DataAccessSecurityService::PERMISSION_UPDATE);

        $this->participantId = (int) $users->createUser('qa.p6.prompt.participant@tpfwb.test', 'QA Prompt Participant', [$group])->getId();
        $this->managerId = (int) $users->createUser('qa.p6.prompt.manager@tpfwb.test', 'QA Prompt Manager', roles: [$role])->getId();

        $participant = $this->em->find(User::class, $this->participantId);
        self::assertInstanceOf(User::class, $participant);
        $this->job = (new ScheduledJobFactory($this->em))->create(
            LookupService::JOB_TYPES_NOTIFICATION,
            LookupService::SCHEDULED_JOBS_STATUS_DONE,
            $participant,
            new \DateTime('now', new \DateTimeZone('UTC')),
            'qa_plugin_prompt',
            ['notification' => ['subject' => 'QA title', 'body' => 'QA body', 'url' => '/qa']],
        );
    }

    protected function tearDown(): void
    {
        $this->signInAs(null);
        QaUsersPluginFixture::forget($this->invalidator);
        parent::tearDown();
    }

    public function testOwnerRecipientSetsThePrompt(): void
    {
        $this->signInAs($this->participantId);
        $recordId = $this->writer->saveFor(
            QaUsersPluginFixture::PLUGIN_ID,
            $this->participantId,
            $this->participantId,
            self::TABLE,
            ['note' => 'after the push'],
            prompt: $this->job->getPublicId(),
        );

        self::assertSame('job:' . $this->job->getId(), $this->promptRef($recordId));
    }

    public function testManagerWriteIgnoresThePrompt(): void
    {
        $this->signInAs($this->managerId);
        $recordId = $this->writer->saveFor(
            QaUsersPluginFixture::PLUGIN_ID,
            $this->participantId,
            $this->managerId,
            self::TABLE,
            ['note' => 'manager after the push'],
            prompt: $this->job->getPublicId(),
        );

        self::assertNull($this->promptRef($recordId));
    }

    private function promptRef(int $recordId): ?string
    {
        $ref = $this->em->getConnection()->fetchOne('SELECT prompt_ref FROM data_rows WHERE id = ?', [$recordId]);

        return is_string($ref) ? $ref : null;
    }

    private function signInAs(?int $userId): void
    {
        $tokens = $this->service(TokenStorageInterface::class);
        if ($userId === null) {
            $tokens->setToken(null);
        } else {
            $user = $this->em->find(User::class, $userId);
            self::assertInstanceOf(User::class, $user);
            $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        }
        $this->service(UserContextService::class)->reset();
    }
}

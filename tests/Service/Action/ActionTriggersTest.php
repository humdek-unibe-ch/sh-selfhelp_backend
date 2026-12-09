<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\User;
use App\Service\Action\ActionTriggerScanner;
use App\Service\Action\CoreRecurringJobs;
use App\Service\CMS\Admin\AdminUserMembershipService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\Core\LookupService;
use App\Service\Membership\MembershipRecorder;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The triggers that belong to no record (contract C5, step 7, P3-A6): a person joins or leaves a group, an account is
 * registered, a person has not signed in for N days, and a time of day has come in the person's own timezone.
 *
 * Pinned behaviour: each kind plans exactly once per its rule, for the groups the action names; a repeat of the same
 * event in the same period plans nothing more; the clock decisions follow the participant's timezone and, for the inactivity
 * and the time of day, the clock the test freezes.
 */
#[PhpUnitGroup('time-sensitive')]
final class ActionTriggersTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    protected function tearDown(): void
    {
        ClockMock::withClockMock(false);
        parent::tearDown();
    }

    private function group(string $name): Group
    {
        return (new GroupFactory($this->em))->createGroup($name);
    }

    private function users(): UserFactory
    {
        return new UserFactory($this->em, $this->service(UserPasswordHasherInterface::class), $this->service(LookupService::class));
    }

    /**
     * An action of a trigger without a table, with one job that stays queued.
     *
     * @param array<string, mixed> $triggerConfig
     */
    private function triggerAction(string $name, string $trigger, array $triggerConfig): int
    {
        return (int) $this->actionWithoutTable(
            $name,
            $this->config([$this->block('qatrgblock' . substr(md5($name), 0, 8), [$this->emailJob('qatrgjob' . substr(md5($name), 0, 10))])]),
            $trigger,
            $triggerConfig,
        )->getId();
    }

    /** Run every planning job that is queued (the scheduler tick does this for the jobs a scan made). */
    private function runQueuedPlans(): int
    {
        $ran = 0;
        foreach ($this->planningJobRows() as $plan) {
            if ($plan['status'] === 'queued') {
                $this->runJob(self::coerceInt($plan['id']));
                ++$ran;
            }
        }

        return $ran;
    }

    /**
     * Run the recurring core job of a scan the way the scheduler does (one transaction, planning jobs queued in it) and say
     * how many planning jobs it queued: one per participant it triggered.
     */
    private function scanVia(string $jobType): int
    {
        $before = count($this->planningJobRows());
        $this->service(CoreRecurringJobs::class)->ensureAll();
        $jobId = $this->db()->fetchOne(
            "SELECT sj.id
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types
         INNER JOIN lookups st ON st.id = sj.id_job_status
              WHERE jt.lookup_code = :type AND st.lookup_code = 'queued'
           ORDER BY sj.id DESC LIMIT 1",
            ['type' => $jobType],
        );
        self::assertNotFalse($jobId, 'The recurring job of ' . $jobType . ' exists while an action of its trigger is live and not paused.');
        $this->runJob(self::coerceInt($jobId));

        return count($this->planningJobRows()) - $before;
    }

    private function scanInactive(): int
    {
        return $this->scanVia(LookupService::JOB_TYPES_USER_INACTIVE_SCAN);
    }

    private function scanTime(): int
    {
        return $this->scanVia(LookupService::JOB_TYPES_TIME_TRIGGER);
    }

    public function testJoiningAGroupPlansOnceForTheGroupTheActionNames(): void
    {
        $named = $this->group('qa_trg_joined_named');
        $other = $this->group('qa_trg_joined_other');
        $user = $this->participant('trg.join');
        $actionId = $this->triggerAction('qa_trg_group_joined', 'group_joined', ['group_ids' => [(int) $named->getId()]]);
        $admin = (int) $this->admin()->getId();
        $service = $this->service(AdminUserMembershipService::class);

        $service->addGroupsToUser($admin, (int) $user->getId(), [(int) $other->getId()]);
        $this->em->clear();
        self::assertSame([], $this->jobRows($actionId), 'A group the action does not name does not trigger it.');
        self::assertSame([], $this->triggerLogRows($actionId));

        $service->addGroupsToUser($admin, (int) $user->getId(), [(int) $named->getId()]);
        $this->em->clear();
        $jobs = $this->jobRows($actionId);
        self::assertCount(1, $jobs, 'Joining the named group plans the action once.');
        self::assertSame((int) $user->getId(), self::coerceInt($jobs[0]['id_subject_users']), 'The job is about the person who joined.');
        self::assertNull($jobs[0]['record_ref'], 'A group trigger has no record.');
        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs);
        self::assertSame('group_joined', $logs[0]['trigger_type']);
        self::assertTrue($this->json($logs[0]['outcome'])['planned']);

        // The same group again changes nothing, so it triggers nothing.
        $service->addGroupsToUser($admin, (int) $user->getId(), [(int) $named->getId()]);
        $this->em->clear();
        self::assertCount(1, $this->jobRows($actionId));
        self::assertCount(1, $this->triggerLogRows($actionId));
    }

    public function testLeavingAGroupPlansOnceForTheGroupTheActionNames(): void
    {
        $named = $this->group('qa_trg_left_named');
        $other = $this->group('qa_trg_left_other');
        $user = $this->participant('trg.leave', [$named, $other]);
        $actionId = $this->triggerAction('qa_trg_group_left', 'group_left', ['group_ids' => [(int) $named->getId()]]);
        $admin = (int) $this->admin()->getId();
        $service = $this->service(AdminUserMembershipService::class);

        $service->removeGroupsFromUser($admin, (int) $user->getId(), [(int) $other->getId()]);
        $this->em->clear();
        self::assertSame([], $this->jobRows($actionId), 'Leaving another group does not trigger the action.');

        $service->removeGroupsFromUser($admin, (int) $user->getId(), [(int) $named->getId()]);
        $this->em->clear();
        self::assertCount(1, $this->jobRows($actionId), 'Leaving the named group plans the action once.');
        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs);
        self::assertSame('group_left', $logs[0]['trigger_type']);
    }

    public function testRegistrationPlansOnceForTheGroupsTheAccountWasRegisteredInto(): void
    {
        $named = $this->group('qa_trg_reg_named');
        $other = $this->group('qa_trg_reg_other');
        $user = $this->participant('trg.register');
        $namedAction = $this->triggerAction('qa_trg_registered_named', 'user_registered', ['group_ids' => [(int) $named->getId()]]);
        $any = $this->triggerAction('qa_trg_registered_any', 'user_registered', []);
        $otherOnly = $this->triggerAction('qa_trg_registered_other', 'user_registered', ['group_ids' => [(int) $other->getId()]]);

        $users = $this->users();
        $this->service(MembershipRecorder::class)->around(
            (int) $user->getId(),
            LookupService::DATA_REVISION_SOURCES_ADMIN,
            function () use ($users, $user, $named): void {
                $users->addToGroup($user, $named);
            },
            registration: true,
        );
        $this->em->clear();

        self::assertCount(1, $this->jobRows($namedAction), 'The action of the group the account was registered into plans once.');
        self::assertCount(1, $this->jobRows($any), 'An action without groups reacts to every registration.');
        self::assertSame([], $this->jobRows($otherOnly), 'An action of another group does not.');
        foreach ([$namedAction, $any] as $actionId) {
            $logs = $this->triggerLogRows($actionId);
            self::assertCount(1, $logs);
            self::assertSame('user_registered', $logs[0]['trigger_type']);
        }
    }

    public function testAnInactiveParticipantTriggersOncePerPeriodOfInactivity(): void
    {
        $frozen = (new \DateTimeImmutable('2027-03-01 10:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        ClockMock::withClockMock($frozen);

        $group = $this->group('qa_trg_inactive_group');
        $user = $this->participant('trg.inactive', [$group]);
        $actionId = $this->triggerAction('qa_trg_inactive', 'user_inactive', ['inactive_days' => 7, 'group_ids' => [(int) $group->getId()]]);
        $setLogin = function (int $seconds) use ($user): void {
            $this->db()->executeStatement('UPDATE users SET last_login = :at WHERE id = :id', ['at' => gmdate('Y-m-d H:i:s', $seconds), 'id' => $user->getId()]);
        };

        // Signed in 10 days ago: inactive for more than 7 days.
        $setLogin($frozen - 10 * 86400);
        self::assertSame(1, $this->scanInactive(), 'The first scan triggers the participant.');
        self::assertSame(0, $this->scanInactive(), 'A second scan before the plan ran queues no second trigger.');
        self::assertSame(1, $this->runQueuedPlans());
        $this->em->clear();
        self::assertCount(1, $this->jobRows($actionId));
        $logs = $this->triggerLogRows($actionId);
        self::assertCount(1, $logs);
        self::assertSame('user_inactive', $logs[0]['trigger_type']);

        // Still the same period of inactivity, a day later: no second trigger.
        ClockMock::withClockMock($frozen + 86400);
        self::assertSame(0, $this->scanInactive(), 'One trigger per inactivity period.');

        // The participant signs in again (day 2) and is not inactive for 7 days: nothing.
        $setLogin($frozen + 2 * 86400);
        ClockMock::withClockMock($frozen + 5 * 86400);
        self::assertSame(0, $this->scanInactive());

        // ... and 7 days after that sign-in a new period has begun: one new trigger.
        ClockMock::withClockMock($frozen + 10 * 86400);
        self::assertSame(1, $this->scanInactive(), 'A new period of inactivity triggers again.');
        self::assertSame(1, $this->runQueuedPlans());
        $this->em->clear();
        self::assertCount(2, $this->jobRows($actionId));
        self::assertCount(2, $this->triggerLogRows($actionId));
    }

    public function testAnInactiveParticipantOutsideTheNamedGroupsIsLeftAlone(): void
    {
        $frozen = (new \DateTimeImmutable('2027-03-01 10:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        ClockMock::withClockMock($frozen);
        $named = $this->group('qa_trg_inactive_named');
        $user = $this->participant('trg.inactive.outside');
        $this->triggerAction('qa_trg_inactive_group_only', 'user_inactive', ['inactive_days' => 3, 'group_ids' => [(int) $named->getId()]]);
        $this->db()->executeStatement('UPDATE users SET last_login = :at WHERE id = :id', ['at' => gmdate('Y-m-d H:i:s', $frozen - 30 * 86400), 'id' => $user->getId()]);

        self::assertSame(0, $this->scanInactive());
    }

    private function zoneLookup(string $code): Lookup
    {
        $lookup = $this->em->getRepository(Lookup::class)->findOneBy(['typeCode' => LookupService::TIMEZONES, 'lookupCode' => $code]);
        self::assertInstanceOf(Lookup::class, $lookup, 'The timezone ' . $code . ' must be a lookup.');

        return $lookup;
    }

    private function inTimezone(User $user, string $zone): User
    {
        $user->setTimezone($this->zoneLookup($zone));
        $this->em->flush();

        return $user;
    }

    public function testATimeTriggerPlansAtTheLocalTimeOfEachMember(): void
    {
        $group = $this->group('qa_trg_time_group');
        $zurich = $this->inTimezone($this->participant('trg.time.zurich', [$group]), 'Europe/Zurich');
        $newYork = $this->inTimezone($this->participant('trg.time.newyork', [$group]), 'America/New_York');
        $outsider = $this->inTimezone($this->participant('trg.time.outsider'), 'Europe/Zurich');
        $actionId = $this->triggerAction('qa_trg_time', 'time', ['time' => ['at' => '20:00'], 'group_ids' => [(int) $group->getId()]]);

        // 18:59 UTC is 19:59 in Zurich (UTC+1 in January) and 13:59 in New York (UTC-5).
        ClockMock::withClockMock((new \DateTimeImmutable('2027-01-12 18:59:00', new \DateTimeZone('UTC')))->getTimestamp());
        self::assertSame(0, $this->scanTime(), 'It is not 20:00 anywhere yet.');

        // 19:00 UTC is 20:00 in Zurich.
        ClockMock::withClockMock((new \DateTimeImmutable('2027-01-12 19:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        self::assertSame(1, $this->scanTime(), 'Only the member for whom it is 20:00 triggers.');
        self::assertSame(0, $this->scanTime(), 'A second scan the same minute queues nothing.');
        self::assertSame(1, $this->runQueuedPlans());
        $this->em->clear();
        $jobs = $this->jobRows($actionId);
        self::assertCount(1, $jobs);
        self::assertSame((int) $zurich->getId(), self::coerceInt($jobs[0]['id_subject_users']));

        // Later the same day nothing more happens for the member who triggered.
        ClockMock::withClockMock((new \DateTimeImmutable('2027-01-12 22:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        self::assertSame(0, $this->scanTime(), 'Once per local day.');

        // 01:00 UTC the next day is 20:00 in New York (the previous local day for them) and 02:00 in Zurich.
        ClockMock::withClockMock((new \DateTimeImmutable('2027-01-13 01:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        self::assertSame(1, $this->scanTime(), 'The member in New York triggers at their own 20:00.');
        self::assertSame(1, $this->runQueuedPlans());
        $this->em->clear();
        $subjects = array_map(static fn (array $job): int => self::coerceInt($job['id_subject_users']), $this->jobRows($actionId));
        sort($subjects);
        $expected = [(int) $zurich->getId(), (int) $newYork->getId()];
        sort($expected);
        self::assertSame($expected, $subjects);
        self::assertNotContains((int) $outsider->getId(), $subjects, 'A person outside the named groups never triggers it.');

        // The next day at 19:00 UTC it is 20:00 in Zurich again: the next local day triggers again.
        ClockMock::withClockMock((new \DateTimeImmutable('2027-01-13 19:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        self::assertSame(1, $this->scanTime());
    }

    public function testAMemberWithoutATimezoneIsTriggeredInThePlatformDefault(): void
    {
        $group = $this->group('qa_trg_time_default_group');
        $user = $this->participant('trg.time.default', [$group]);
        self::assertNull($user->getTimezone(), 'This participant has no timezone of their own.');
        $this->triggerAction('qa_trg_time_default', 'time', ['time' => ['at' => '20:00'], 'group_ids' => [(int) $group->getId()]]);
        $default = $this->service(CmsPreferenceService::class)->getDefaultTimezoneCode();
        $zone = new \DateTimeZone($default);

        // The moment it is 20:00 in the platform default zone on a day in January.
        $local = new \DateTimeImmutable('2027-01-12 20:00:00', $zone);
        ClockMock::withClockMock($local->getTimestamp() - 60);
        self::assertSame(0, $this->scanTime(), 'A minute before 20:00 in the default zone nothing happens.');
        ClockMock::withClockMock($local->getTimestamp());
        self::assertSame(1, $this->scanTime(), 'At 20:00 in the default zone the member without a timezone triggers.');
    }

    public function testATimeTriggerRespectsItsDaysOfTheWeek(): void
    {
        $group = $this->group('qa_trg_time_days_group');
        $this->inTimezone($this->participant('trg.time.days', [$group]), 'Europe/Zurich');
        $this->triggerAction('qa_trg_time_days', 'time', ['time' => ['at' => '20:00', 'days_of_week' => ['monday']], 'group_ids' => [(int) $group->getId()]]);

        // Tuesday 2027-01-12, 20:00 in Zurich: not a Monday.
        ClockMock::withClockMock((new \DateTimeImmutable('2027-01-12 19:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        self::assertSame(0, $this->scanTime());

        // Monday 2027-01-11, 20:00 in Zurich.
        ClockMock::withClockMock((new \DateTimeImmutable('2027-01-11 19:00:00', new \DateTimeZone('UTC')))->getTimestamp());
        self::assertSame(1, $this->scanTime());
    }

    public function testAPausedActionIsNotScanned(): void
    {
        $frozen = (new \DateTimeImmutable('2027-03-01 10:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        ClockMock::withClockMock($frozen);
        $user = $this->participant('trg.paused');
        $actionId = $this->triggerAction('qa_trg_inactive_paused', 'user_inactive', ['inactive_days' => 1]);
        $this->db()->executeStatement('UPDATE users SET last_login = :at WHERE id = :id', ['at' => gmdate('Y-m-d H:i:s', $frozen - 5 * 86400), 'id' => $user->getId()]);
        $this->asAdmin()->pauseAction($actionId);

        // Nothing is queued for the scan while no live action of the trigger is running, and a scan that does run skips it.
        $this->service(CoreRecurringJobs::class)->ensureAll();
        self::assertSame('0', self::coerceString($this->db()->fetchOne(
            "SELECT COUNT(*) FROM scheduled_jobs sj INNER JOIN lookups jt ON jt.id = sj.id_job_types WHERE jt.lookup_code = 'user_inactive_scan'",
        )), 'A paused action needs no recurring scan.');
        self::assertSame(0, $this->service(ActionTriggerScanner::class)->scanInactive(), 'A paused action plans nothing, so there is nothing to scan.');
        self::assertSame([], $this->planningJobRows());
        self::assertSame([], $this->triggerLogRows($actionId), 'A paused action is not even logged by a scan: nothing happened.');
    }
}

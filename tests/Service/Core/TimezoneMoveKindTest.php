<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Core;

use App\Entity\Lookup;
use App\Entity\User;
use App\Service\Action\ActionConfig;
use App\Service\Auth\ProfileService;
use App\Service\Core\LookupService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;

/**
 * A person who moves to another timezone (contract C5, step 14, F104; P3-A11): a job planned for 07:00 local time follows
 * them and is still at 07:00 in the new place; a job planned "after 2 hours" is an instant and keeps it. The kind of
 * schedule is stored on the job when it is planned, so the move needs no guess.
 */
final class TimezoneMoveKindTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    public function testAMoveChangesTheSevenOClockJobAndNotTheJobAfterTwoHours(): void
    {
        $user = $this->participantIn('move.kind', 'Europe/Zurich');
        $userId = (int) $user->getId();
        $actionId = (int) $this->action('qa_move_kind', $this->config([
            $this->block('qamoveblock0001', [
                $this->emailJob('qamovemorning01', 'Morning', 'Good morning', [
                    ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_AFTER_PERIOD,
                    ActionConfig::SEND_AFTER => 1,
                    ActionConfig::SEND_AFTER_TYPE => LookupService::TIME_PERIOD_DAYS,
                    ActionConfig::SEND_ON_DAY_AT => '07:00',
                ]),
                $this->emailJob('qamovelater0001', 'Later', 'Two hours later', self::afterHours(2)),
            ]),
        ]))->getId();
        $this->saveRecord($userId);

        $jobs = [];
        foreach ($this->jobRows($actionId, 'queued') as $row) {
            $jobs[self::asString($row['description'])] = $row;
        }
        self::assertCount(2, $jobs);
        $morning = $jobs['qa_job_qamovemorning01'];
        $later = $jobs['qa_job_qamovelater0001'];
        $morningBefore = self::asString($morning['date_to_be_executed']);
        $laterBefore = self::asString($later['date_to_be_executed']);
        self::assertSame('07:00', (new \DateTimeImmutable($morningBefore, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('H:i'), 'The job is planned for 07:00 in Zurich.');
        self::assertSame('wall_clock', $this->scheduleOf($morning)['kind'] ?? null);
        self::assertSame('relative', $this->scheduleOf($later)['kind'] ?? null);

        $newYork = $this->em->getRepository(Lookup::class)->findOneBy(['typeCode' => LookupService::TIMEZONES, 'lookupCode' => 'America/New_York']);
        self::assertInstanceOf(Lookup::class, $newYork);
        $managed = $this->em->find(User::class, $userId);
        self::assertInstanceOf(User::class, $managed);
        $this->service(ProfileService::class)->updateTimezone($managed, (int) $newYork->getId());
        $this->em->clear();

        $after = [];
        foreach ($this->jobRows($actionId, 'queued') as $row) {
            $after[self::asString($row['description'])] = $row;
        }
        $morningAfter = self::asString($after['qa_job_qamovemorning01']['date_to_be_executed']);
        self::assertNotSame($morningBefore, $morningAfter, 'The 07:00 job moved with the person.');
        self::assertSame('07:00', (new \DateTimeImmutable($morningAfter, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('America/New_York'))->format('H:i'), 'It is 07:00 in New York now.');
        self::assertSame($laterBefore, self::asString($after['qa_job_qamovelater0001']['date_to_be_executed']), 'The job after two hours keeps its instant.');
        self::assertSame('wall_clock', $this->scheduleOf($after['qa_job_qamovemorning01'])['kind'] ?? null, 'A moved job keeps the kind it was planned with.');
        self::assertSame('America/New_York', $this->scheduleOf($after['qa_job_qamovemorning01'])['timezone'] ?? null);
        self::assertSame('Europe/Zurich', $this->scheduleOf($after['qa_job_qamovelater0001'])['timezone'] ?? null, 'The relative job was not touched at all.');
    }

    /**
     * @param array<string, mixed> $jobRow
     *
     * @return array<string, mixed>
     */
    private function scheduleOf(array $jobRow): array
    {
        $schedule = $this->json($jobRow['config'])['schedule'] ?? null;
        self::assertIsArray($schedule);
        $result = [];
        foreach ($schedule as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}

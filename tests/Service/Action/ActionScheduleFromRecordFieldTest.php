<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Service\Action\ActionConfig;
use App\Service\Action\ActionScheduleException;
use App\Service\Core\LookupService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;

/**
 * A job dated from a field of the record (contract C5, step 10, P3-A8): "2 days before at 09:00" is read in the
 * recipient's timezone, a calendar step keeps the local time across a change of daylight saving, hours are elapsed time,
 * and a record without a usable date plans nothing and asks a person to look (C13).
 *
 * Dates are in 2099 so that no job is ever due while the plan runs, whatever day the test runs on.
 */
final class ActionScheduleFromRecordFieldTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    /** @return array<string, mixed> */
    private static function fromField(int $amount, string $unit, string $direction, string $at = ''): array
    {
        return [
            ActionConfig::JOB_SCHEDULE_TYPES => LookupService::ACTION_SCHEDULE_TYPES_FROM_RECORD_FIELD,
            ActionConfig::FIELD_KEY => 'qa_visit_date',
            ActionConfig::OFFSET_AMOUNT => $amount,
            ActionConfig::OFFSET_UNIT => $unit,
            ActionConfig::DIRECTION => $direction,
            ActionConfig::AT_TIME => $at,
        ];
    }

    /** @param array<string, mixed> $schedule */
    private function visitAction(string $name, array $schedule): int
    {
        return (int) $this->action($name, $this->config([
            $this->block('qavisitblock01', [$this->emailJob('qavisitjob0001', 'Visit', 'Your visit', $schedule)]),
        ]))->getId();
    }

    /** @return array<string, mixed> the only job of the action */
    private function onlyJob(int $actionId): array
    {
        $jobs = $this->jobRows($actionId);
        self::assertCount(1, $jobs);

        return $jobs[0];
    }

    private function wallClockFlagOf(mixed $config): bool
    {
        $schedule = $this->json($config)['schedule'] ?? null;
        self::assertIsArray($schedule, 'The job stores the schedule it was planned with.');

        return ($schedule['wall_clock'] ?? false) === true;
    }

    public function testTwoDaysBeforeAtNineIsLocalTimeOfEachRecipient(): void
    {
        $actionId = $this->visitAction('qa_visit_two_days', self::fromField(2, 'days', 'before', '09:00'));
        $zurich = $this->participantIn('visit.zurich', 'Europe/Zurich');
        $newYork = $this->participantIn('visit.newyork', 'America/New_York');

        $this->saveRecord($zurich, ['qa_visit_date' => '2099-12-24']);
        $this->saveRecord($newYork, ['qa_visit_date' => '2099-12-24']);

        $byUser = [];
        foreach ($this->jobRows($actionId) as $job) {
            $byUser[self::coerceInt($job['id_users'])] = $job;
        }
        self::assertCount(2, $byUser);
        $zurichJob = $byUser[(int) $zurich->getId()];
        $newYorkJob = $byUser[(int) $newYork->getId()];
        self::assertSame('2099-12-22 08:00:00', $zurichJob['date_to_be_executed'], '09:00 on 22 December in Zurich (UTC+1) is 08:00 UTC.');
        self::assertSame('2099-12-22 14:00:00', $newYorkJob['date_to_be_executed'], '09:00 on 22 December in New York (UTC-5) is 14:00 UTC.');
        self::assertTrue($this->wallClockFlagOf($zurichJob['config']), 'A date moved by days follows the person to a new timezone.');
        self::assertSame('queued', $zurichJob['status']);
    }

    public function testADateAfterTheFieldAndWithoutATimeKeepsTheLocalMidnight(): void
    {
        $actionId = $this->visitAction('qa_visit_after_days', self::fromField(3, 'days', 'after'));
        $zurich = $this->participantIn('visit.after', 'Europe/Zurich');

        $this->saveRecord($zurich, ['qa_visit_date' => '2099-12-24']);

        self::assertSame('2099-12-26 23:00:00', $this->onlyJob($actionId)['date_to_be_executed'], '27 December 00:00 in Zurich is 26 December 23:00 UTC.');
    }

    public function testHoursAreElapsedTimeFromTheMomentOfTheRecord(): void
    {
        $actionId = $this->visitAction('qa_visit_hours', self::fromField(1, 'hours', 'before'));
        $zurich = $this->participantIn('visit.hours', 'Europe/Zurich');

        $this->saveRecord($zurich, ['qa_visit_date' => '2099-12-24 18:30:00']);

        $job = $this->onlyJob($actionId);
        self::assertSame('2099-12-24 16:30:00', $job['date_to_be_executed'], 'A date without a zone is read in the recipient timezone: 18:30 in Zurich, an hour before.');
        self::assertFalse($this->wallClockFlagOf($job['config']), 'Hours are an instant: they do not follow the person to a new timezone.');
    }

    public function testADateWithAnOffsetNamesAnInstantForEveryRecipient(): void
    {
        $actionId = $this->visitAction('qa_visit_instant', self::fromField(2, 'hours', 'after'));
        $zurich = $this->participantIn('visit.instant.zurich', 'Europe/Zurich');
        $newYork = $this->participantIn('visit.instant.newyork', 'America/New_York');

        $this->saveRecord($zurich, ['qa_visit_date' => '2099-12-24T10:00:00Z']);
        $this->saveRecord($newYork, ['qa_visit_date' => '2099-12-24T10:00:00Z']);

        foreach ($this->jobRows($actionId) as $job) {
            self::assertSame('2099-12-24 12:00:00', $job['date_to_be_executed'], 'The same instant for everyone.');
        }
    }

    public function testACalendarStepKeepsTheLocalTimeAcrossDaylightSaving(): void
    {
        $zone = new \DateTimeZone('Europe/Zurich');
        $transitions = $zone->getTransitions((new \DateTimeImmutable('2099-03-11', $zone))->getTimestamp(), (new \DateTimeImmutable('2099-04-10', $zone))->getTimestamp());
        self::assertGreaterThan(1, count($transitions), 'Zurich changes to summer time between these dates (the precondition of this test).');

        $actionId = $this->visitAction('qa_visit_dst', self::fromField(30, 'days', 'before', '09:00'));
        $zurich = $this->participantIn('visit.dst', 'Europe/Zurich');

        $this->saveRecord($zurich, ['qa_visit_date' => '2099-04-10']);

        self::assertSame('2099-03-11 08:00:00', $this->onlyJob($actionId)['date_to_be_executed'], '09:00 on 11 March is winter time (UTC+1): 08:00 UTC, though 10 April is summer time.');
    }

    public function testARecordWithoutTheDatePlansNothingAndAsksAPersonToLookUntilALaterRecordGoesThrough(): void
    {
        $actionId = $this->visitAction('qa_visit_missing', self::fromField(2, 'days', 'before', '09:00'));
        $user = $this->participantIn('visit.missing', 'Europe/Zurich');

        $this->saveRecord($user);

        self::assertSame([], $this->jobRows($actionId), 'No date, no job.');
        $outcome = $this->json($this->triggerLogRows($actionId)[0]['outcome']);
        self::assertFalse($outcome['planned']);
        self::assertSame(ActionScheduleException::MISSING_RECORD_DATE, $outcome['reason']);
        $items = $this->attentionRows($actionId);
        self::assertCount(1, $items);
        self::assertSame('missing_record_date', $items[0]['kind']);
        self::assertNull($items[0]['resolved_at'], 'The item is open.');
        self::assertSame((int) $user->getId(), self::coerceInt($items[0]['id_users']));

        $this->saveRecord($user, ['qa_visit_date' => '2099-12-24']);

        self::assertCount(1, $this->jobRows($actionId), 'The later record plans its job.');
        $items = $this->attentionRows($actionId);
        self::assertCount(1, $items, 'The same cause is the same item.');
        self::assertNotNull($items[0]['resolved_at'], 'It closes by itself when a plan for the same participant goes through.');
        self::assertSame('auto', $items[0]['resolution']);
    }

    public function testAValueThatIsNotADateIsReportedAsInvalid(): void
    {
        $actionId = $this->visitAction('qa_visit_invalid', self::fromField(1, 'days', 'before', '09:00'));
        $user = $this->participantIn('visit.invalid', 'Europe/Zurich');

        $this->saveRecord($user, ['qa_visit_date' => 'next friday']);

        self::assertSame([], $this->jobRows($actionId));
        $outcome = $this->json($this->triggerLogRows($actionId)[0]['outcome']);
        self::assertSame(ActionScheduleException::INVALID_RECORD_DATE, $outcome['reason']);
        $items = $this->attentionRows($actionId);
        self::assertCount(1, $items);
        self::assertSame('missing_record_date', $items[0]['kind']);
        self::assertSame(ActionScheduleException::INVALID_RECORD_DATE, $this->json($items[0]['detail'])['reason'] ?? null, 'The item says which of the two problems it is.');
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Repository\LookupCodeSql;
use App\Service\CMS\Admin\Timeline\JobTimelineSource;
use App\Service\CMS\Admin\Timeline\RecordTimelineSource;
use App\Service\CMS\Admin\Timeline\TriggerTimelineSource;
use App\Service\Core\LookupService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\InteractsWithTimeline;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;

/**
 * The timeline of a participant (contract C7, P4-A3): what happened to and around one person, newest first, in one list.
 *
 * Pinned behaviour: the story of a seeded participant (two records, one entered on behalf; a job that was sent, a reminder,
 * a job that was skipped and an action that planned nothing; a group change) comes back in order with the chains between
 * the events; the caller sees each line by what they may read (a record by the grant on its table, an automation line by
 * the permission to read scheduled jobs); a caller with no read on the participant's groups gets 404, the same answer as
 * for a user that does not exist; the cursor continues a page without repeating or losing an event, even when events
 * share a second; the window (`from`, `to`, `kinds`, `limit`) is read strictly.
 *
 * @phpstan-import-type TimelineWorld from InteractsWithTimeline
 */
#[PhpUnitGroup('security')]
final class AdminUserTimelineTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithFormLists;
    use InteractsWithTimeline;
    use PermissionMatrixProvider;

    private const SCHEMA = 'responses/admin/users/user_timeline';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    // -- the story ------------------------------------------------------------------------------------------------------

    public function testTheStoryOfAParticipantComesBackInOrderWithItsChains(): void
    {
        $story = $this->story($this->timelineWorld('qa_tl_story'));
        $world = $story['world'];
        $admin = $this->loginAsQaAdmin();

        $envelope = $this->timelineRequest($admin, (int) $world['participant']->getId());
        $this->assertLastResponseMatchesSchema(self::SCHEMA);

        self::assertSame($story['order'], $this->timelineIds($envelope), 'Newest first, every event of the story once.');
        self::assertNull($this->timelineNextCursor($envelope), 'The whole story fits on the page.');
        $subject = self::asArray($this->assertEnvelopeSuccess($envelope)['subject'] ?? null);
        self::assertSame((int) $world['participant']->getId(), $subject['user_id'] ?? null);
        self::assertSame('Pat Participant', $subject['label'] ?? null);

        $times = [];
        foreach ($this->timelineEvents($envelope) as $event) {
            self::assertTrue($event['visible'] ?? null, 'The superuser reads everything.');
            $times[self::asString($event['id'] ?? null)] = $event['at'] ?? null;
        }
        $ids = $story['ids'];
        self::assertSame(
            [
                $ids['membership'] => '2026-03-01T10:40:00+00:00',
                $ids['skipped2'] => '2026-03-01T10:25:00+00:00',
                $ids['skip'] => '2026-03-01T10:20:30+00:00',
                $ids['planned2'] => '2026-03-01T10:20:02+00:00',
                $ids['record2'] => '2026-03-01T10:20:00+00:00',
                $ids['plannedReminder'] => '2026-03-01T10:10:00+00:00',
                $ids['sent1'] => '2026-03-01T10:00:30+00:00',
                $ids['planned1'] => '2026-03-01T10:00:02+00:00',
                $ids['record1'] => '2026-03-01T10:00:00+00:00',
            ],
            $times,
            'Each event is at the moment it happened: a job is planned when it was made and ends when it ended (UTC, ISO 8601).',
        );
    }

    public function testTheChainsRunFromTheRecordToItsJobsAndTheirEnds(): void
    {
        $story = $this->story($this->timelineWorld('qa_tl_chain'));
        $envelope = $this->timelineRequest($this->loginAsQaAdmin(), (int) $story['world']['participant']->getId());
        $ids = $story['ids'];

        $first = $this->timelineEvent($envelope, $ids['record1']);
        self::assertSame(['causes' => [$ids['planned1']]], $this->timelineLinks($first), 'A record names the jobs it planned; a reminder belongs to its job.');

        $second = $this->timelineEvent($envelope, $ids['record2']);
        self::assertSame(
            ['causes' => [$ids['skip'], $ids['planned2']]],
            $this->timelineLinks($second),
            'A record names what it caused: the action that planned nothing, then the job.',
        );

        self::assertSame(
            ['caused_by' => $ids['record1'], 'causes' => [$ids['plannedReminder']]],
            $this->timelineLinks($this->timelineEvent($envelope, $ids['planned1'])),
            'A job is caused by its record and causes its reminders.',
        );
        self::assertSame(['caused_by' => $ids['planned1']], $this->timelineLinks($this->timelineEvent($envelope, $ids['sent1'])), 'The end of a job points at its planning.');
        self::assertSame(['caused_by' => $ids['planned1']], $this->timelineLinks($this->timelineEvent($envelope, $ids['plannedReminder'])), 'A reminder is caused by its parent job.');
        self::assertSame(['caused_by' => $ids['record2']], $this->timelineLinks($this->timelineEvent($envelope, $ids['planned2'])));
        self::assertSame(['caused_by' => $ids['planned2']], $this->timelineLinks($this->timelineEvent($envelope, $ids['skipped2'])));
        self::assertSame(['caused_by' => $ids['record2']], $this->timelineLinks($this->timelineEvent($envelope, $ids['skip'])), 'An action that planned nothing is caused by the record that fired it.');
        self::assertSame([], $this->timelineLinks($this->timelineEvent($envelope, $ids['membership'])), 'A group change stands alone.');
    }

    public function testEveryEventSaysWhatHappenedWhoDidItAndWhatItIsAbout(): void
    {
        $story = $this->story($this->timelineWorld('qa_tl_detail'));
        $world = $story['world'];
        $ids = $story['ids'];
        $envelope = $this->timelineRequest($this->loginAsQaAdmin(), (int) $world['participant']->getId());

        $own = $this->timelineEvent($envelope, $ids['record1']);
        self::assertSame('record_saved', $own['kind'] ?? null);
        self::assertSame(['user_id' => (int) $world['participant']->getId(), 'label' => 'Pat Participant', 'kind' => 'user'], $own['actor'] ?? null);
        self::assertSame($story['recordRefs'][0], self::asArray($own['refs'] ?? null)['record_ref'] ?? null);
        self::assertSame($world['tableId'], self::asArray($own['refs'] ?? null)['table_id'] ?? null);
        $ownDetail = self::asArray($own['detail'] ?? null);
        self::assertSame(1, $ownDetail['version'] ?? null);
        self::assertSame('create', $ownDetail['operation'] ?? null);
        self::assertFalse($ownDetail['entered_on_behalf'] ?? null);

        $behalf = $this->timelineEvent($envelope, $ids['record2']);
        self::assertSame(
            ['user_id' => (int) $world['interviewer']->getId(), 'label' => 'Ivy Interviewer', 'kind' => 'on_behalf'],
            $behalf['actor'] ?? null,
            'The actor of an entry on behalf is the person who made it.',
        );
        $behalfDetail = self::asArray($behalf['detail'] ?? null);
        self::assertTrue($behalfDetail['entered_on_behalf'] ?? null);
        self::assertSame(
            ['user_id' => (int) $world['participant']->getId(), 'label' => 'Pat Participant'],
            $behalfDetail['owner'] ?? null,
            'The owner of the record is the participant.',
        );
        self::assertStringContainsString('entered on behalf', self::asString($behalf['title'] ?? null));

        $planned = $this->timelineEvent($envelope, $ids['planned1']);
        self::assertSame('job_planned', $planned['kind'] ?? null);
        self::assertSame('system', self::asArray($planned['actor'] ?? null)['kind'] ?? null, 'The platform plans a job.');
        self::assertSame('Planned the email "Thanks for your entry"', $planned['title'] ?? null);
        $plannedRefs = self::asArray($planned['refs'] ?? null);
        self::assertSame($story['jobs']['first'], $plannedRefs['job_id'] ?? null);
        self::assertSame($story['recordRefs'][0], $plannedRefs['record_ref'] ?? null);
        self::assertSame(sprintf('action:%d@v1', $story['actionId']), $plannedRefs['action_ref'] ?? null);

        $sent = $this->timelineEvent($envelope, $ids['sent1']);
        self::assertSame('job_sent', $sent['kind'] ?? null);
        self::assertSame('job', self::asArray($sent['actor'] ?? null)['kind'] ?? null, 'A job ends itself.');
        self::assertSame('Sent the email "Thanks for your entry"', $sent['title'] ?? null);

        $reminder = $this->timelineEvent($envelope, $ids['plannedReminder']);
        self::assertStringStartsWith('Planned the email reminder', self::asString($reminder['title'] ?? null));
        self::assertTrue(self::asArray(self::asArray($reminder['detail'] ?? null)['job'] ?? null)['reminder'] ?? null);

        $skippedJob = $this->timelineEvent($envelope, $ids['skipped2']);
        self::assertSame('job_skipped', $skippedJob['kind'] ?? null);
        self::assertStringContainsString('(condition false)', self::asString($skippedJob['title'] ?? null), 'A skipped job says why.');

        $skip = $this->timelineEvent($envelope, $ids['skip']);
        self::assertSame('trigger_skipped', $skip['kind'] ?? null);
        self::assertSame('The action "qa_tl_thanks" planned nothing: its condition was not met', $skip['title'] ?? null);
        self::assertSame($story['skipId'], self::asArray($skip['refs'] ?? null)['trigger_log_id'] ?? null);

        $membership = $this->timelineEvent($envelope, $ids['membership']);
        self::assertSame('group_joined', $membership['kind'] ?? null);
        self::assertSame(sprintf('Joined the group "%s"', $world['elsewhere']->getName()), $membership['title'] ?? null);
        self::assertSame((int) $world['elsewhere']->getId(), self::asArray($membership['refs'] ?? null)['group_id'] ?? null);
        self::assertSame('user', self::asArray($membership['actor'] ?? null)['kind'] ?? null, 'An administrator made the change.');
    }

    public function testAnInterviewersTimelineShowsTheRecordsTheyEnteredForOthers(): void
    {
        $story = $this->story($this->timelineWorld('qa_tl_actor'));
        $world = $story['world'];

        $envelope = $this->timelineRequest($this->loginAsQaAdmin(), (int) $world['interviewer']->getId());

        self::assertSame([$story['ids']['record2']], $this->timelineIds($envelope), 'Their only event is the entry they made on behalf; the jobs it planned are the participant\'s.');
        $event = $this->timelineEvent($envelope, $story['ids']['record2']);
        self::assertSame('on_behalf', self::asArray($event['actor'] ?? null)['kind'] ?? null);
        self::assertStringContainsString('entered for Pat Participant', self::asString($event['title'] ?? null), 'The line says for whom.');
    }

    public function testARecordEventNamesTheContentAndPageItWasWrittenUnder(): void
    {
        $world = $this->timelineWorld('qa_tl_refs');
        $record = $this->timelineSubmit($this->loginAs((string) $world['participant']->getEmail()), $world, 'with refs');
        $this->db->executeStatement(
            "UPDATE revisions SET content_ref = 'res:qa_plugin_type:7@v2', page_ref = 'page:3@v3' WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND item_id = :id",
            ['id' => $record],
        );

        $envelope = $this->timelineRequest($this->loginAsQaAdmin(), (int) $world['participant']->getId());

        $detail = self::asArray($this->timelineEvent($envelope, sprintf('record:%d@v1', $record))['detail'] ?? null);
        self::assertSame('res:qa_plugin_type:7@v2', $detail['content_ref'] ?? null);
        self::assertSame('page:3@v3', $detail['page_ref'] ?? null);
    }

    public function testExcludingARecordFromTheAnalysisAndIncludingItAgainAreEvents(): void
    {
        $world = $this->timelineWorld('qa_tl_exclude');
        $token = $this->loginAs((string) $world['participant']->getEmail());
        $record = $this->timelineSubmit($token, $world, 'to exclude');
        $this->timelineStampRecord($record, '2026-03-01 08:00:00');
        $this->writeRecordRevision($record, 2, LookupService::DATA_REVISION_OPERATIONS_EXCLUDE, '2026-03-01 08:10:00', 'wrong participant');
        $this->writeRecordRevision($record, 3, LookupService::DATA_REVISION_OPERATIONS_INCLUDE, '2026-03-01 08:20:00', 'it was right');

        $envelope = $this->timelineRequest($this->loginAsQaAdmin(), (int) $world['participant']->getId());

        self::assertSame(
            [sprintf('record:%d@v3', $record), sprintf('record:%d@v2', $record), sprintf('record:%d@v1', $record)],
            $this->timelineIds($envelope),
        );
        $excluded = $this->timelineEvent($envelope, sprintf('record:%d@v2', $record));
        self::assertSame('record_excluded', $excluded['kind'] ?? null);
        self::assertSame('wrong participant', self::asArray($excluded['detail'] ?? null)['reason'] ?? null);
        self::assertSame('record_included', $this->timelineEvent($envelope, sprintf('record:%d@v3', $record))['kind'] ?? null);

        $onlyExclusions = $this->timelineIds($this->timelineRequest($this->loginAsQaAdmin(), (int) $world['participant']->getId(), 'kinds=record_excluded'));
        self::assertSame([sprintf('record:%d@v2', $record)], $onlyExclusions);
    }

    // -- who sees what --------------------------------------------------------------------------------------------------

    public function testACallerWithoutReadOnTheTableOfARecordSeesANeutralLine(): void
    {
        $world = $this->timelineWorld('qa_tl_no_table');
        $caller = $this->timelineStaff('qa_tl_no_table_caller', $world, table: false);
        $story = $this->story($world);

        $envelope = $this->timelineRequest($this->loginAs($caller), (int) $world['participant']->getId());
        $this->assertLastResponseMatchesSchema(self::SCHEMA);

        self::assertSame($story['order'], $this->timelineIds($envelope), 'The line is still there, in its place.');
        foreach (['record1', 'record2'] as $name) {
            $this->assertNeutral($this->timelineEvent($envelope, $story['ids'][$name]), RecordTimelineSource::NEUTRAL_TITLE);
        }

        $planned = $this->timelineEvent($envelope, $story['ids']['planned1']);
        self::assertTrue($planned['visible'] ?? null, 'The job is readable: the caller may read scheduled jobs.');
        self::assertSame('Planned the email "Thanks for your entry"', $planned['title'] ?? null);
    }

    public function testACallerWithoutThePermissionToReadJobsSeesNoJobTexts(): void
    {
        $world = $this->timelineWorld('qa_tl_no_jobs');
        $caller = $this->timelineStaff('qa_tl_no_jobs_caller', $world, jobs: false);
        $story = $this->story($world);

        $envelope = $this->timelineRequest($this->loginAs($caller), (int) $world['participant']->getId());
        $this->assertLastResponseMatchesSchema(self::SCHEMA);

        self::assertSame($story['order'], $this->timelineIds($envelope));
        foreach (['planned1', 'sent1', 'plannedReminder', 'planned2', 'skipped2'] as $name) {
            $this->assertNeutral($this->timelineEvent($envelope, $story['ids'][$name]), JobTimelineSource::NEUTRAL_TITLE);
        }
        $this->assertNeutral($this->timelineEvent($envelope, $story['ids']['skip']), TriggerTimelineSource::NEUTRAL_TITLE);

        $record = $this->timelineEvent($envelope, $story['ids']['record2']);
        self::assertTrue($record['visible'] ?? null, 'The records and the group change are not automation.');
        self::assertSame([], $this->timelineLinks($record), 'The chains are the automation: without the right to read it there are none.');
        self::assertTrue($this->timelineEvent($envelope, $story['ids']['membership'])['visible'] ?? null);
        $this->assertNoText($envelope, 'Thanks for your entry', 'qa_tl_thanks', 'condition');
    }

    public function testACallerWithNoReadOnTheParticipantsGroupsGetsNotFound(): void
    {
        $world = $this->timelineWorld('qa_tl_no_group');
        $caller = $this->timelineStaff('qa_tl_no_group_caller', $world, group: false);
        $this->story($world);
        $token = $this->loginAs($caller);

        $refused = $this->timelineRequest($token, (int) $world['participant']->getId());
        $missing = $this->timelineRequest($token, 99_999_999);

        self::assertSame(404, $refused['status'] ?? null, json_encode($refused, JSON_THROW_ON_ERROR));
        self::assertSame(404, $missing['status'] ?? null);
        self::assertSame($missing['message'] ?? null, $refused['message'] ?? null, 'The answer does not tell whether the user exists.');
        self::assertSame($missing['error'] ?? null, $refused['error'] ?? null);
        self::assertNull($refused['data'] ?? null, 'Nothing of the timeline leaks.');
    }

    public function testReadOnTheGroupIsEnoughAndTheSuperuserMayAlwaysRead(): void
    {
        $world = $this->timelineWorld('qa_tl_group_read');
        $caller = $this->timelineStaff('qa_tl_group_read_caller', $world);
        $story = $this->story($world);

        self::assertSame($story['order'], $this->timelineIds($this->timelineRequest($this->loginAs($caller), (int) $world['participant']->getId())));
        self::assertSame(200, $this->timelineRequest($this->loginAsQaAdmin(), (int) $world['participant']->getId())['status'] ?? null);
    }

    public function testThePermissionMatrixOfTheRoute(): void
    {
        $uri = sprintf('/cms-api/v1/admin/users/%d/timeline', $this->userId(QaBaselineFixture::QA_USER_EMAIL));

        $this->assertAdminOnlyMatrix('GET', $uri);
    }

    // -- the header -----------------------------------------------------------------------------------------------------

    public function testATestParticipantsHeaderShowsTheFlagAndTheClockOffset(): void
    {
        $world = $this->timelineWorld('qa_tl_test_user');
        $id = (int) $world['participant']->getId();
        $admin = $this->loginAsQaAdmin();

        $real = $this->assertEnvelopeSuccess($this->timelineRequest($admin, $id));
        self::assertSame(['user_id' => $id, 'label' => 'Pat Participant', 'is_test' => false, 'test_clock_offset_seconds' => 0], $real['subject'] ?? null);

        $this->db->executeStatement('UPDATE users SET is_test = 1, test_clock_offset_seconds = 604800 WHERE id = :id', ['id' => $id]);
        $test = $this->assertEnvelopeSuccess($this->timelineRequest($admin, $id));
        self::assertSame(['user_id' => $id, 'label' => 'Pat Participant', 'is_test' => true, 'test_clock_offset_seconds' => 604800], $test['subject'] ?? null);

        // An offset left behind on a participant who is not a test participant means nothing.
        $this->db->executeStatement('UPDATE users SET is_test = 0 WHERE id = :id', ['id' => $id]);
        $again = $this->assertEnvelopeSuccess($this->timelineRequest($admin, $id));
        self::assertSame(['user_id' => $id, 'label' => 'Pat Participant', 'is_test' => false, 'test_clock_offset_seconds' => 0], $again['subject'] ?? null);
    }

    public function testAnEmptyTimelineIsAnEmptyList(): void
    {
        $world = $this->timelineWorld('qa_tl_empty');

        $envelope = $this->timelineRequest($this->loginAsQaAdmin(), (int) $world['participant']->getId());
        $this->assertLastResponseMatchesSchema(self::SCHEMA);

        self::assertSame([], $this->timelineEvents($envelope));
        self::assertNull($this->timelineNextCursor($envelope));
    }

    // -- paging and the window ------------------------------------------------------------------------------------------

    public function testTheCursorContinuesWithoutRepeatingOrLosingAnEvent(): void
    {
        $story = $this->story($this->timelineWorld('qa_tl_paging'));
        $id = (int) $story['world']['participant']->getId();
        $admin = $this->loginAsQaAdmin();

        foreach ([1, 2, 4] as $size) {
            self::assertSame($story['order'], $this->walk($admin, $id, $size), sprintf('Pages of %d put the story together again.', $size));
        }

        $page = $this->timelineRequest($admin, $id, 'limit=9');
        self::assertCount(9, $this->timelineEvents($page));
        self::assertNull($this->timelineNextCursor($page), 'A page that holds the rest has no cursor.');

        $short = $this->timelineRequest($admin, $id, 'limit=8');
        self::assertCount(8, $this->timelineEvents($short));
        $cursor = $this->timelineNextCursor($short);
        self::assertNotNull($cursor, 'One event is left: there is a cursor.');
        self::assertSame([$story['order'][8]], $this->timelineIds($this->timelineRequest($admin, $id, 'limit=8&cursor=' . rawurlencode($cursor))));
    }

    public function testEventsOfTheSameSecondKeepTheirOrderAcrossPages(): void
    {
        $world = $this->timelineWorld('qa_tl_ties');
        $user = $world['participant'];
        $moment = '2026-03-02 09:00:00';
        $record = $this->timelineSubmit($this->loginAs((string) $user->getEmail()), $world, 'tie');
        $this->timelineStampRecord($record, $moment);
        $actionId = (int) $this->timelineAction($world, 'qa_tl_ties_action')->getId();
        $done = $this->timelineStatus(LookupService::SCHEDULED_JOBS_STATUS_DONE);
        for ($i = 0; $i < 6; ++$i) {
            $this->timelineJob($user, $moment, $i < 3 ? ['id_job_status' => $done, 'date_executed' => $moment, 'id_actions' => $actionId] : ['id_actions' => $actionId]);
        }
        $this->timelineSkip($actionId, $user, $moment, null);
        $this->timelineSkip($actionId, $user, $moment, null, 'stopped');

        $admin = $this->loginAsQaAdmin();
        $everything = $this->timelineIds($this->timelineRequest($admin, (int) $user->getId()));
        self::assertCount(12, $everything, '1 record, 6 planned, 3 sent, 2 skips');
        self::assertCount(12, array_unique($everything), 'Every event has its own id.');

        foreach ([1, 2, 3, 5] as $size) {
            self::assertSame($everything, $this->walk($admin, (int) $user->getId(), $size), sprintf('Pages of %d across a single second.', $size));
        }
    }

    public function testTheKindsFilterAndTheTimeRangeNarrowTheStory(): void
    {
        $story = $this->story($this->timelineWorld('qa_tl_filter'));
        $id = (int) $story['world']['participant']->getId();
        $admin = $this->loginAsQaAdmin();
        $ids = $story['ids'];

        self::assertSame([$ids['record2'], $ids['record1']], $this->timelineIds($this->timelineRequest($admin, $id, 'kinds=record_saved')));
        self::assertSame(
            [$ids['planned2'], $ids['plannedReminder'], $ids['planned1']],
            $this->timelineIds($this->timelineRequest($admin, $id, 'kinds=job_planned')),
        );
        self::assertSame(
            [$ids['skipped2'], $ids['sent1']],
            $this->timelineIds($this->timelineRequest($admin, $id, 'kinds=job_sent,job_skipped')),
            'Several kinds, separated by commas.',
        );
        self::assertSame([$ids['membership']], $this->timelineIds($this->timelineRequest($admin, $id, 'kinds=group_joined')));
        self::assertSame([$ids['skip']], $this->timelineIds($this->timelineRequest($admin, $id, 'kinds=trigger_skipped')));

        // `to` is the last second shown, `from` the first.
        self::assertSame(
            [$ids['skipped2'], $ids['skip'], $ids['planned2'], $ids['record2']],
            $this->timelineIds($this->timelineRequest($admin, $id, 'from=2026-03-01T10:20:00Z&to=2026-03-01T10:25:00Z')),
        );
        self::assertSame($story['order'], $this->timelineIds($this->timelineRequest($admin, $id, 'from=2026-03-01&to=2026-03-01')), 'A date alone is the whole day.');
        self::assertSame([], $this->timelineIds($this->timelineRequest($admin, $id, 'from=2026-03-02')));
        self::assertSame([], $this->timelineIds($this->timelineRequest($admin, $id, 'to=2026-02-28')));
        self::assertSame(
            [$ids['skipped2']],
            $this->timelineIds($this->timelineRequest($admin, $id, 'from=2026-03-01T10:20:00Z&to=2026-03-01T10:25:00Z&kinds=job_skipped')),
            'The range and the kinds work together.',
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function unreadableQueries(): iterable
    {
        yield 'a date that does not exist' => ['from=2026-02-30', 'from'];
        yield 'text instead of a date' => ['from=yesterday', 'from'];
        yield 'an hour that does not exist' => ['to=2026-03-01T25:00:00Z', 'to'];
        yield 'a range that ends before it starts' => ['from=2026-03-02&to=2026-03-01', 'from'];
        yield 'a kind that does not exist' => ['kinds=record_saved,something_else', 'kinds'];
        yield 'a limit of zero' => ['limit=0', 'limit'];
        yield 'a limit above the maximum' => ['limit=201', 'limit'];
        yield 'a limit that is not a number' => ['limit=ten', 'limit'];
        yield 'a negative limit' => ['limit=-5', 'limit'];
        yield 'a cursor nobody gave out' => ['cursor=not-a-cursor', 'cursor'];
        yield 'a cursor of another shape' => ['cursor=' . 'djIuMS4yLjMuNA', 'cursor'];
        yield 'an action number of zero' => ['action_id=0', 'action_id'];
        yield 'an action number that is text' => ['action_id=thanks', 'action_id'];
        yield 'a negative action number' => ['action_id=-4', 'action_id'];
        yield 'an action number with a fraction' => ['action_id=1.5', 'action_id'];
        yield 'an action number no table could hold' => ['action_id=2147483648', 'action_id'];
        yield 'several action numbers' => ['action_id%5B%5D=1&action_id%5B%5D=2', 'action_id'];
    }

    #[DataProvider('unreadableQueries')]
    public function testAnUnreadableWindowAnswers400AndNamesTheField(string $query, string $field): void
    {
        $world = $this->timelineWorld('qa_tl_invalid');

        $envelope = $this->timelineRequest($this->loginAsQaAdmin(), (int) $world['participant']->getId(), $query);

        self::assertSame(400, $envelope['status'] ?? null, json_encode($envelope, JSON_THROW_ON_ERROR));
        self::assertSame($field, self::asArray($envelope['data'] ?? null)['field'] ?? null, 'The answer names the parameter it could not read.');
    }

    public function testTheLimitMayBeAsLargeAsTheMaximum(): void
    {
        $world = $this->timelineWorld('qa_tl_limit');

        $envelope = $this->timelineRequest($this->loginAsQaAdmin(), (int) $world['participant']->getId(), 'limit=200');

        self::assertSame(200, $envelope['status'] ?? null);
    }

    // -- the action filter (decision of 2026-11-29) -----------------------------------------------------------------------

    public function testTheActionFilterKeepsOnlyTheEventsThatNameThatActionWhateverItsVersion(): void
    {
        $setup = $this->twoActions($this->timelineWorld('qa_tl_by_action'));
        $id = (int) $setup['world']['participant']->getId();
        $admin = $this->loginAsQaAdmin();

        foreach (['thanks' => $setup['thanksId'], 'other' => $setup['otherId']] as $name => $actionId) {
            $envelope = $this->timelineRequest($admin, $id, 'action_id=' . $actionId);
            $this->assertLastResponseMatchesSchema(self::SCHEMA);

            self::assertSame($setup[$name], $this->timelineIds($envelope), sprintf('The timeline of "%s": its jobs and its skip, newest first, no record and no group change.', $name));
            self::assertNull($this->timelineNextCursor($envelope), 'The whole filtered timeline fits on the page.');
            foreach ($this->timelineEvents($envelope) as $event) {
                $refs = self::asArray($event['refs'] ?? null);
                self::assertSame($actionId, $refs['action_id'] ?? null, 'Every event names the action.');
                self::assertMatchesRegularExpression(
                    sprintf('/^action:%d@v\d+$/', $actionId),
                    self::asString($refs['action_ref'] ?? null),
                    'The reference of every event is a version of the action.',
                );
            }
        }

        $thanks = $this->timelineRequest($admin, $id, 'action_id=' . $setup['thanksId']);
        $versions = array_map(
            fn (array $event): mixed => self::asArray($event['refs'] ?? null)['action_ref'] ?? null,
            $this->timelineEvents($thanks),
        );
        self::assertContains(sprintf('action:%d@v1', $setup['thanksId']), $versions);
        self::assertContains(sprintf('action:%d@v2', $setup['thanksId']), $versions, 'Any version of the action counts.');

        // The chains name events that are not on the filtered page (the record that planned a job); they stay whole.
        $ids = $setup['story']['ids'];
        self::assertSame(
            ['caused_by' => $ids['record1'], 'causes' => [$ids['plannedReminder']]],
            $this->timelineLinks($this->timelineEvent($thanks, $ids['planned1'])),
        );
        self::assertSame(['caused_by' => $ids['record2']], $this->timelineLinks($this->timelineEvent($thanks, $ids['skip'])));
    }

    public function testTheActionFilterWorksWithTheKindsAndTheRange(): void
    {
        $setup = $this->twoActions($this->timelineWorld('qa_tl_by_action_kinds'));
        $id = (int) $setup['world']['participant']->getId();
        $admin = $this->loginAsQaAdmin();
        $filter = 'action_id=' . $setup['thanksId'];
        $ids = $setup['story']['ids'];

        self::assertSame([$ids['sent1']], $this->timelineIds($this->timelineRequest($admin, $id, $filter . '&kinds=job_sent')));
        self::assertSame([$ids['skip']], $this->timelineIds($this->timelineRequest($admin, $id, $filter . '&kinds=trigger_skipped')));
        self::assertSame([], $this->timelineIds($this->timelineRequest($admin, $id, $filter . '&kinds=record_saved,group_joined')), 'A record and a group change name no action.');
        self::assertSame(
            [$ids['skipped2'], $ids['skip'], $ids['planned2']],
            $this->timelineIds($this->timelineRequest($admin, $id, $filter . '&from=2026-03-01T10:20:00Z&to=2026-03-01T10:25:00Z')),
        );
    }

    public function testABlankActionFilterIsNoFilterAndAnUnknownActionHasNoEvents(): void
    {
        $setup = $this->twoActions($this->timelineWorld('qa_tl_by_action_blank'));
        $id = (int) $setup['world']['participant']->getId();
        $admin = $this->loginAsQaAdmin();

        self::assertSame(
            $this->timelineIds($this->timelineRequest($admin, $id)),
            $this->timelineIds($this->timelineRequest($admin, $id, 'action_id=')),
            'An empty value asks for nothing, as an empty limit or cursor does.',
        );

        $unknown = $this->timelineRequest($admin, $id, 'action_id=99999999');
        $this->assertLastResponseMatchesSchema(self::SCHEMA);
        self::assertSame([], $this->timelineEvents($unknown), 'An action that does not exist has no events; it is not an error.');
        self::assertNull($this->timelineNextCursor($unknown));
        $subject = self::asArray($this->assertEnvelopeSuccess($unknown)['subject'] ?? null);
        self::assertSame($id, $subject['user_id'] ?? null, 'The header is still the participant\'s.');
    }

    public function testPagesOfTheFilteredTimelineFollowTheFilteredStream(): void
    {
        $setup = $this->twoActions($this->timelineWorld('qa_tl_by_action_pages'));
        $id = (int) $setup['world']['participant']->getId();
        $admin = $this->loginAsQaAdmin();
        $filter = 'action_id=' . $setup['thanksId'];
        $thanks = $setup['thanks'];
        self::assertCount(7, $thanks);

        foreach ([1, 2, 3, 6, 7] as $size) {
            self::assertSame($thanks, $this->walk($admin, $id, $size, $filter), sprintf('Pages of %d put the filtered timeline together again.', $size));
        }

        // The other action's events are all newer. The first unfiltered page is theirs; the first filtered page is not.
        self::assertSame(array_slice($setup['other'], 0, 3), $this->timelineIds($this->timelineRequest($admin, $id, 'limit=3')));
        $first = $this->timelineRequest($admin, $id, 'limit=3&' . $filter);
        self::assertSame(array_slice($thanks, 0, 3), $this->timelineIds($first), 'A page is full of the filtered events: the server filters, the page does not shrink.');
        $cursor = $this->timelineNextCursor($first);
        self::assertNotNull($cursor, 'More of the filtered stream follows.');
        $second = $this->timelineRequest($admin, $id, 'limit=3&' . $filter . '&cursor=' . rawurlencode($cursor));
        self::assertSame(array_slice($thanks, 3, 3), $this->timelineIds($second));
        $third = $this->timelineRequest($admin, $id, 'limit=3&' . $filter . '&cursor=' . rawurlencode(self::asString($this->timelineNextCursor($second))));
        self::assertSame(array_slice($thanks, 6), $this->timelineIds($third));
        self::assertNull($this->timelineNextCursor($third), 'The last filtered page has no cursor.');

        $whole = $this->timelineRequest($admin, $id, 'limit=7&' . $filter);
        self::assertCount(7, $this->timelineEvents($whole));
        self::assertNull($this->timelineNextCursor($whole), 'A page that holds the rest has no cursor, though other events of the participant are newer.');
        $short = $this->timelineRequest($admin, $id, 'limit=6&' . $filter);
        self::assertNotNull($this->timelineNextCursor($short), 'One event is left.');
    }

    public function testAnActionTheCallerMayNotViewYieldsNoEventsNotAnErrorAndNotNeutralLines(): void
    {
        $world = $this->timelineWorld('qa_tl_view');
        $reader = $this->timelineStaff('qa_tl_view_reader', $world);
        $noJobs = $this->timelineStaff('qa_tl_view_nojobs', $world, jobs: false);
        $setup = $this->twoActions($world);
        $id = (int) $world['participant']->getId();
        $filter = 'action_id=' . $setup['thanksId'];

        // Reads jobs and the participant, holds no grant on any action.
        $token = $this->loginAs($reader);
        $refused = $this->timelineRequest($token, $id, $filter);
        $this->assertLastResponseMatchesSchema(self::SCHEMA);
        self::assertSame(200, $refused['status'] ?? null, json_encode($refused, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->timelineEvents($refused), 'An action the caller may not view yields no events.');
        self::assertNull($this->timelineNextCursor($refused));
        self::assertNotSame([], $this->timelineIds($this->timelineRequest($token, $id)), 'Without the filter the timeline is as it was: the filter is what asks about one action.');

        // The grant on another action opens that action and only that one.
        $this->timelineAllowAction('qa_tl_view_reader', $setup['otherId']);
        self::assertSame([], $this->timelineIds($this->timelineRequest($token, $id, $filter)));
        self::assertSame($setup['other'], $this->timelineIds($this->timelineRequest($token, $id, 'action_id=' . $setup['otherId'])));

        $this->timelineAllowAction('qa_tl_view_reader', $setup['thanksId']);
        self::assertSame($setup['thanks'], $this->timelineIds($this->timelineRequest($token, $id, $filter)), 'With the view grant the events are there.');

        // The view grant is not enough without the right to read scheduled jobs: the neutral lines of the unfiltered timeline
        // would tell which action the jobs belong to, so the filtered page is empty.
        $this->timelineAllowAction('qa_tl_view_nojobs', $setup['thanksId']);
        $noJobsToken = $this->loginAs($noJobs);
        self::assertSame([], $this->timelineIds($this->timelineRequest($noJobsToken, $id, $filter)));
        $unfiltered = $this->timelineRequest($noJobsToken, $id);
        self::assertContains($setup['story']['ids']['planned1'], $this->timelineIds($unfiltered), 'Unfiltered, the same caller still sees the neutral lines.');
        $this->assertNeutral($this->timelineEvent($unfiltered, $setup['story']['ids']['planned1']), JobTimelineSource::NEUTRAL_TITLE);
    }

    public function testTheActionFilterAnswersTheParticipantNotFoundRuleToo(): void
    {
        $world = $this->timelineWorld('qa_tl_view_group');
        $caller = $this->timelineStaff('qa_tl_view_group_caller', $world, group: false);
        $setup = $this->twoActions($world);
        $this->timelineAllowAction('qa_tl_view_group_caller', $setup['thanksId']);

        $refused = $this->timelineRequest($this->loginAs($caller), (int) $world['participant']->getId(), 'action_id=' . $setup['thanksId']);

        self::assertSame(404, $refused['status'] ?? null, 'The participant rule comes first: no read on their groups is a 404, with or without the filter.');
        self::assertNull($refused['data'] ?? null);
    }

    public function testThePermissionMatrixOfTheRouteHoldsWithTheActionFilter(): void
    {
        $uri = sprintf('/cms-api/v1/admin/users/%d/timeline?action_id=1', $this->userId(QaBaselineFixture::QA_USER_EMAIL));

        $this->assertAdminOnlyMatrix('GET', $uri);
    }

    // -- helpers --------------------------------------------------------------------------------------------------------

    /**
     * The story of a participant, with the times of its events fixed (UTC, 1 March 2026):
     *
     *   10:00:00  Pat saves a record                       10:20:00  Ivy saves a record for Pat, on behalf
     *   10:00:02  the job of the record is planned         10:20:02  its job is planned
     *   10:00:30  that job is sent                         10:20:30  the action fires again and plans nothing
     *   10:10:00  its reminder is planned                  10:25:00  the job of the second record is skipped
     *   10:40:00  an administrator puts Pat in a second group
     *
     * @param TimelineWorld $world
     *
     * @return array{
     *     world: TimelineWorld,
     *     actionId: int,
     *     skipId: int,
     *     jobs: array{first: int, reminder: int, second: int},
     *     recordRefs: list<string>,
     *     ids: array{record1: string, record2: string, planned1: string, sent1: string, plannedReminder: string, planned2: string, skipped2: string, skip: string, membership: string},
     *     order: list<string>
     * }
     */
    private function story(array $world): array
    {
        $participant = $world['participant'];
        $pat = (int) $participant->getId();
        $first = $this->timelineSubmit($this->loginAs((string) $participant->getEmail()), $world, 'first');
        $second = $this->timelineSubmit($this->loginAs((string) $world['interviewer']->getEmail()), $world, 'second', $participant);
        $this->timelineStampRecord($first, '2026-03-01 10:00:00');
        $this->timelineStampRecord($second, '2026-03-01 10:20:00');
        $refs = [sprintf('record:%d@v1', $first), sprintf('record:%d@v1', $second)];

        $actionId = (int) $this->timelineAction($world, 'qa_tl_thanks')->getId();
        $actionRef = sprintf('action:%d@v1', $actionId);

        $sent = $this->timelineJob($participant, '2026-03-01 10:00:02', [
            'id_job_status' => $this->timelineStatus(LookupService::SCHEDULED_JOBS_STATUS_DONE),
            'date_executed' => '2026-03-01 10:00:30',
            'id_actions' => $actionId,
            'action_ref' => $actionRef,
            'record_ref' => $refs[0],
            'description' => 'Thanks for your entry',
        ]);
        $reminder = $this->timelineJob($participant, '2026-03-01 10:10:00', [
            'date_to_be_executed' => '2026-03-01 10:15:00',
            'id_actions' => $actionId,
            'action_ref' => $actionRef,
            'record_ref' => $refs[0],
            'description' => 'Did you see our thanks?',
        ]);
        $this->timelineReminder($reminder, $sent);
        $skipped = $this->timelineJob($participant, '2026-03-01 10:20:02', [
            'id_job_status' => $this->timelineStatus(LookupService::SCHEDULED_JOBS_STATUS_SKIPPED),
            'date_executed' => '2026-03-01 10:25:00',
            'reason' => 'condition_false',
            'id_actions' => $actionId,
            'action_ref' => $actionRef,
            'record_ref' => $refs[1],
            'description' => 'Thanks for your second entry',
        ]);
        $skip = $this->timelineSkip($actionId, $participant, '2026-03-01 10:20:30', $refs[1]);

        $admin = $this->loginAsQaAdmin();
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', sprintf('/cms-api/v1/admin/users/%d/groups', $pat), ['group_ids' => [(int) $world['elsewhere']->getId()]], $admin));
        $this->db->executeStatement("UPDATE revisions SET created_at = '2026-03-01 10:40:00' WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'membership'") . " AND item_id = :id", ['id' => $pat]);
        $version = self::coerceInt($this->db->fetchOne("SELECT MAX(version) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'membership'") . " AND item_id = :id", ['id' => $pat]));

        $ids = [
            'record1' => $refs[0],
            'record2' => $refs[1],
            'planned1' => sprintf('job:%d:planned', $sent),
            'sent1' => sprintf('job:%d:sent', $sent),
            'plannedReminder' => sprintf('job:%d:planned', $reminder),
            'planned2' => sprintf('job:%d:planned', $skipped),
            'skipped2' => sprintf('job:%d:skipped', $skipped),
            'skip' => sprintf('trigger_log:%d:skipped', $skip),
            'membership' => sprintf('membership:%d@v%d:group_joined:%d', $pat, $version, $world['elsewhere']->getId()),
        ];

        return [
            'world' => $world,
            'actionId' => $actionId,
            'skipId' => $skip,
            'jobs' => ['first' => $sent, 'reminder' => $reminder, 'second' => $skipped],
            'recordRefs' => $refs,
            'ids' => $ids,
            'order' => [
                $ids['membership'],
                $ids['skipped2'],
                $ids['skip'],
                $ids['planned2'],
                $ids['record2'],
                $ids['plannedReminder'],
                $ids['sent1'],
                $ids['planned1'],
                $ids['record1'],
            ],
        ];
    }

    /**
     * The story of a participant (see {@see self::story()}) with two actions in it. The first action ("thanks") is the
     * story's, with one more job that was planned from the second version of the action; the second ("other") has events
     * that are all newer than the story's, so a page of the unfiltered timeline starts with them (UTC):
     *
     *   thanks   1 March 11:00:00  a job planned from version 2 of the action, still queued
     *   other    2 March 09:00:00  a job is planned                          09:00:30  it is sent
     *            09:10:00          a job is planned (stays queued)           09:20:00  a job is planned
     *            09:21:00          that job is skipped                       09:30:00  a trigger of the action plans nothing
     *
     * @param TimelineWorld $world
     *
     * @return array{
     *     world: TimelineWorld,
     *     story: array{ids: array{record1: string, record2: string, planned1: string, sent1: string, plannedReminder: string, planned2: string, skipped2: string, skip: string, membership: string}},
     *     thanksId: int,
     *     otherId: int,
     *     thanks: list<string>,
     *     other: list<string>
     * }
     */
    private function twoActions(array $world): array
    {
        $story = $this->story($world);
        $participant = $world['participant'];
        $thanksId = $story['actionId'];
        $otherId = (int) $this->timelineAction($world, 'qa_tl_other')->getId();
        $ids = $story['ids'];

        $versionTwo = $this->timelineJob($participant, '2026-03-01 11:00:00', [
            'id_actions' => $thanksId,
            'action_ref' => sprintf('action:%d@v2', $thanksId),
            'description' => 'Thanks (second version)',
        ]);

        $otherRef = sprintf('action:%d@v1', $otherId);
        $sent = $this->timelineJob($participant, '2026-03-02 09:00:00', [
            'id_job_status' => $this->timelineStatus(LookupService::SCHEDULED_JOBS_STATUS_DONE),
            'date_executed' => '2026-03-02 09:00:30',
            'id_actions' => $otherId,
            'action_ref' => $otherRef,
            'description' => 'Other sent',
        ]);
        $queued = $this->timelineJob($participant, '2026-03-02 09:10:00', ['id_actions' => $otherId, 'action_ref' => $otherRef, 'description' => 'Other queued']);
        $skipped = $this->timelineJob($participant, '2026-03-02 09:20:00', [
            'id_job_status' => $this->timelineStatus(LookupService::SCHEDULED_JOBS_STATUS_SKIPPED),
            'date_executed' => '2026-03-02 09:21:00',
            'reason' => 'condition_false',
            'id_actions' => $otherId,
            'action_ref' => $otherRef,
            'description' => 'Other skipped',
        ]);
        $skip = $this->timelineSkip($otherId, $participant, '2026-03-02 09:30:00', null);

        return [
            'world' => $world,
            'story' => ['ids' => $ids],
            'thanksId' => $thanksId,
            'otherId' => $otherId,
            'thanks' => [
                sprintf('job:%d:planned', $versionTwo),
                $ids['skipped2'],
                $ids['skip'],
                $ids['planned2'],
                $ids['plannedReminder'],
                $ids['sent1'],
                $ids['planned1'],
            ],
            'other' => [
                sprintf('trigger_log:%d:skipped', $skip),
                sprintf('job:%d:skipped', $skipped),
                sprintf('job:%d:planned', $skipped),
                sprintf('job:%d:planned', $queued),
                sprintf('job:%d:sent', $sent),
                sprintf('job:%d:planned', $sent),
            ],
        ];
    }

    /**
     * Read the whole timeline of a user page by page, following the cursor.
     *
     * @param string $query further parameters sent with every page (the action filter is one: the client sends it again)
     *
     * @return list<string> the ids in the order they came
     */
    private function walk(string $token, int $userId, int $size, string $query = ''): array
    {
        $all = [];
        $cursor = null;
        for ($page = 0; $page < 60; ++$page) {
            $envelope = $this->timelineRequest($token, $userId, 'limit=' . $size . ($query === '' ? '' : '&' . $query) . ($cursor === null ? '' : '&cursor=' . rawurlencode($cursor)));
            $events = $this->timelineIds($envelope);
            self::assertLessThanOrEqual($size, count($events));
            array_push($all, ...$events);
            $next = $this->timelineNextCursor($envelope);
            if ($next === null) {
                return $all;
            }
            self::assertNotSame([], $events, 'A page with a cursor holds events.');
            $cursor = $next;
        }
        self::fail('The cursor never ended.');
    }

    /**
     * A line the caller may not read in full: it keeps its place, its time and its kind, and says nothing else.
     *
     * @param array<string, mixed> $event
     */
    private function assertNeutral(array $event, string $title): void
    {
        $label = self::asString($event['id'] ?? null);
        self::assertFalse($event['visible'] ?? null, $label . ' is not visible to this caller');
        self::assertSame($title, $event['title'] ?? null, $label);
        self::assertArrayHasKey('detail', $event, $label);
        self::assertNull($event['detail'], $label . ' has no detail');
        self::assertSame([], $event['refs'] ?? null, $label . ' names nothing');
        self::assertSame([], $this->timelineLinks($event), $label . ' has no chain');
        $actor = self::asArray($event['actor'] ?? null);
        self::assertArrayHasKey('user_id', $actor, $label);
        self::assertNull($actor['user_id'], $label . ' does not say who did it');
        self::assertArrayHasKey('label', $actor, $label);
        self::assertNull($actor['label'], $label . ' does not name who did it');
    }

    /**
     * No event of the answer says any of these words, in any text.
     *
     * @param array<string, mixed> $envelope
     */
    private function assertNoText(array $envelope, string ...$words): void
    {
        $text = json_encode($this->timelineEvents($envelope), JSON_THROW_ON_ERROR);
        foreach ($words as $word) {
            self::assertStringNotContainsString($word, $text, sprintf('The answer must not say "%s"', $word));
        }
    }

    /**
     * Add a revision to a record the way a later write would: the next version of the journal, with an operation and a reason.
     */
    private function writeRecordRevision(int $recordId, int $version, string $operation, string $at, string $reason): void
    {
        $first = $this->db->fetchAssociative(
            "SELECT id_users, id_owner_users, id_sources, actor_kind, scope_key, writer FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'record'") . " AND item_id = :id AND version = 1",
            ['id' => $recordId],
        );
        self::assertIsArray($first, 'The record has its first revision.');

        $this->db->insert('revisions', [
            'id_revision_kinds' => $this->timelineLookup(LookupService::REVISION_KINDS, 'record'),
            'item_id' => $recordId,
            'version' => $version,
            'scope_key' => $first['scope_key'],
            'writer' => $first['writer'],
            'id_operations' => $this->timelineLookup(LookupService::DATA_REVISION_OPERATIONS, $operation),
            'id_sources' => $first['id_sources'],
            'id_users' => $first['id_users'],
            'id_owner_users' => $first['id_owner_users'],
            'actor_kind' => $first['actor_kind'],
            'label' => $reason,
            'created_at' => $at,
        ]);
    }
}

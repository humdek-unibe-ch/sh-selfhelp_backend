<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\Core\LookupService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\InteractsWithTimeline;
use App\Tests\Support\QaWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * The cost of the participant timeline (contract C7, P4-A4; rule 11): one request reads a page of 200 events for a
 * participant with more than 200 of them, in as many queries as a page of a handful of events for a participant with
 * hardly any history. The timeline reads one bounded page from each of its five streams and resolves names, tables and
 * links for the whole page at once, so the number of queries does not follow the number of events.
 *
 * The number is the request: the sign-in check, the permission check and the five streams, as the profiler counts them.
 * A request that reads the timeline first warms what the platform caches between requests (the permissions of the
 * caller), so the measured requests are the second and third of the same caller.
 *
 * @phpstan-import-type TimelineWorld from InteractsWithTimeline
 */
final class AdminUserTimelineQueryCountTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithFormLists;
    use InteractsWithTimeline;

    private const SCHEMA = 'responses/admin/users/user_timeline';

    /** The queries one timeline request may need, however many events the page holds (measured on 2026-11-28: 19). */
    private const QUERY_BUDGET = 25;

    /** How many jobs (each a planned and an ended event) and trigger skips the busy participant has. */
    private const BUSY_JOBS = 80;
    private const BUSY_SKIPS = 40;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testAPageOf200EventsCostsTheQueriesOfAPageOfAFewEvents(): void
    {
        // The users first: a request drops the identity map, and a user made after it would meet lookups it no longer knows.
        $quiet = $this->timelineWorld('qa_tl_quiet');
        $busy = $this->timelineWorld('qa_tl_busy');
        $quietId = (int) $quiet['participant']->getId();
        $busyId = (int) $busy['participant']->getId();

        $this->fill($quiet, records: 2, jobs: 2, skips: 1, groupChanges: 1);
        $this->fill($busy, records: 4, jobs: self::BUSY_JOBS, skips: self::BUSY_SKIPS, groupChanges: 3);
        $admin = $this->loginAsQaAdmin();

        $this->measured($admin, $quietId, 'limit=200');

        $few = $this->measured($admin, $quietId, 'limit=200');
        $quietEvents = $this->timelineEvents($few['envelope']);
        self::assertCount(8, $quietEvents, 'The quiet participant has some history of every kind: 2 records, 2 jobs planned and ended, a skip and a group change.');
        self::assertLessThan(20, count($quietEvents));
        self::assertNull($this->timelineNextCursor($few['envelope']));

        $many = $this->measured($admin, $busyId, 'limit=200');
        $this->assertLastResponseMatchesSchema(self::SCHEMA);
        self::assertCount(200, $this->timelineEvents($many['envelope']), 'The busy participant has more than 200 events: one request returns 200 of them.');
        self::assertNotNull($this->timelineNextCursor($many['envelope']), 'And says where the rest begins.');

        $small = $this->measured($admin, $busyId, 'limit=10');
        self::assertCount(10, $this->timelineEvents($small['envelope']));

        self::assertSame($few['queries'], $many['queries'], sprintf('A page of 200 events must cost the queries of a page of %d.', count($quietEvents)));
        self::assertSame($few['queries'], $small['queries'], 'And so must a page of 10 events of the busy participant.');
        self::assertLessThanOrEqual(self::QUERY_BUDGET, $many['queries'], sprintf('One timeline request used %d queries.', $many['queries']));
    }

    public function testTheRestOfTheBusyTimelineFollowsTheCursor(): void
    {
        $busy = $this->timelineWorld('qa_tl_cursor');
        $busyId = (int) $busy['participant']->getId();
        $this->fill($busy, records: 4, jobs: self::BUSY_JOBS, skips: self::BUSY_SKIPS, groupChanges: 3);
        $admin = $this->loginAsQaAdmin();

        $first = $this->timelineRequest($admin, $busyId, 'limit=200');
        $cursor = $this->timelineNextCursor($first);
        self::assertNotNull($cursor);
        $rest = $this->timelineRequest($admin, $busyId, 'limit=200&cursor=' . rawurlencode($cursor));

        $all = [...$this->timelineIds($first), ...$this->timelineIds($rest)];
        self::assertNull($this->timelineNextCursor($rest), 'The second page ends the timeline.');
        self::assertCount(4 + 2 * self::BUSY_JOBS + self::BUSY_SKIPS + 3, $all, 'Records, a planned and an ended event for each job, the skips and the group changes.');
        self::assertSame($all, array_values(array_unique($all)), 'No event is on both pages.');
    }

    /**
     * Give a participant a history: records (the first entered by themselves, the others on their behalf), jobs that were
     * sent (each planned and ended; the second and every tenth after it is the reminder of the one before), trigger skips and changes of their
     * groups. The jobs and skips are written straight into their tables, at moments in February 2026.
     *
     * @param TimelineWorld $world
     */
    private function fill(array $world, int $records, int $jobs, int $skips, int $groupChanges): void
    {
        $participant = $world['participant'];
        $recordRefs = [];
        for ($i = 0; $i < $records; ++$i) {
            $viaInterviewer = $i > 0;
            $token = $this->loginAs((string) ($viaInterviewer ? $world['interviewer'] : $participant)->getEmail());
            $recordRefs[] = sprintf('record:%d@v1', $this->timelineSubmit($token, $world, 'entry ' . $i, $viaInterviewer ? $participant : null));
        }

        $actionId = (int) $this->timelineAction($world, 'qa_tl_count_' . $participant->getId())->getId();
        $actionRef = sprintf('action:%d@v1', $actionId);
        $done = $this->timelineStatus(LookupService::SCHEDULED_JOBS_STATUS_DONE);
        $base = (int) strtotime('2026-02-01 00:00:00 UTC');

        $previous = null;
        for ($i = 0; $i < $jobs; ++$i) {
            $jobId = $this->timelineJob($participant, gmdate('Y-m-d H:i:s', $base + $i * 60), [
                'id_job_status' => $done,
                'date_executed' => gmdate('Y-m-d H:i:s', $base + $i * 60 + 30),
                'id_actions' => $actionId,
                'action_ref' => $actionRef,
                'record_ref' => $recordRefs[$i % max(1, count($recordRefs))] ?? null,
                'description' => sprintf('Job %d', $i),
            ]);
            if ($previous !== null && $i % 10 === 1) {
                $this->timelineReminder($jobId, $previous);
            }
            $previous = $jobId;
        }

        for ($i = 0; $i < $skips; ++$i) {
            $this->timelineSkip($actionId, $participant, gmdate('Y-m-d H:i:s', $base + $i * 60 + 45), $recordRefs[$i % max(1, count($recordRefs))] ?? null);
        }

        // The participant is put in a group, in a second one, and taken out of the first: three changes of the groups.
        $admin = $this->loginAsQaAdmin();
        $elsewhere = (int) $world['elsewhere']->getId();
        $unrelated = (int) $world['unrelated']->getId();
        $changes = [['POST', $elsewhere], ['POST', $unrelated], ['DELETE', $elsewhere]];
        self::assertLessThanOrEqual(count($changes), $groupChanges);
        foreach (array_slice($changes, 0, $groupChanges) as [$method, $groupId]) {
            $this->assertEnvelopeSuccess($this->jsonRequest(
                $method,
                sprintf('/cms-api/v1/admin/users/%d/groups', (int) $participant->getId()),
                ['group_ids' => [$groupId]],
                $admin,
            ));
        }
    }

    /**
     * One timeline request with the profiler on: the answer and the number of queries the request ran.
     *
     * @return array{queries: int, envelope: array<string, mixed>}
     */
    private function measured(string $token, int $userId, string $query): array
    {
        $this->client->enableProfiler();
        $envelope = $this->timelineRequest($token, $userId, $query);
        $this->assertEnvelopeSuccess($envelope);

        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile, 'The profiler is not available');
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return ['queries' => $collector->getQueryCount(), 'envelope' => $envelope];
    }
}

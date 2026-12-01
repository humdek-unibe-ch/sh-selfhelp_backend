<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Smoke;

use App\DataFixtures\Test\QaAccessPersonaFixture;
use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Action;
use App\Service\Action\ActionBlinding;
use App\Service\Core\LookupService;
use App\Service\Versioning\VersionRef;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Smoke proof of what the blinded walk has to look at (fix 1 of the December rework, F1-P4-A2): after
 * `composer test:reset-db` the randomized action `qa_blind_walk` has a participant with a record in its own table, the
 * jobs of the drawn block (a task job that ran and a mail that waits), a trigger log and a membership change by a job,
 * and the two personas of the walk see them the way C19 says: the blinded coordinator in the jobs list and the job's
 * log without the arm, the texts and the group; the read persona of the actions in a dry run with the participant's record.
 *
 * @group smoke
 */
#[Group('smoke')]
final class QaBlindWalkFixtureSmokeTest extends QaWebTestCase
{
    private function db(): Connection
    {
        return $this->service(EntityManagerInterface::class)->getConnection();
    }

    private function walkAction(): Action
    {
        $action = $this->service(EntityManagerInterface::class)->getRepository(Action::class)->findOneBy(['name' => QaAccessPersonaFixture::QA_BLIND_WALK_ACTION]);
        self::assertInstanceOf(Action::class, $action, 'The action ' . QaAccessPersonaFixture::QA_BLIND_WALK_ACTION . ' is missing. Run: composer test:reset-db');

        return $action;
    }

    private function participantId(): int
    {
        $id = $this->db()->fetchOne('SELECT id FROM users WHERE email = :email', ['email' => QaBaselineFixture::QA_PARTICIPANT_EMAIL]);
        self::assertIsNumeric($id, 'The participant is missing. Run: composer test:reset-db');

        return (int) $id;
    }

    /**
     * The jobs of the action for the participant, oldest first.
     *
     * @return list<array{id: int, type: string, status: string, arm: ?string, config: string}>
     */
    private function walkJobs(): array
    {
        $rows = $this->db()->fetchAllAssociative(
            'SELECT sj.id, jt.lookup_code AS type, js.lookup_code AS status, sj.arm, sj.config
               FROM scheduled_jobs sj
         INNER JOIN lookups jt ON jt.id = sj.id_job_types AND jt.type_code = :jobTypes
         INNER JOIN lookups js ON js.id = sj.id_job_status AND js.type_code = :jobStatus
              WHERE sj.id_actions = :action AND sj.id_subject_users = :subject
           ORDER BY sj.id',
            [
                'jobTypes' => LookupService::JOB_TYPES,
                'jobStatus' => LookupService::SCHEDULED_JOBS_STATUS,
                'action' => (int) $this->walkAction()->getId(),
                'subject' => $this->participantId(),
            ],
        );

        $jobs = [];
        foreach ($rows as $row) {
            $jobs[] = [
                'id' => self::coerceInt($row['id']),
                'type' => self::asString($row['type']),
                'status' => self::asString($row['status']),
                'arm' => is_string($row['arm'] ?? null) ? $row['arm'] : null,
                'config' => self::asString($row['config'] ?? ''),
            ];
        }

        return $jobs;
    }

    /**
     * Strings no blinded reader may find in an answer: the subjects of the mails, the block keys and the secret group.
     *
     * @return list<string>
     */
    private static function secrets(): array
    {
        return [
            ...QaAccessPersonaFixture::QA_BLIND_WALK_SUBJECTS,
            'qa-blind-walk-body-a',
            'qa-blind-walk-body-b',
            'qablindwalka0001',
            'qablindwalkb0001',
            QaAccessPersonaFixture::QA_BLIND_WALK_SECRET_GROUP,
        ];
    }

    private static function assertNoSecret(string $text, string $where): void
    {
        foreach (self::secrets() as $secret) {
            self::assertStringNotContainsString($secret, $text, $where . ' must not carry the arm secret "' . $secret . '".');
        }
    }

    public function testTheActionListensToItsOwnTableAndOneBlockWasDrawnForTheParticipant(): void
    {
        $action = $this->walkAction();
        self::assertSame(QaAccessPersonaFixture::QA_BLIND_WALK_TABLE, $action->getDataTable()?->getName(), 'The table of qa_events_table is not touched: other specs pin its rows.');

        $jobs = $this->walkJobs();
        self::assertSame(
            [LookupService::JOB_TYPES_TASK . ':' . LookupService::SCHEDULED_JOBS_STATUS_DONE, LookupService::JOB_TYPES_EMAIL . ':' . LookupService::SCHEDULED_JOBS_STATUS_QUEUED],
            array_map(static fn (array $job): string => $job['type'] . ':' . $job['status'], $jobs),
            'The record planned the task job (it ran) and the mail (it waits) of the drawn block.',
        );
        self::assertNotNull($jobs[0]['arm'], 'The jobs carry the arm the participant drew.');
        self::assertSame($jobs[0]['arm'], $jobs[1]['arm'], 'Both jobs are of the same block.');
        self::assertMatchesRegularExpression('/qa-blind-walk-secret-[ab]/', $jobs[1]['config'], 'The queued mail carries the secret subject of its block.');

        $records = $this->db()->fetchFirstColumn(
            'SELECT dr.id FROM data_rows dr INNER JOIN data_tables dt ON dt.id = dr.id_data_tables WHERE dt.name = :table AND dr.id_users = :user',
            ['table' => QaAccessPersonaFixture::QA_BLIND_WALK_TABLE, 'user' => $this->participantId()],
        );
        self::assertCount(1, $records, 'The participant has one record in the table of the action.');

        $logs = $this->db()->fetchOne('SELECT COUNT(*) FROM action_trigger_logs WHERE id_actions = :action', ['action' => (int) $action->getId()]);
        self::assertSame(1, self::coerceInt($logs), 'The save wrote one trigger log.');
    }

    public function testTheTaskJobPutTheParticipantIntoTheSecretGroupAndItsLogNamesTheGroup(): void
    {
        $member = $this->db()->fetchOne(
            'SELECT 1 FROM rel_groups_users ug INNER JOIN `groups` g ON g.id = ug.id_groups WHERE ug.id_users = :user AND g.name = :group',
            ['user' => $this->participantId(), 'group' => QaAccessPersonaFixture::QA_BLIND_WALK_SECRET_GROUP],
        );
        self::assertNotFalse($member, 'The participant is in ' . QaAccessPersonaFixture::QA_BLIND_WALK_SECRET_GROUP . '.');

        $taskJob = $this->walkJobs()[0];
        $envelope = $this->jsonRequest('GET', '/cms-api/v1/admin/scheduled-jobs/' . $taskJob['id'] . '/transactions', null, $this->loginAsQaAdmin());
        $this->assertEnvelopeSuccess($envelope);
        self::assertStringContainsString(
            'add_group ' . QaAccessPersonaFixture::QA_BLIND_WALK_SECRET_GROUP,
            json_encode($envelope['data'] ?? null, JSON_THROW_ON_ERROR),
            'An admin with arms.read reads the group the task job added: the transaction line names it (F354).',
        );
    }

    public function testTheBlindedCoordinatorFindsTheJobsOfTheBlockWithoutArmTextOrGroup(): void
    {
        $token = $this->loginAs(QaBaselineFixture::QA_BLINDED_EMAIL);
        $actionId = (int) $this->walkAction()->getId();

        $list = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/admin/scheduled-jobs?page=1&pageSize=50&actionId=' . $actionId, null, $token));
        $rows = self::asArray($list['scheduledJobs'] ?? null);
        self::assertCount(2, $rows, 'The jobs list holds the two jobs of the drawn block for the blinded coordinator.');
        self::assertNoSecret(json_encode($list, JSON_THROW_ON_ERROR), 'The jobs list of a blinded coordinator');
        foreach ($rows as $row) {
            $job = self::asArray($row);
            self::assertTrue($job['arm_hidden'] ?? null, 'A job of a randomized block says its arm is hidden.');
            self::assertArrayHasKey('arm', $job);
            self::assertNull($job['arm'], 'The arm itself is gone from the row.');
            self::assertSame(ActionBlinding::HIDDEN_TEXT, $job['description'] ?? null);
        }

        $taskJob = $this->walkJobs()[0];
        $detail = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/admin/scheduled-jobs/' . $taskJob['id'], null, $token));
        self::assertNoSecret(json_encode($detail, JSON_THROW_ON_ERROR), 'The job detail of a blinded coordinator');

        $transactions = $this->jsonRequest('GET', '/cms-api/v1/admin/scheduled-jobs/' . $taskJob['id'] . '/transactions', null, $token);
        $this->assertEnvelopeSuccess($transactions);
        $text = json_encode($transactions['data'] ?? null, JSON_THROW_ON_ERROR);
        self::assertNoSecret($text, 'The log of the job of a blinded coordinator');
        self::assertStringNotContainsString('add_group', $text, 'The task line is neutral.');
        self::assertStringContainsString(ActionBlinding::NEUTRAL_GROUP_CHANGE, $text, 'The log still has the line of the task, in neutral words.');
    }

    public function testTheBlindedCoordinatorSeesTheMembershipChangeAndTheTimelineOfTheActionWithoutTheGroup(): void
    {
        $token = $this->loginAs(QaBaselineFixture::QA_BLINDED_EMAIL);
        $participantId = $this->participantId();
        $actionId = (int) $this->walkAction()->getId();

        $history = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/admin/users/' . $participantId . '/memberships/history', null, $token));
        $encoded = json_encode($history, JSON_THROW_ON_ERROR);
        self::assertNoSecret($encoded, 'The membership history of a blinded coordinator');
        self::assertStringContainsString(ActionBlinding::NEUTRAL_GROUP_CHANGE, $encoded, 'The change by the task job is in the history, neutral.');

        $timeline = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/admin/users/' . $participantId . '/timeline?limit=200', null, $token));
        self::assertNoSecret(json_encode($timeline, JSON_THROW_ON_ERROR), 'The timeline of a blinded coordinator');

        $filtered = $this->assertEnvelopeSuccess($this->jsonRequest('GET', '/cms-api/v1/admin/users/' . $participantId . '/timeline?limit=200&action_id=' . $actionId, null, $token));
        $events = self::asArray($filtered['events'] ?? null);
        self::assertNotSame([], $events, 'The blinded coordinator may view the action, so the filter returns its job events.');
        self::assertNoSecret(json_encode($filtered, JSON_THROW_ON_ERROR), 'The filtered timeline of a blinded coordinator');
        foreach ($events as $event) {
            self::assertSame($actionId, self::asArray(self::asArray($event)['refs'] ?? null)['action_id'] ?? null);
        }
    }

    public function testTheActionReadPersonaRunsADryRunWithTheParticipantsRecordAndReadsNoArm(): void
    {
        $token = $this->loginAs(QaBaselineFixture::readPersonaEmail('admin.action.read'));
        $action = $this->walkAction();

        $record = $this->db()->fetchAssociative(
            'SELECT dr.id, dr.version FROM data_rows dr INNER JOIN data_tables dt ON dt.id = dr.id_data_tables WHERE dt.name = :table AND dr.id_users = :user',
            ['table' => QaAccessPersonaFixture::QA_BLIND_WALK_TABLE, 'user' => $this->participantId()],
        );
        self::assertIsArray($record, 'The participant has a record in the table of the action.');

        $envelope = $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/actions/' . (int) $action->getId() . '/dry-run',
            ['record_ref' => VersionRef::record(self::coerceInt($record['id']), self::coerceInt($record['version']))],
            $token,
        );
        $data = $this->assertEnvelopeSuccess($envelope);
        self::assertIsArray($data['outcome'] ?? null, 'The dry run answers with an outcome.');
        self::assertNoSecret(json_encode($data, JSON_THROW_ON_ERROR), 'The dry run of the action-read persona');

        // The persona holds the view grant and the update bit on the table: a record of another table is not its business.
        $refused = $this->jsonRequest(
            'POST',
            '/cms-api/v1/admin/actions/' . (int) $action->getId() . '/dry-run',
            ['record_ref' => VersionRef::record(2147483000, 1)],
            $token,
        );
        self::assertSame(400, $refused['status'] ?? null, 'A record that is not in the table of the action is an input error, not a leak.');
    }
}

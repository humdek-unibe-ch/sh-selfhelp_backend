<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Exception\ServiceException;
use App\Util\ActionConfig;
use App\Service\CMS\Admin\AdminActionReader;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Versioning\VersionRef;
use App\Tests\Support\Factories\GroupFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dry run of an action (contract C5, step 11, P3-A9): it runs the planner without writing and reports what the jobs
 * would be; and who may ask it (F358): nothing is planned before the access checks pass, a refusal on the record or the
 * person answers 404 so that the route reveals nothing, and inputs that do not fit answer 400.
 */
#[Group('security')]
final class ActionDryRunTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    /**
     * Every row a plan could leave behind, for the action and in general.
     *
     * @return array<string, int>
     */
    private function footprint(int $actionId): array
    {
        return [
            'jobs' => $this->rowCount('SELECT COUNT(*) FROM scheduled_jobs WHERE id_actions = :id', ['id' => $actionId]),
            'logs' => $this->rowCount('SELECT COUNT(*) FROM action_trigger_logs WHERE id_actions = :id', ['id' => $actionId]),
            'counts' => $this->rowCount('SELECT COUNT(*) FROM action_randomization_counts WHERE id_actions = :id', ['id' => $actionId]),
            'assignments' => $this->rowCount('SELECT COUNT(*) FROM action_assignments WHERE id_actions = :id', ['id' => $actionId]),
            'sequences' => $this->rowCount('SELECT COUNT(*) FROM action_random_sequences WHERE id_actions = :id', ['id' => $actionId]),
            'planning' => count($this->planningJobRows()),
            'attention' => $this->rowCount('SELECT COUNT(*) FROM attention_items'),
            'transactions' => $this->rowCount('SELECT COUNT(*) FROM transactions'),
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function rowCount(string $sql, array $params = []): int
    {
        return self::coerceInt($this->db()->fetchOne($sql, $params));
    }

    private function visitAction(string $name, string $tableName = 'qa_plan_table'): int
    {
        return (int) $this->action($name, $this->config([
            $this->block('qadryblock00001', [$this->emailJob('qadryjob000001', 'Hi {{recipient.name}}', 'Your visit')]),
        ]), LookupService::ACTION_TRIGGER_TYPES_FINISHED, $tableName)->getId();
    }

    /**
     * @param array<string, mixed> $outcome
     *
     * @return array<string, mixed>
     */
    private function onlyPreview(array $outcome): array
    {
        $blocks = $outcome['blocks'] ?? null;
        self::assertIsArray($blocks);
        $block = $blocks[0] ?? null;
        self::assertIsArray($block);
        $jobs = $block['jobs'] ?? null;
        self::assertIsArray($jobs);
        $job = $jobs[0] ?? null;
        self::assertIsArray($job);
        $previews = $job['preview'] ?? null;
        self::assertIsArray($previews);
        self::assertCount(1, $previews);
        $preview = $previews[0];
        self::assertIsArray($preview);
        $result = [];
        foreach ($preview as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /** @param callable(): mixed $call */
    private function assertRefused(callable $call, int $status, string $message): void
    {
        try {
            $call();
            self::fail('Expected ' . $status . ' ' . $message);
        } catch (ServiceException $e) {
            self::assertSame($status, $e->getCode());
            self::assertSame($message, $e->getMessage());
        }
    }

    public function testADryRunReportsTheJobsItWouldCreateAndWritesNothing(): void
    {
        $user = $this->participant('dry.one');
        $recordId = $this->saveRecord($user);
        $actionId = $this->visitAction('qa_dry_plain');
        $before = $this->footprint($actionId);

        $result = $this->asAdminReader()->dryRunAction($actionId, null, VersionRef::record($recordId, 1));

        $outcome = $result['outcome'];
        self::assertTrue($outcome['planned']);
        $preview = $this->onlyPreview($outcome);
        self::assertSame('email', $preview['type']);
        self::assertSame((int) $user->getId(), $preview['recipient_user_id']);
        self::assertSame('Hi QA dry.one', $preview['subject'], 'The subject is shown as it would be sent.');
        $executeAt = $preview['execute_at'];
        self::assertIsString($executeAt);
        self::assertEqualsWithDelta(time() + 86400, (new \DateTimeImmutable($executeAt))->getTimestamp(), 300, 'A job "after 1 day" is dated a day from now.');
        self::assertSame($before, $this->footprint($actionId), 'A dry run writes no job, no trigger log, no counter and no audit row.');
    }

    public function testADryRunOfARandomizedActionDrawsNothingAndKeepsTheSequence(): void
    {
        $user = $this->participant('dry.random');
        $recordId = $this->saveRecord($user);
        $blocks = [];
        foreach (['qadryrandoma001', 'qadryrandomb002', 'qadryrandomc003'] as $index => $key) {
            $blocks[] = $this->block($key, [$this->emailJob('qadryrandjob' . $index . '01')]);
        }
        $action = $this->action('qa_dry_random', $this->config($blocks, [
            ActionConfig::RANDOMIZE => true,
            ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1],
        ]));
        $action->setRandomSeed('00112233445566778899aabbccddeeff');
        $this->em->flush();
        $actionId = (int) $action->getId();
        $before = $this->footprint($actionId);

        $first = $this->asAdminReader()->dryRunAction($actionId, (int) $user->getId(), VersionRef::record($recordId, 1));
        $second = $this->asAdminReader()->dryRunAction($actionId, (int) $user->getId(), VersionRef::record($recordId, 1));

        self::assertTrue($first['outcome']['planned']);
        $arm = self::asList(self::asArray($first['outcome'])['arm'] ?? []);
        self::assertCount(1, $arm, 'The caller who may see arms is told which block the draw picked.');
        self::assertSame($arm, self::asList(self::asArray($second['outcome'])['arm'] ?? []), 'Without a draw being stored the same position is read again.');
        self::assertSame($before, $this->footprint($actionId), 'A dry run draws nothing: no count, no assignment, no sequence row.');

        $this->saveRecord($user);
        $position = $this->db()->fetchOne("SELECT position FROM action_random_sequences WHERE id_actions = :id AND sequence = 'real'", ['id' => $actionId]);
        self::assertSame(1, self::coerceInt($position), 'The first real participant takes position 1: the dry runs did not use the sequence.');
    }

    public function testACallerWithoutTheGrantOnTheActionGetsNotFound(): void
    {
        $user = $this->participant('dry.nogrant');
        $recordId = $this->saveRecord($user);
        $actionId = $this->visitAction('qa_dry_nogrant');
        $persona = $this->persona('dry.nogrant.staff', ['admin.action.read']);
        $this->actAs((int) $persona['user']->getId());
        $service = $this->service(AdminActionReader::class);

        $this->assertRefused(fn () => $service->dryRunAction($actionId, null, VersionRef::record($recordId, 1)), Response::HTTP_NOT_FOUND, 'action_not_found');
        $this->assertRefused(fn () => $service->dryRunAction($actionId, (int) $user->getId(), null), Response::HTTP_NOT_FOUND, 'action_not_found');
    }

    public function testARecordNeedsTheHistoryRightOfItsTable(): void
    {
        $user = $this->participant('dry.history');
        $recordId = $this->saveRecord($user);
        $actionId = $this->visitAction('qa_dry_history');
        $tableId = $this->tableId();
        $persona = $this->persona('dry.history.staff', ['admin.action.read']);
        $this->grants()->grantActionAccess($persona['role'], $actionId, DataAccessSecurityService::PERMISSION_READ);
        $this->grants()->grantDataTableAccess($persona['role'], $tableId, DataAccessSecurityService::PERMISSION_READ);
        $personaId = (int) $persona['user']->getId();
        $this->actAs($personaId);
        $service = $this->service(AdminActionReader::class);
        $before = $this->footprint($actionId);

        $this->assertRefused(fn () => $service->dryRunAction($actionId, null, VersionRef::record($recordId, 1)), Response::HTTP_NOT_FOUND, 'record_not_found');
        self::assertSame($before, $this->footprint($actionId), 'Nothing was planned for a caller who is refused.');

        // The history of a record is read with the right to update its table: a second role of the same person gives it.
        $historyRole = $this->grants()->createRole('qa_dry_history_reader');
        $this->grants()->grantDataTableAccess($historyRole, $tableId, DataAccessSecurityService::PERMISSION_UPDATE);
        $this->grants()->assignRoleToUser($persona['user'], $historyRole);
        $this->em->clear();
        $this->actAs($personaId);
        $result = $this->service(AdminActionReader::class)->dryRunAction($actionId, null, VersionRef::record($recordId, 1));
        self::assertTrue($result['outcome']['planned'], 'With the right on the table the same call answers.');
    }

    public function testAPersonTheCallerMayNotReachIsNotFound(): void
    {
        $groups = new GroupFactory($this->em);
        $reachable = $groups->createGroup('qa_dry_reach_a');
        $unreachable = $groups->createGroup('qa_dry_reach_b');
        $inReach = $this->participant('dry.reach.in', [$reachable]);
        $outOfReach = $this->participant('dry.reach.out', [$unreachable]);
        $actionId = $this->visitAction('qa_dry_reach');
        $persona = $this->persona('dry.reach.staff', ['admin.action.read']);
        $this->grants()->grantActionAccess($persona['role'], $actionId, DataAccessSecurityService::PERMISSION_READ);
        $this->grants()->grantGroupAccess($persona['role'], (int) $reachable->getId(), DataAccessSecurityService::PERMISSION_READ);
        $inReachId = (int) $inReach->getId();
        $outOfReachId = (int) $outOfReach->getId();
        $this->em->clear();
        $this->actAs((int) $persona['user']->getId());
        $service = $this->service(AdminActionReader::class);

        $this->assertRefused(fn () => $service->dryRunAction($actionId, $outOfReachId, null), Response::HTTP_NOT_FOUND, 'user_not_found');
        $result = $service->dryRunAction($actionId, $inReachId, null);
        self::assertSame($inReachId, $this->onlyPreview($result['outcome'])['recipient_user_id']);
    }

    public function testARecordOfAnotherTableIsRefused(): void
    {
        $user = $this->participant('dry.othertable');
        $otherRecord = $this->saveRecord($user, [], 'qa_dry_other_table');
        $actionId = $this->visitAction('qa_dry_othertable');
        $reader = $this->asAdminReader();

        $this->assertRefused(fn () => $reader->dryRunAction($actionId, null, VersionRef::record($otherRecord, 1)), Response::HTTP_BAD_REQUEST, 'record_not_in_action_table');
    }

    public function testARecordOfOneParticipantWithAnotherUserIdIsRefused(): void
    {
        $owner = $this->participant('dry.owner');
        $other = $this->participant('dry.other');
        $recordId = $this->saveRecord($owner);
        $actionId = $this->visitAction('qa_dry_mismatch');
        $reader = $this->asAdminReader();

        $this->assertRefused(fn () => $reader->dryRunAction($actionId, (int) $other->getId(), VersionRef::record($recordId, 1)), Response::HTTP_BAD_REQUEST, 'dry_run_inputs_mismatch');
        $result = $reader->dryRunAction($actionId, (int) $owner->getId(), VersionRef::record($recordId, 1));
        self::assertTrue($result['outcome']['planned'], 'The matching pair is fine.');
    }

    public function testAMalformedOrMissingInputIsRefused(): void
    {
        $owner = $this->participant('dry.malformed');
        $recordId = $this->saveRecord($owner);
        $actionId = $this->visitAction('qa_dry_malformed');
        $reader = $this->asAdminReader();

        $this->assertRefused(fn () => $reader->dryRunAction($actionId, null, 'not a reference'), Response::HTTP_BAD_REQUEST, 'invalid_record_ref');
        $this->assertRefused(fn () => $reader->dryRunAction($actionId, null, 'page:' . $recordId . '@v1'), Response::HTTP_BAD_REQUEST, 'invalid_record_ref');
        $this->assertRefused(fn () => $reader->dryRunAction($actionId + 100000, null, null), Response::HTTP_NOT_FOUND, 'action_not_found');
    }

    public function testAnActionMarkedDeletedCannotBeDryRun(): void
    {
        $user = $this->participant('dry.deleted');
        $recordId = $this->saveRecord($user);
        $actionId = $this->visitAction('qa_dry_deleted');
        $this->asAdmin()->deleteAction($actionId);
        $reader = $this->asAdminReader();

        $this->assertRefused(fn () => $reader->dryRunAction($actionId, null, VersionRef::record($recordId, 1)), Response::HTTP_NOT_FOUND, 'action_not_found');
    }
}

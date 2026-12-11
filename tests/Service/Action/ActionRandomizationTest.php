<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Repository\LookupCodeSql;
use App\Tests\Support\Cli\ChildProcessEnv;
use App\Util\ActionConfig;
use App\Service\Action\ActionRandomizer;
use App\Service\Action\SeededDraw;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * Randomization of actions (contracts C9, C17): sticky and per-trigger modes, counts, seeded sequences, the account of
 * the method, and the row lock that keeps concurrent draws apart (P3-A4, P3-A15).
 *
 * Pinned behaviour: a participant's first draw is reused for every later trigger in sticky mode and drawn again in
 * per-trigger mode; every action draws from its own sequence; the even presentation counts participants once; the same
 * seed and the same arrival order give the same assignments; the sequence row is locked while a draw is made, so
 * concurrent draws never share a position and no count is lost (real processes, really committed).
 */
final class ActionRandomizationTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private const BLOCKS = ['qarandblockaaaaa', 'qarandblockbbbbb', 'qarandblockccccc'];
    private const SEED = '00112233445566778899aabbccddeeff';

    private ?Connection $committed = null;
    private int $raceActionId = 0;

    protected function tearDown(): void
    {
        if ($this->committed !== null) {
            if ($this->raceActionId > 0) {
                // Cascades to the sequences, counts and assignments of the action.
                $this->committed->executeStatement('DELETE FROM actions WHERE id = :id', ['id' => $this->raceActionId]);
            }
            $this->committed->close();
        }
        parent::tearDown();
    }

    /**
     * A randomized action that draws one block of the given ones for every participant who submits the QA table.
     *
     * @param list<string>|null $blockKeys
     * @param array<string, mixed> $randomizer settings of the draw (`even_presentation`, `random_elements`)
     * @param array<string, mixed> $extra further settings of the action (`randomization_mode`)
     */
    private function randomAction(string $name, ?array $blockKeys = null, array $randomizer = [], array $extra = [], string $seed = self::SEED): int
    {
        $blocks = [];
        foreach ($blockKeys ?? self::BLOCKS as $index => $blockKey) {
            $blocks[] = $this->block($blockKey, [$this->emailJob('qarandjob' . $index . 'xxxxxx')]);
        }
        $action = $this->action($name, $this->config($blocks, [
            ActionConfig::RANDOMIZE => true,
            ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1] + $randomizer,
        ] + $extra));
        $action->setRandomSeed($seed);
        $this->em->flush();

        return (int) $action->getId();
    }

    /** @return array<string, int> picked count per block key */
    private function countsOf(int $actionId): array
    {
        $counts = [];
        foreach ($this->db()->fetchAllAssociative('SELECT block_key, picked_count FROM action_randomization_counts WHERE id_actions = :id ORDER BY block_key', ['id' => $actionId]) as $row) {
            $counts[self::asString($row['block_key'])] = self::coerceInt($row['picked_count']);
        }

        return $counts;
    }

    /**
     * @return array{block_keys: list<string>, sequence: string, position: int, method: string, algorithm: string, action_ref: string}|null
     */
    private function assignmentOf(int $actionId, int $userId): ?array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT block_keys, sequence, position, method, algorithm, action_ref FROM action_assignments WHERE id_actions = :action AND id_users = :user',
            ['action' => $actionId, 'user' => $userId],
        );
        if ($row === false) {
            return null;
        }
        $keys = [];
        foreach (self::asList(json_decode(self::asString($row['block_keys']), true)) as $key) {
            $keys[] = self::asString($key);
        }

        return [
            'block_keys' => $keys,
            'sequence' => self::asString($row['sequence']),
            'position' => self::coerceInt($row['position']),
            'method' => self::asString($row['method']),
            'algorithm' => self::asString($row['algorithm']),
            'action_ref' => self::asString($row['action_ref']),
        ];
    }

    private function sequencePosition(int $actionId, string $sequence = 'real'): ?int
    {
        $position = $this->db()->fetchOne('SELECT position FROM action_random_sequences WHERE id_actions = :id AND sequence = :sequence', ['id' => $actionId, 'sequence' => $sequence]);

        return $position === false ? null : self::coerceInt($position);
    }

    private function assignmentCount(int $actionId): int
    {
        return self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM action_assignments WHERE id_actions = :id', ['id' => $actionId]));
    }

    public function testStickyModeGivesTheSameBlockOnTwoSubmissions(): void
    {
        $user = $this->participant('rand.sticky');
        $actionId = $this->randomAction('qa_rand_sticky');

        $this->saveRecord($user);
        $this->saveRecord($user);

        $jobs = $this->jobRows($actionId);
        self::assertCount(2, $jobs, 'Each submission is a record of its own and planned its job.');
        $blocks = $this->blockKeysOf($jobs);
        self::assertSame($blocks[0], $blocks[1], 'Sticky: the same participant gets the same block on the second submission.');
        self::assertSame($jobs[0]['arm'], $jobs[1]['arm']);
        self::assertSame([$blocks[0]], array_values($this->json($jobs[0]['arm'])), 'The pick is stored on the job (`arm`).');

        self::assertSame(1, $this->assignmentCount($actionId));
        self::assertSame(1, array_sum($this->countsOf($actionId)), 'The count went up once, for the first draw only.');
        self::assertSame(1, $this->sequencePosition($actionId), 'The second submission did not consume a position.');
    }

    public function testAnotherActionDrawsOnItsOwn(): void
    {
        $user = $this->participant('rand.own');
        $first = $this->randomAction('qa_rand_own_a', null, [], [], self::SEED);
        $second = $this->randomAction('qa_rand_own_b', null, [], [], 'ffeeddccbbaa99887766554433221100');

        $this->saveRecord($user);

        foreach ([$first, $second] as $actionId) {
            self::assertSame(1, $this->assignmentCount($actionId), 'Each action stored its own assignment of the participant.');
            self::assertSame(1, array_sum($this->countsOf($actionId)), 'Each action counted its own draw.');
            self::assertSame(1, $this->sequencePosition($actionId), 'Each action draws from its own sequence.');
        }
    }

    public function testPerTriggerModeDrawsEveryTimeAndKeepsTheLatestPick(): void
    {
        $user = $this->participant('rand.pertrigger');
        $actionId = $this->randomAction('qa_rand_per_trigger', null, [], ['randomization_mode' => 'per_trigger']);

        for ($submission = 1; $submission <= 6; ++$submission) {
            $this->saveRecord($user);
        }

        self::assertSame(6, $this->sequencePosition($actionId), 'Every trigger drew again.');
        self::assertSame(6, array_sum($this->countsOf($actionId)));
        self::assertSame(1, $this->assignmentCount($actionId), 'The participant has one assignment row: the latest draw.');
        $assignment = $this->assignmentOf($actionId, (int) $user->getId());
        self::assertNotNull($assignment);
        self::assertSame(6, $assignment['position']);
        $jobs = $this->jobRows($actionId);
        self::assertCount(6, $jobs, 'Each submission is a record of its own, so each planned its job.');
        $latest = $jobs[5];
        self::assertSame($assignment['block_keys'], array_values($this->json($latest['arm'])), 'The row keeps the pick of the latest draw, which is the arm of the latest job.');
    }

    public function testEvenPresentationCountsParticipantsOnceInStickyMode(): void
    {
        $actionId = $this->randomAction('qa_rand_even', null, [ActionConfig::RANDOMIZER_EVEN_PRESENTATION => true]);

        $users = [];
        for ($index = 1; $index <= 6; ++$index) {
            $users[$index] = $this->participant('rand.even.' . $index);
        }
        foreach ([1, 2, 3] as $index) {
            $this->saveRecord($users[$index]);
        }
        self::assertSame(array_fill_keys(self::BLOCKS, 1), $this->countsOf($actionId), 'The first three participants see one block each.');

        $this->saveRecord($users[1]);
        self::assertSame(array_fill_keys(self::BLOCKS, 1), $this->countsOf($actionId), 'A second submission of a participant does not count again.');

        foreach ([4, 5, 6] as $index) {
            $this->saveRecord($users[$index]);
        }
        self::assertSame(array_fill_keys(self::BLOCKS, 2), $this->countsOf($actionId), 'The even presentation fills the blocks evenly.');
        $assignment = $this->assignmentOf($actionId, (int) $users[4]->getId());
        self::assertNotNull($assignment);
        self::assertSame(ActionRandomizer::METHOD_EVEN_PRESENTATION, $assignment['method']);
    }

    public function testAnAdminSaveKeepsTheCountsAndTheAssignments(): void
    {
        $user = $this->participant('rand.adminsave');
        $actionId = $this->randomAction('qa_rand_admin_save');
        $this->saveRecord($user);
        $counts = $this->countsOf($actionId);
        $assignment = $this->assignmentOf($actionId, (int) $user->getId());
        self::assertSame(1, array_sum($counts));
        self::assertNotNull($assignment);

        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_rand_admin_save_renamed', 'queued_jobs' => 'keep']);

        self::assertSame($counts, $this->countsOf($actionId), 'A save of the action keeps the counts.');
        self::assertSame($assignment, $this->assignmentOf($actionId, (int) $user->getId()), 'A save of the action keeps the assignments.');
        self::assertSame(1, $this->sequencePosition($actionId));
    }

    public function testTheSameSeedAndTheSameArrivalOrderGiveTheSameAssignments(): void
    {
        $first = $this->randomAction('qa_rand_repeat_a', null, [], [], self::SEED);
        $second = $this->randomAction('qa_rand_repeat_b', null, [], [], self::SEED);

        $users = [];
        for ($index = 1; $index <= 8; ++$index) {
            $users[$index] = $this->participant('rand.repeat.' . $index);
        }
        // The same arrival order for both actions: every submission triggers both.
        foreach ($users as $user) {
            $this->saveRecord($user);
        }

        foreach ($users as $index => $user) {
            $one = $this->assignmentOf($first, (int) $user->getId());
            $two = $this->assignmentOf($second, (int) $user->getId());
            self::assertNotNull($one);
            self::assertNotNull($two);
            self::assertSame($one['block_keys'], $two['block_keys'], 'Participant ' . $index . ': the same seed and arrival order give the same blocks.');
            self::assertSame($index, $one['position'], 'Positions follow the order of arrival.');
            self::assertSame(ActionRandomizer::ALGORITHM, $one['algorithm']);
            self::assertMatchesRegularExpression('/^action:' . $first . '@v\d+$/', $one['action_ref'], 'The assignment names the version of the action it was drawn under.');
        }
        self::assertSame($this->countsOf($first), $this->countsOf($second));
    }

    public function testTheSummaryNamesMethodBlocksDrawnCountModeAndSeed(): void
    {
        $actionId = $this->randomAction('qa_rand_summary', null, [ActionConfig::RANDOMIZER_EVEN_PRESENTATION => true]);
        $this->saveRecord($this->participant('rand.summary'));

        $detail = $this->asAdminReader()->getActionById($actionId);

        $summary = self::asString($detail['randomization_summary'] ?? null);
        self::assertStringContainsString('3 blocks', $summary);
        self::assertStringContainsString('assigned 1 of them', $summary, 'It names how many blocks are drawn.');
        self::assertStringContainsString('even presentation', $summary, 'It names the method.');
        self::assertStringContainsString('Mode: sticky', $summary);
        self::assertStringContainsString(self::SEED, $summary, 'It names the seed.');
        self::assertStringContainsString('hmac-sha256-v1', $summary, 'It names the algorithm.');
        self::assertStringContainsString('1 real participant has been assigned', $summary);
        self::assertStringContainsString('Limits of blinding', $summary, 'It lists what blinding does not hide (C19).');
        self::assertSame(self::SEED, $detail['random_seed']);

        $this->asAdmin()->updateAction($actionId, ['config' => $this->config(
            array_map(fn (string $key, int $index): array => $this->block($key, [$this->keyedEmailJob($key, 'qarandjob' . $index . 'xxxxxx')]), self::BLOCKS, array_keys(self::BLOCKS)),
            [ActionConfig::RANDOMIZE => true, ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 2], 'randomization_mode' => 'per_trigger'],
        ), 'queued_jobs' => 'keep', 'randomization_change' => 'confirm']);
        $changed = self::asString($this->asAdminReader()->getActionById($actionId)['randomization_summary'] ?? null);
        self::assertStringContainsString('assigned 2 of them', $changed);
        self::assertStringContainsString('seeded random draw', $changed);
        self::assertStringContainsString('Mode: per trigger', $changed);
        self::assertStringContainsString('Allocation change confirmed', self::coerceString($this->db()->fetchOne("SELECT label FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id AND label IS NOT NULL ORDER BY version DESC LIMIT 1", ['id' => $actionId])));
        self::assertStringContainsString('Allocation changes after participants were assigned: version', $changed, 'The summary lists the confirmed change.');
    }

    public function testAnUnrandomizedActionHasNoSummary(): void
    {
        $actionId = (int) $this->action('qa_rand_none', $this->config([$this->block('qarandplainblock1', [$this->emailJob('qarandplainjob001')])]))->getId();
        $this->asAdmin()->updateAction($actionId, ['name' => 'qa_rand_none_b']);

        $detail = $this->asAdminReader()->getActionById($actionId);
        self::assertFalse($detail['randomized']);
        self::assertArrayNotHasKey('randomization_summary', $detail);
    }

    // -- concurrency: real processes, really committed ----------------------

    private function committedConnection(): Connection
    {
        $source = $this->em->getConnection()->getParams();

        return $this->committed ??= DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => self::asString($source['host'] ?? '127.0.0.1'),
            'port' => self::asInt($source['port'] ?? 3306),
            'user' => self::asString($source['user'] ?? ''),
            'password' => self::asString($source['password'] ?? ''),
            'dbname' => self::asString($source['dbname'] ?? ''),
            'charset' => 'utf8mb4',
        ]);
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startDraw(int $actionId): array
    {
        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2) . '/Support/Cli/draw_for_action.php',
            (string) $actionId,
            self::SEED,
            implode(',', self::BLOCKS),
            '-',
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ChildProcessEnv::forTestKernel());
        self::assertIsResource($process, 'The draw process must start.');

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $draw
     *
     * @return array{ok: bool, position?: int, blocks?: list<string>, error?: string}
     */
    private function finishDraw(array $draw): array
    {
        $output = (string) stream_get_contents($draw['pipes'][1]);
        $errors = (string) stream_get_contents($draw['pipes'][2]);
        fclose($draw['pipes'][1]);
        fclose($draw['pipes'][2]);
        proc_close($draw['process']);

        $lines = array_values(array_filter(array_map('trim', explode("\n", $output))));
        $decoded = json_decode($lines === [] ? '' : $lines[count($lines) - 1], true);
        self::assertIsArray($decoded, "The draw printed no result.\nstdout: $output\nstderr: $errors");

        $result = ['ok' => ($decoded['ok'] ?? false) === true];
        if (isset($decoded['position'])) {
            $result['position'] = self::coerceInt($decoded['position']);
        }
        if (isset($decoded['blocks'])) {
            $blocks = [];
            foreach (self::asList($decoded['blocks']) as $block) {
                $blocks[] = self::asString($block);
            }
            $result['blocks'] = $blocks;
        }
        if (isset($decoded['error'])) {
            $result['error'] = self::asString($decoded['error']);
        }

        return $result;
    }

    private function waitUntilBlocked(int $waiters): void
    {
        $deadline = microtime(true) + 60.0;
        while (microtime(true) < $deadline) {
            try {
                $waiting = $this->committedConnection()->fetchOne("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'");
            } catch (\Throwable) {
                sleep(8); // no permission to look: give the other processes time to reach the lock

                return;
            }
            if (self::coerceInt($waiting) >= $waiters) {
                return;
            }
            usleep(100_000);
        }
        self::fail('The draws never reached the row lock of the sequence.');
    }

    public function testConcurrentDrawsNeverShareAPositionAndLoseNoCount(): void
    {
        $db = $this->committedConnection();
        $triggerId = $this->triggerTypeId('finished');
        $db->executeStatement(
            'INSERT INTO actions (name, id_action_trigger_types, random_seed) VALUES (:name, :trigger, :seed)',
            ['name' => 'qa_race_' . bin2hex(random_bytes(4)), 'trigger' => $triggerId, 'seed' => self::SEED],
        );
        $this->raceActionId = self::coerceInt($db->lastInsertId());
        $db->executeStatement('INSERT INTO action_random_sequences (id_actions, sequence, position) VALUES (:id, \'real\', 0)', ['id' => $this->raceActionId]);

        // The lock of the sequence row is held while the draws start, as a draw holds it while it works: every
        // process has to wait for its turn.
        $db->beginTransaction();
        $position = $db->fetchOne('SELECT position FROM action_random_sequences WHERE id_actions = :id AND sequence = \'real\' FOR UPDATE', ['id' => $this->raceActionId]);
        self::assertSame(0, self::coerceInt($position));

        $draws = [];
        for ($index = 0; $index < 3; ++$index) {
            $draws[] = $this->startDraw($this->raceActionId);
        }
        $this->waitUntilBlocked(3);
        $db->commit();

        $positions = [];
        $picked = [];
        foreach ($draws as $draw) {
            $result = $this->finishDraw($draw);
            self::assertTrue($result['ok'], 'A draw failed: ' . json_encode($result));
            $positions[] = $result['position'] ?? -1;
            foreach ($result['blocks'] ?? [] as $block) {
                $picked[] = $block;
            }
        }
        sort($positions);

        self::assertSame([1, 2, 3], $positions, 'Concurrent draws never share a position.');
        self::assertSame(3, self::coerceInt($db->fetchOne('SELECT position FROM action_random_sequences WHERE id_actions = :id AND sequence = \'real\'', ['id' => $this->raceActionId])));
        $counted = self::coerceInt($db->fetchOne('SELECT COALESCE(SUM(picked_count), 0) FROM action_randomization_counts WHERE id_actions = :id', ['id' => $this->raceActionId]));
        self::assertSame(3, $counted, 'No count is lost.');
        self::assertCount(3, $picked);
        // The draws are the ones the seed gives for positions 1, 2 and 3 (reproducible whatever the order of arrival).
        $expected = [];
        foreach ([1, 2, 3] as $position) {
            $expected = array_merge($expected, SeededDraw::pick(self::SEED, 'real', $position, self::BLOCKS, 1));
        }
        $actual = $picked;
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
    }
}

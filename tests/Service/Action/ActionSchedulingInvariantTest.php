<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Entity\Lookup;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Util\ActionConfig;
use App\Service\Auth\ProfileService;
use App\Service\CMS\Admin\AdminTestClockService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Core\UserClock;
use App\Tests\Support\Action\InvariantSetup;
use App\Tests\Support\Action\InvariantSnapshot;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The scheduler's invariants over random setups and histories (step 23, P3-A20).
 *
 * From a fixed seed the test builds 200 random actions (randomized or not, sticky or per trigger, one to three blocks of one or
 * two jobs, stop rules, jobs after days, after hours and at 07:00 local time) and lets six participants (two of them test
 * participants) act on each: records are saved, the action is edited (renamed, its blocks and jobs reordered and copied, a
 * block removed, its texts or a schedule changed, with each answer to the queued-jobs question and with the confirmation of
 * an arm change), paused and resumed (with time passing in between), a participant changes timezone, a record is deleted, a
 * test clock jumps, due jobs run, a stop rule fires. After every step it asserts what must always hold:
 *
 *  - no two live jobs share action version, record, position keys and recipient;
 *  - what identifies a job (action version, record, position, arm, recipient) never changes, and no job disappears;
 *  - a participant's picked blocks never change (sticky mode), not even through a confirmed arm change;
 *  - every job names the action version and the record it was planned from;
 *  - nothing changes without a reason: new jobs come only with a trigger log, texts and cancellations only with a new version
 *    of the action, dates only with a timezone move, status changes only where the step may change them, and a refused edit
 *    writes nothing;
 *  - a paused action plans nothing.
 *
 * Every history is played twice in two sets of tables and users; the two runs must give the same jobs and trigger logs.
 * The clock is frozen, so every date compares exactly.
 */
#[Group('time-sensitive')]
#[Group('golden')]
final class ActionSchedulingInvariantTest extends QaKernelTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithActionPlanning;

    private const SEED = 20261128;
    private const SETUPS = 200;
    private const SHARE_SIZE = 20;
    private const ZONES = ['Europe/Zurich', 'America/New_York', 'Asia/Tokyo', 'Europe/London'];
    private const FROZEN = '2026-12-01 08:00:00 UTC';
    private const STEPS = ['save', 'save', 'edit', 'edit', 'edit', 'edit', 'pause', 'pause', 'resume', 'resume', 'timezone', 'delete_record', 'skip', 'skip', 'wait', 'tick', 'tick', 'tick', 'stop', 'stop'];
    /** Short stretches of a history that a random order of steps rarely produces: a pause with time passing and a resume, due jobs running. */
    private const EPISODES = [['pause', 'wait', 'resume'], ['pause', 'save', 'resume'], ['wait', 'tick'], ['skip', 'tick']];
    private const EDITS = ['rename', 'reorder', 'copy_block', 'copy_job', 'text', 'text', 'schedule', 'schedule', 'remove_block'];
    private const DECISIONS = ['keep', 'cancel', 'apply_text'];

    /** The cases the histories must reach, with what each one shows. */
    private const COVERED = [
        'arm_lock_asked' => 'an edit that changes the arms of a randomized action with real participants answers 409 randomization_locked',
        'arm_change_confirmed' => 'and goes through once it is confirmed, leaving every assignment as it was',
        'queued_decision_asked' => 'an edit with queued jobs asks what to do with them',
        'apply_text_refused' => 'a change that is more than text cannot be applied to the queued jobs',
        'text_applied' => 'a text change is applied to the queued jobs',
        'queued_cancelled' => 'cancel marks the queued jobs deleted',
        'copy_rekeyed' => 'a copied block or job is saved with keys of its own',
        'paused_save' => 'a save while the action is paused plans nothing',
        'overdue_asked' => 'a resume asks what to do with the jobs that fell due',
        'job_ran' => 'a due job runs on the tick',
        'stop_fired' => 'a stop rule cancels the queued jobs',
        'record_deleted' => 'a deleted record cancels its queued jobs',
        'timezone_moved' => 'a move to another timezone changes the date of a queued job',
        'test_assignment' => 'a test participant draws from the test sequence',
    ];

    /**
     * The setups are played in shares of {@see self::SHARE_SIZE}, one test each, so that they can run side by side (all 200 in
     * one test take five minutes). Each share names the cases its histories must reach; together they name every case.
     */
    private const SHARES = [
        0 => ['arm_lock_asked', 'arm_change_confirmed', 'queued_decision_asked'],
        1 => ['apply_text_refused', 'overdue_asked'],
        2 => ['queued_cancelled', 'test_assignment'],
        3 => ['copy_rekeyed'],
        4 => ['timezone_moved', 'text_applied'],
        5 => ['paused_save'],
        6 => ['queued_decision_asked'],
        7 => ['text_applied'],
        8 => ['stop_fired', 'job_ran'],
        9 => ['record_deleted'],
    ];

    /** @var array<string, int> how often each case of {@see self::COVERED} was reached */
    private array $coverage = [];

    /** The time the frozen clock shows now. */
    private int $now = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freeze((int) strtotime(self::FROZEN));
    }

    /** Put the frozen clock at a time; every setup starts at the same one, so the two runs compare exactly. */
    private function freeze(int $timestamp): void
    {
        $this->now = $timestamp;
        static::mockTime('@' . $timestamp);
    }

    public function testEveryCaseBelongsToAShare(): void
    {
        self::assertEqualsCanonicalizing(array_keys(self::COVERED), array_values(array_unique(array_merge(...self::SHARES))));
        self::assertSame(self::SETUPS, count(self::SHARES) * self::SHARE_SIZE);
    }

    public function testSetups000To019KeepTheInvariants(): void
    {
        $this->playShare(0);
    }

    public function testSetups020To039KeepTheInvariants(): void
    {
        $this->playShare(1);
    }

    public function testSetups040To059KeepTheInvariants(): void
    {
        $this->playShare(2);
    }

    public function testSetups060To079KeepTheInvariants(): void
    {
        $this->playShare(3);
    }

    public function testSetups080To099KeepTheInvariants(): void
    {
        $this->playShare(4);
    }

    public function testSetups100To119KeepTheInvariants(): void
    {
        $this->playShare(5);
    }

    public function testSetups120To139KeepTheInvariants(): void
    {
        $this->playShare(6);
    }

    public function testSetups140To159KeepTheInvariants(): void
    {
        $this->playShare(7);
    }

    public function testSetups160To179KeepTheInvariants(): void
    {
        $this->playShare(8);
    }

    public function testSetups180To199KeepTheInvariants(): void
    {
        $this->playShare(9);
    }

    /** Play one share of the setups twice, compare the two runs, and check that it reached its cases. */
    private function playShare(int $share): void
    {
        $from = $share * self::SHARE_SIZE;
        $first = $this->play('a', $from);
        $reached = $this->coverage;
        $second = $this->play('b', $from);

        self::assertCount(self::SHARE_SIZE, $first);
        foreach ($first as $index => $history) {
            self::assertSame($history, $second[$index], 'The same input history gives the same jobs and trigger logs (setup ' . $index . ').');
        }

        // The seed is fixed, so what the histories reach is fixed too: a run that never met a case proves nothing about it.
        $missing = [];
        foreach (self::SHARES[$share] as $case) {
            if (($reached[$case] ?? 0) === 0) {
                $missing[] = $case . ' (' . self::COVERED[$case] . ')';
            }
        }
        self::assertSame([], $missing, 'The share reached every case it stands for; reached: ' . var_export($reached, true));
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The history
    // ---------------------------------------------------------------------------------------------------------------

    /** @return array<int, string> one canonical account of every setup of the share that starts at `$from` */
    private function play(string $run, int $from): array
    {
        $pool = $this->pool($run);
        $histories = [];
        for ($i = $from; $i < $from + self::SHARE_SIZE; ++$i) {
            $histories[$i] = $this->playSetup($run, $i, $pool);
        }

        return $histories;
    }

    /** @return list<array{id: int, test: bool}> four real and two test participants, in four timezones */
    private function pool(string $run): array
    {
        $pool = [];
        for ($n = 0; $n < 6; ++$n) {
            $user = $this->participantIn('inv.' . $run . '.' . $n, self::ZONES[$n % count(self::ZONES)], [], $n >= 4);
            $pool[] = ['id' => (int) $user->getId(), 'test' => $n >= 4];
        }
        $this->em->clear();

        return $pool;
    }

    /** @param list<array{id: int, test: bool}> $pool */
    private function playSetup(string $run, int $i, array $pool): string
    {
        $this->freeze((int) strtotime(self::FROZEN));
        $rng = new Randomizer(new Mt19937(self::SEED + $i));
        $name = sprintf('qa_inv_%s_%03d', $run, $i);
        $randomized = $rng->getInt(0, 2) === 0;
        $sticky = $rng->getInt(0, 4) > 0;
        $stopName = $name . '_stop';
        $stopTableId = $rng->getInt(0, 3) === 0 ? $this->tableId($stopName) : null;
        $tableId = $this->tableId($name);

        $built = $this->newConfig($rng, $run, $i, $randomized, $sticky, $stopTableId);
        $created = $this->asAdmin()->createAction([
            'name' => $name,
            'id_action_trigger_types' => $this->triggerTypeId('finished'),
            'id_data_tables' => $tableId,
            'config' => $built['config'],
            'translations' => $built['translations'],
        ]);
        $actionId = self::coerceInt($created['id']);
        $this->db()->executeStatement('UPDATE actions SET random_seed = :seed WHERE id = :id', [
            'seed' => str_pad(dechex(self::SEED + $i), 32, '0', STR_PAD_LEFT),
            'id' => $actionId,
        ]);
        $this->em->clear();

        $setup = new InvariantSetup(
            sprintf('run %s setup %03d', $run, $i),
            $name,
            $actionId,
            $name,
            $tableId,
            $stopTableId === null ? null : $stopName,
            $randomized,
            $sticky,
        );
        $slots = array_flip(array_column($pool, 'id'));
        $account = [];

        // Every history starts with a participant who submits, so there is something to plan.
        $steps = ['save'];
        for ($n = $rng->getInt(2, 4); $n > 0; --$n) {
            $steps[] = self::STEPS[$rng->getInt(0, count(self::STEPS) - 1)];
        }
        if ($rng->getInt(0, 1) === 1) {
            array_splice($steps, $rng->getInt(1, count($steps)), 0, self::EPISODES[$rng->getInt(0, count(self::EPISODES) - 1)]);
        }
        foreach ($steps as $number => $kind) {
            $before = $this->capture($setup);
            $detail = match ($kind) {
                'save' => $this->stepSave($setup, $rng, $pool, $before),
                'edit' => $this->stepEdit($setup, $rng, $before),
                'pause' => $this->stepPause($setup, $before),
                'resume' => $this->stepResume($setup, $rng, $before),
                'timezone' => $this->stepTimezone($setup, $rng, $pool, $before),
                'delete_record' => $this->stepDeleteRecord($setup, $rng, $pool, $before),
                'skip' => $this->stepSkip($setup, $rng, $pool, $before),
                'wait' => $this->stepWait($setup, $rng, $before),
                'tick' => $this->stepTick($setup, $before),
                default => $this->stepStop($setup, $rng, $pool, $before),
            };
            $account[] = $number . ':' . $kind . ' ' . $detail . ' => ' . $this->describe($setup, $this->capture($setup), $slots);
        }

        $account[] = 'logs: ' . implode('; ', $this->logLines($setup, $slots));

        return implode("\n", $account);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The steps
    // ---------------------------------------------------------------------------------------------------------------

    /** @param list<array{id: int, test: bool}> $pool */
    private function stepSave(InvariantSetup $setup, Randomizer $rng, array $pool, InvariantSnapshot $before): string
    {
        $participant = $pool[$rng->getInt(0, count($pool) - 1)];
        $recordId = $this->saveRecord($participant['id'], [], $setup->tableName);
        $setup->records[$participant['id']][] = $recordId;
        $setup->record($recordId);

        $after = $this->capture($setup);
        $newJobs = count(array_diff_key($after->jobs, $before->jobs));
        $this->assertStep($setup, 'save', $before, $after, ['revisions' => [0], 'logs' => 1, 'new_jobs' => !$before->paused, 'status' => [], 'dates' => false, 'texts' => false]);
        if ($before->paused) {
            self::assertSame(0, $newJobs, $setup->label . ': a paused action plans nothing');
            $this->reach('paused_save');
        }
        if ($participant['test'] && isset($after->assignments[$participant['id']])) {
            $this->reach('test_assignment');
        }

        return 'by ' . ($participant['test'] ? 'test' : 'real') . ' participant, new jobs ' . $newJobs;
    }

    private function stepEdit(InvariantSetup $setup, Randomizer $rng, InvariantSnapshot $before): string
    {
        $variant = self::EDITS[$rng->getInt(0, count(self::EDITS) - 1)];
        $data = $this->editData($setup, $rng, $variant);
        $queued = count(array_filter($before->jobs, static fn (array $job): bool => $job['status'] === 'queued'));
        $decision = self::DECISIONS[$rng->getInt(0, count(self::DECISIONS) - 1)];
        $extra = $queued > 0 && $rng->getInt(0, 4) > 0 ? ['queued_jobs' => $decision] : [];

        $asked = [];
        for ($try = 0;; ++$try) {
            self::assertLessThan(5, $try, $setup->label . ': an edit settles within a few questions (' . $variant . ')');
            try {
                $this->asAdmin()->updateAction($setup->actionId, $data + $extra);
                break;
            } catch (ServiceException $e) {
                $this->em->clear();
                self::assertEquals($before, $this->capture($setup), $setup->label . ': a refused edit (' . $e->getMessage() . ') writes nothing');
                $asked[] = $e->getMessage();
                if ($e->getMessage() === 'randomization_locked') {
                    $extra['randomization_change'] = 'confirm';
                    $this->reach('arm_lock_asked');
                } elseif ($e->getMessage() === 'queued_jobs_decision_required') {
                    $extra['queued_jobs'] = $decision;
                    $this->reach('queued_decision_asked');
                } elseif ($e->getMessage() === 'apply_text_not_possible') {
                    $extra['queued_jobs'] = 'keep';
                    $this->reach('apply_text_refused');
                } else {
                    throw $e;
                }
            }
        }
        $this->em->clear();

        $after = $this->capture($setup);
        $delta = $after->revisions - $before->revisions;
        self::assertContains($delta, [0, 1], $setup->label . ': an edit writes at most one version');
        $used = $extra['queued_jobs'] ?? 'none';
        $this->assertStep($setup, 'edit ' . $variant, $before, $after, [
            'revisions' => [$delta],
            'logs' => 0,
            'new_jobs' => false,
            'status' => $delta === 1 && $used === 'cancel' ? ['queued>deleted'] : [],
            'dates' => false,
            'texts' => $delta === 1 && $used === 'apply_text',
        ]);
        if ($delta === 1 && $used === 'cancel') {
            foreach ($before->jobs as $id => $job) {
                if ($job['status'] === 'queued') {
                    self::assertSame('deleted', $after->jobs[$id]['status'], $setup->label . ': cancel marks every queued job deleted');
                    $this->reach('queued_cancelled');
                }
            }
        }
        if ($delta === 1 && ($extra['randomization_change'] ?? null) === 'confirm') {
            self::assertSame($before->assignments, array_intersect_key($after->assignments, $before->assignments), $setup->label . ': a confirmed arm change leaves every assignment as it was');
            $this->reach('arm_change_confirmed');
        }
        if ($delta === 1 && ($variant === 'copy_block' || $variant === 'copy_job')) {
            $this->reach('copy_rekeyed');
        }
        if ($delta === 1 && $used === 'apply_text' && $variant === 'text' && self::transitions($before, $after, 'queued', 'queued') > 0) {
            foreach ($before->jobs as $id => $job) {
                if ($job['status'] === 'queued' && $job['subject'] !== $after->jobs[$id]['subject']) {
                    $this->reach('text_applied');
                }
            }
        }

        return $variant . ' (' . ($asked === [] ? 'no question' : implode(', ', $asked)) . ') with ' . $used . ', version +' . $delta;
    }

    private function stepPause(InvariantSetup $setup, InvariantSnapshot $before): string
    {
        $this->asAdmin()->pauseAction($setup->actionId);
        $this->em->clear();
        $after = $this->capture($setup);
        $this->assertStep($setup, 'pause', $before, $after, ['revisions' => $before->paused ? [0] : [1], 'logs' => 0, 'new_jobs' => false, 'status' => [], 'dates' => false, 'texts' => false]);
        self::assertTrue($after->paused, $setup->label . ': the action is paused');

        return $before->paused ? 'already paused' : 'paused';
    }

    private function stepResume(InvariantSetup $setup, Randomizer $rng, InvariantSnapshot $before): string
    {
        $asked = '';
        try {
            $this->asAdmin()->resumeAction($setup->actionId, null);
        } catch (ServiceException $e) {
            self::assertSame('overdue_decision_required', $e->getMessage());
            $this->em->clear();
            self::assertEquals($before, $this->capture($setup), $setup->label . ': a refused resume writes nothing');
            $asked = $rng->getInt(0, 1) === 1 ? 'send' : 'skip';
            $this->asAdmin()->resumeAction($setup->actionId, $asked);
            $this->reach('overdue_asked');
        }
        $this->em->clear();
        $after = $this->capture($setup);
        $this->assertStep($setup, 'resume', $before, $after, [
            'revisions' => $before->paused ? [1] : [0],
            'logs' => 0,
            'new_jobs' => false,
            'status' => ['queued>skipped', 'queued>done', 'queued>failed'],
            'dates' => false,
            'texts' => false,
        ]);
        self::assertFalse($after->paused, $setup->label . ': the action is running again');

        return $before->paused ? 'resumed' . ($asked === '' ? '' : ' with ' . $asked) : 'was not paused';
    }

    /** @param list<array{id: int, test: bool}> $pool */
    private function stepTimezone(InvariantSetup $setup, Randomizer $rng, array $pool, InvariantSnapshot $before): string
    {
        $participant = $pool[$rng->getInt(0, count($pool) - 1)];
        $zone = self::ZONES[$rng->getInt(0, count(self::ZONES) - 1)];
        $lookup = $this->em->getRepository(Lookup::class)->findOneBy(['typeCode' => LookupService::TIMEZONES, 'lookupCode' => $zone]);
        self::assertInstanceOf(Lookup::class, $lookup);
        $user = $this->em->find(User::class, $participant['id']);
        self::assertInstanceOf(User::class, $user);
        $this->service(ProfileService::class)->updateTimezone($user, (int) $lookup->getId());
        $this->em->clear();

        $after = $this->capture($setup);
        $this->assertStep($setup, 'timezone', $before, $after, ['revisions' => [0], 'logs' => 0, 'new_jobs' => false, 'status' => [], 'dates' => true, 'texts' => false]);
        foreach ($before->jobs as $id => $job) {
            if ($job['date'] !== $after->jobs[$id]['date']) {
                $this->reach('timezone_moved');
            }
        }

        return 'to ' . $zone;
    }

    /** @param list<array{id: int, test: bool}> $pool */
    private function stepDeleteRecord(InvariantSetup $setup, Randomizer $rng, array $pool, InvariantSnapshot $before): string
    {
        $owners = array_values(array_filter($pool, static fn (array $p): bool => ($setup->records[$p['id']] ?? []) !== []));
        if ($owners === []) {
            return 'no record';
        }
        $owner = $owners[$rng->getInt(0, count($owners) - 1)];
        $recordId = array_pop($setup->records[$owner['id']]);
        self::assertIsInt($recordId);
        $this->service(DataService::class)->deleteData($setup->tableId, $recordId, false);
        $this->em->clear();

        $after = $this->capture($setup);
        $this->assertStep($setup, 'delete_record', $before, $after, ['revisions' => [0], 'logs' => 0, 'new_jobs' => false, 'status' => ['queued>deleted'], 'dates' => false, 'texts' => false]);
        if (self::transitions($before, $after, 'queued', 'deleted') > 0) {
            $this->reach('record_deleted');
        }

        return 'of ' . $setup->record($recordId);
    }

    /** @param list<array{id: int, test: bool}> $pool */
    private function stepSkip(InvariantSetup $setup, Randomizer $rng, array $pool, InvariantSnapshot $before): string
    {
        $testers = array_values(array_filter($pool, static fn (array $p): bool => $p['test']));
        $tester = $testers[$rng->getInt(0, count($testers) - 1)];
        $this->actAs($this->admin());
        $this->service(AdminTestClockService::class)->set($tester['id'], '1d', false);
        $this->em->clear();

        $this->assertStep($setup, 'skip', $before, $this->capture($setup), ['revisions' => [0], 'logs' => 0, 'new_jobs' => false, 'status' => [], 'dates' => false, 'texts' => false]);

        return 'clock of a test participant +1d';
    }

    /** Time passes for everybody: the frozen clock moves on by some hours, so jobs "after 3 hours" fall due. */
    private function stepWait(InvariantSetup $setup, Randomizer $rng, InvariantSnapshot $before): string
    {
        $hours = $rng->getInt(2, 30);
        $this->freeze($this->now + $hours * 3600);

        $this->assertStep($setup, 'wait', $before, $this->capture($setup), ['revisions' => [0], 'logs' => 0, 'new_jobs' => false, 'status' => [], 'dates' => false, 'texts' => false]);

        return $hours . ' hours pass';
    }

    /** Run the jobs of the action that are due on their owner's clock, the way the runner claims them: never the jobs of a paused action. */
    private function stepTick(InvariantSetup $setup, InvariantSnapshot $before): string
    {
        $ran = 0;
        if (!$before->paused) {
            $clock = $this->service(UserClock::class);
            foreach ($this->jobRows($setup->actionId, 'queued') as $job) {
                $owner = $job['id_users'] === null ? null : self::coerceInt($job['id_users']);
                $due = new \DateTimeImmutable(self::asString($job['date_to_be_executed']), new \DateTimeZone('UTC'));
                if ($due <= $clock->now($owner)) {
                    $this->runJob(self::coerceInt($job['id']));
                    ++$ran;
                }
            }
        }

        $this->assertStep($setup, 'tick', $before, $this->capture($setup), ['revisions' => [0], 'logs' => 0, 'new_jobs' => false, 'status' => ['queued>done', 'queued>skipped', 'queued>failed'], 'dates' => false, 'texts' => false]);
        if ($ran > 0) {
            $this->reach('job_ran');
        }

        return 'ran ' . $ran;
    }

    /** @param list<array{id: int, test: bool}> $pool */
    private function stepStop(InvariantSetup $setup, Randomizer $rng, array $pool, InvariantSnapshot $before): string
    {
        if ($setup->stopTableName === null) {
            return 'no stop rule';
        }
        $participant = $pool[$rng->getInt(0, count($pool) - 1)];
        $this->saveRecord($participant['id'], ['qa_answer' => 'done'], $setup->stopTableName);

        $after = $this->capture($setup);
        $this->assertStep($setup, 'stop', $before, $after, ['revisions' => [0], 'logs' => 0, 'new_jobs' => false, 'status' => ['queued>deleted'], 'dates' => false, 'texts' => false]);
        if (self::transitions($before, $after, 'queued', 'deleted') > 0) {
            $this->reach('stop_fired');
        }

        return 'form finished';
    }

    private function reach(string $case): void
    {
        $this->coverage[$case] = ($this->coverage[$case] ?? 0) + 1;
    }

    /** How many jobs went from one status to the other between two snapshots. */
    private static function transitions(InvariantSnapshot $before, InvariantSnapshot $after, string $from, string $to): int
    {
        $count = 0;
        foreach ($before->jobs as $id => $job) {
            if ($job['status'] === $from && ($after->jobs[$id]['status'] ?? null) === $to) {
                ++$count;
            }
        }

        return $count;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // What an edit sends
    // ---------------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> the fields of the update */
    private function editData(InvariantSetup $setup, Randomizer $rng, string $variant): array
    {
        $detail = $this->asAdminReader()->getActionById($setup->actionId);
        $config = self::asArray($detail['config']);
        $blocks = array_map(static fn (mixed $block): array => self::asArray($block), self::asList($config[ActionConfig::BLOCKS]));

        switch ($variant) {
            case 'rename':
                return ['name' => $setup->nextName()];
            case 'text':
                $version = $setup->nextTextVersion();
                $translations = [];
                foreach ($blocks as $block) {
                    foreach (self::asList($block[ActionConfig::JOBS]) as $job) {
                        $notification = self::asArray(self::asArray($job)[ActionConfig::NOTIFICATION]);
                        foreach ([ActionConfig::SUBJECT, ActionConfig::BODY] as $field) {
                            $translations[] = ['id_languages' => $this->languageId(), 'translation_key' => self::asString($notification[$field]), 'content' => 'Text v' . $version . ' ' . $field];
                        }
                    }
                }

                return ['translations' => $translations];
            case 'reorder':
                $blocks = array_reverse($blocks);
                foreach ($blocks as $index => $block) {
                    $block[ActionConfig::JOBS] = array_reverse(self::asList($block[ActionConfig::JOBS]));
                    $blocks[$index] = $block;
                }
                break;
            case 'copy_block':
                $blocks[] = $blocks[0];
                break;
            case 'copy_job':
                $jobs = self::asList($blocks[0][ActionConfig::JOBS]);
                $jobs[] = $jobs[0];
                $blocks[0][ActionConfig::JOBS] = $jobs;
                break;
            case 'schedule':
                $jobs = self::asList($blocks[0][ActionConfig::JOBS]);
                $job = self::asArray($jobs[0]);
                $job[ActionConfig::SCHEDULE_TIME] = self::afterDays($rng->getInt(3, 9));
                $jobs[0] = $job;
                $blocks[0][ActionConfig::JOBS] = $jobs;
                break;
            default: // remove_block
                if (count($blocks) > 1) {
                    array_pop($blocks);
                }
        }
        $config[ActionConfig::BLOCKS] = $blocks;

        return ['config' => $config];
    }

    /**
     * @return array{config: array<string, mixed>, translations: list<array{id_languages: int, translation_key: string, content: string}>}
     */
    private function newConfig(Randomizer $rng, string $run, int $i, bool $randomized, bool $sticky, ?int $stopTableId): array
    {
        $count = $randomized ? $rng->getInt(2, 3) : $rng->getInt(1, 3);
        $blocks = [];
        $translations = [];
        for ($b = 0; $b < $count; ++$b) {
            $blockKey = sprintf('qainvblock%s%03d%d', $run, $i, $b);
            $jobs = [];
            for ($j = 0, $n = $rng->getInt(1, 2); $j < $n; ++$j) {
                $jobKey = sprintf('qainvjob%s%03d%d%d', $run, $i, $b, $j);
                $jobs[] = $this->keyedEmailJob($blockKey, $jobKey, self::scheduleOf($rng->getInt(0, 5)));
                array_push($translations, ...$this->texts($blockKey, $jobKey, 'Subject ' . $b . '.' . $j . ' v1', 'Body ' . $b . '.' . $j . ' v1'));
            }
            $blocks[] = $this->block($blockKey, $jobs);
        }

        $extra = [];
        if ($randomized) {
            $extra[ActionConfig::RANDOMIZE] = true;
            $extra[ActionConfig::RANDOMIZER] = [
                ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1,
                ActionConfig::RANDOMIZER_EVEN_PRESENTATION => $rng->getInt(0, 1) === 1,
            ];
            $extra['randomization_mode'] = $sticky ? 'sticky' : 'per_trigger';
        }
        if ($stopTableId !== null) {
            $extra[ActionConfig::STOP_RULES] = [['kind' => ActionConfig::STOP_RULE_FORM_FINISHED, 'data_table_id' => $stopTableId]];
        }

        return ['config' => $this->config($blocks, $extra), 'translations' => $translations];
    }

    /** @return array<string, mixed> */
    private static function scheduleOf(int $kind): array
    {
        return match ($kind) {
            0 => self::afterDays(1),
            1 => self::afterDays(2),
            2 => self::afterHours(3),
            3 => self::afterHours(26),
            5 => self::immediately(),
            default => self::afterDays(1) + [ActionConfig::SEND_ON_DAY_AT => '07:00'],
        };
    }

    // ---------------------------------------------------------------------------------------------------------------
    // What is looked at
    // ---------------------------------------------------------------------------------------------------------------

    private function capture(InvariantSetup $setup): InvariantSnapshot
    {
        $jobs = [];
        foreach ($this->jobRows($setup->actionId) as $row) {
            $email = $this->json($row['config'])['email'] ?? null;
            $jobs[self::coerceInt($row['id'])] = [
                'status' => self::asString($row['status']),
                'reason' => self::coerceString($row['reason'] ?? ''),
                'date' => self::asString($row['date_to_be_executed']),
                'user' => $row['id_users'] === null ? null : self::coerceInt($row['id_users']),
                'action_ref' => self::coerceString($row['action_ref'] ?? ''),
                'record_ref' => self::coerceString($row['record_ref'] ?? ''),
                'position' => self::coerceString($row['position'] ?? ''),
                'arm' => self::coerceString($row['arm'] ?? ''),
                'attempt' => self::coerceInt($row['attempt']),
                'subject' => is_array($email) ? self::coerceString($email['subject'] ?? '') : '',
            ];
        }

        $assignments = [];
        foreach ($this->db()->fetchAllAssociative('SELECT id_users, block_keys FROM action_assignments WHERE id_actions = :id ORDER BY id_users', ['id' => $setup->actionId]) as $row) {
            $assignments[self::coerceInt($row['id_users'])] = self::coerceString($row['block_keys']);
        }

        return new InvariantSnapshot(
            $jobs,
            $assignments,
            self::coerceInt($this->db()->fetchOne("SELECT COUNT(*) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id", ['id' => $setup->actionId])),
            self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM action_trigger_logs WHERE id_actions = :id', ['id' => $setup->actionId])),
            self::coerceInt($this->db()->fetchOne('SELECT COUNT(*) FROM actions WHERE id = :id AND paused_at IS NOT NULL', ['id' => $setup->actionId])) === 1,
        );
    }

    /**
     * What must hold after every step, and what this step may change.
     *
     * @param array{revisions: list<int>, logs: int, new_jobs: bool, status: list<string>, dates: bool, texts: bool} $allow
     */
    private function assertStep(InvariantSetup $setup, string $what, InvariantSnapshot $before, InvariantSnapshot $after, array $allow): void
    {
        $at = $setup->label . ', ' . $what . ': ';

        self::assertContains($after->revisions - $before->revisions, $allow['revisions'], $at . 'versions of the action');
        self::assertSame($allow['logs'], $after->logs - $before->logs, $at . 'trigger logs: every plan says what it did, and nothing else writes one');
        $new = array_diff_key($after->jobs, $before->jobs);
        if (!$allow['new_jobs']) {
            self::assertSame([], array_keys($new), $at . 'no new jobs');
        }
        if ($new !== []) {
            self::assertSame(1, $after->logs - $before->logs, $at . 'new jobs come with a trigger log');
        }

        foreach ($before->jobs as $id => $old) {
            self::assertArrayHasKey($id, $after->jobs, $at . 'a job is never removed');
            $now = $after->jobs[$id];
            foreach (['user', 'action_ref', 'record_ref', 'position', 'arm'] as $identity) {
                self::assertSame($old[$identity], $now[$identity], $at . 'job ' . $id . ': ' . $identity . ' never changes');
            }
            if ($old['status'] !== $now['status']) {
                self::assertContains($old['status'] . '>' . $now['status'], $allow['status'], $at . 'job ' . $id . ': the status change is one this step may make');
            } else {
                self::assertSame($old['reason'], $now['reason'], $at . 'job ' . $id . ': the reason only changes with the status');
            }
            if ($old['date'] !== $now['date']) {
                self::assertTrue($allow['dates'] && $old['status'] === 'queued' && $now['status'] === 'queued', $at . 'job ' . $id . ': only a timezone move changes the date of a queued job');
            }
            if ($old['subject'] !== $now['subject']) {
                self::assertTrue($allow['texts'] && $old['status'] === 'queued', $at . 'job ' . $id . ': only "apply text" changes the text of a queued job');
            }
        }

        foreach ($before->assignments as $user => $keys) {
            self::assertArrayHasKey($user, $after->assignments, $at . 'an assignment is never removed');
            if ($setup->sticky) {
                self::assertSame($keys, $after->assignments[$user], $at . 'a participant keeps the blocks they were assigned');
            }
        }

        $this->assertSound($setup, $at, $after);
    }

    /** What is true of the jobs at any moment: they name their version and record, and no two live ones are the same. */
    private function assertSound(InvariantSetup $setup, string $at, InvariantSnapshot $state): void
    {
        $seen = [];
        foreach ($state->jobs as $id => $job) {
            self::assertMatchesRegularExpression('/^action:' . $setup->actionId . '@v[1-9]\d*$/', $job['action_ref'], $at . 'job ' . $id . ' names the action version it was planned from');
            self::assertMatchesRegularExpression('/^record:[1-9]\d*@v[1-9]\d*$/', $job['record_ref'], $at . 'job ' . $id . ' names the record version it was planned from');
            self::assertNotSame('', $job['position'], $at . 'job ' . $id . ' has a position');
            if ($job['status'] === 'deleted') {
                continue;
            }
            // The keys identify a job; the indexes of the position are for display only (C17).
            $position = json_decode($job['position'], true);
            $keys = is_array($position)
                ? implode('/', [self::coerceString($position['block_key'] ?? ''), self::coerceString($position['job_key'] ?? ''), self::coerceString($position['reminder_key'] ?? ''), self::coerceString($position['iteration'] ?? 0)])
                : $job['position'];
            $identity = implode('|', [$job['action_ref'], $job['record_ref'], $keys, $job['user'] ?? 'external']);
            self::assertArrayNotHasKey($identity, $seen, $at . 'jobs ' . ($seen[$identity] ?? '?') . ' and ' . $id . ' are the same job planned twice');
            $seen[$identity] = $id;
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // The account that two runs are compared by
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * @param array<int, int> $slots participant slot by id
     */
    private function describe(InvariantSetup $setup, InvariantSnapshot $state, array $slots): string
    {
        $jobs = [];
        foreach ($state->jobs as $job) {
            $jobs[] = implode(',', [
                $job['status'],
                $job['reason'],
                (string) ((int) strtotime($job['date'] . ' UTC') - (int) strtotime(self::FROZEN)),
                $job['user'] === null ? 'x' : 'u' . ($slots[$job['user']] ?? '?'),
                $this->canonicalRef($setup, $job['action_ref']),
                $this->canonicalRef($setup, $job['record_ref']),
                $this->canonicalKeys($setup, $job['position']),
                $this->canonicalKeys($setup, $job['arm']),
                (string) $job['attempt'],
                $job['subject'],
            ]);
        }
        $assignments = [];
        foreach ($state->assignments as $user => $keys) {
            $assignments[] = 'u' . ($slots[$user] ?? '?') . '=' . $this->canonicalKeys($setup, $keys);
        }

        return sprintf('jobs[%s] assigned[%s] versions=%d logs=%d paused=%d', implode(' ', $jobs), implode(' ', $assignments), $state->revisions, $state->logs, $state->paused ? 1 : 0);
    }

    /**
     * @param array<int, int> $slots participant slot by id
     * @return list<string>
     */
    private function logLines(InvariantSetup $setup, array $slots): array
    {
        $lines = [];
        foreach ($this->triggerLogRows($setup->actionId) as $log) {
            $outcome = $this->json($log['outcome']);
            $lines[] = implode(',', [
                self::asString($log['trigger_type']),
                $this->canonicalRef($setup, self::coerceString($log['action_ref'] ?? '')),
                $this->canonicalRef($setup, self::coerceString($log['record_ref'] ?? '')),
                ($outcome['planned'] ?? false) === true ? 'planned' : 'not planned',
                self::coerceString($outcome['reason'] ?? ''),
                $log['id_users'] === null ? 'x' : 'u' . ($slots[self::coerceInt($log['id_users'])] ?? '?'),
            ]);
        }

        return $lines;
    }

    /** `action:12@v3` becomes `a@v3` and `record:55@v1` becomes the label of the record, `r2@v1`. */
    private function canonicalRef(InvariantSetup $setup, string $ref): string
    {
        if (preg_match('/^action:\d+@(v\d+)$/', $ref, $match) === 1) {
            return 'a@' . $match[1];
        }
        if (preg_match('/^record:(\d+)@(v\d+)$/', $ref, $match) === 1) {
            return $setup->record((int) $match[1]) . '@' . $match[2];
        }

        return $ref;
    }

    /** The keys in a JSON text (a position, the picked blocks), named by the order the setup met them in. */
    private function canonicalKeys(InvariantSetup $setup, string $json): string
    {
        return (string) preg_replace_callback('/[a-z0-9]{12,32}/', static fn (array $m): string => $setup->key($m[0]), $json);
    }
}

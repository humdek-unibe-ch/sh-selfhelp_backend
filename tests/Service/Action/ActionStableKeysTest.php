<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\Action;

use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Util\ActionConfig;
use App\Service\Action\ActionKeyService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keys identify, positions do not (contract C17, step 5; P3-A22): blocks, jobs and reminders carry keys the server keeps; the
 * picks of a participant, the queued jobs, the translations and the apply-text matching follow the keys, so reordering changes
 * nothing for anybody who was assigned. A copy gets a key of its own. Once real participants were assigned, a save that changes
 * what a block may draw (add, remove or re-key a block, change how many are drawn) asks for a confirmation first; an assignment
 * of a test participant never counts.
 */
#[Group('security')]
final class ActionStableKeysTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;

    private const BLOCK_A = 'qakeysblocka0001';
    private const JOB_A = 'qakeysjoba00001';
    private const BLOCK_B = 'qakeysblockb0001';
    private const BLOCK_C = 'qakeysblockc0001';

    /** @return array<string, mixed> */
    private function randomizedConfig(string ...$blocks): array
    {
        $parts = [];
        foreach ($blocks as $block) {
            $parts[] = $this->block($block, [$this->keyedEmailJob($block, 'qakeysjob' . substr($block, -5, 1) . '00001')]);
        }

        return $this->config($parts, [
            ActionConfig::RANDOMIZE => true,
            ActionConfig::RANDOMIZER => [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 1, ActionConfig::RANDOMIZER_EVEN_PRESENTATION => true],
        ]);
    }

    /** @return list<array{id_languages: int, translation_key: string, content: string}> */
    private function allTexts(string $version, string ...$letters): array
    {
        $texts = [];
        foreach ($letters as $letter) {
            array_push($texts, ...$this->texts('qakeysblock' . $letter . '0001', 'qakeysjob' . $letter . '00001', 'Subject ' . strtoupper($letter) . ' ' . $version, 'Body ' . strtoupper($letter) . ' ' . $version));
        }

        return $texts;
    }

    private function twoBlockAction(string $name): int
    {
        $created = $this->asAdmin()->createAction([
            'name' => $name,
            'id_action_trigger_types' => $this->triggerTypeId('finished'),
            'id_data_tables' => $this->tableId(),
            'config' => $this->randomizedConfig(self::BLOCK_A, self::BLOCK_B),
            'translations' => $this->allTexts('v1', 'a', 'b'),
        ]);

        return self::coerceInt($created['id']);
    }

    /** @return list<string> the block keys the participant was assigned */
    private function assignedBlocks(int $actionId, int $userId): array
    {
        $json = $this->db()->fetchOne('SELECT block_keys FROM action_assignments WHERE id_actions = :a AND id_users = :u', ['a' => $actionId, 'u' => $userId]);
        self::assertIsString($json, 'The participant was assigned.');

        return array_map(self::asString(...), self::asList(json_decode($json, true)));
    }

    /** @return array<string, mixed> the job of the participant */
    private function jobOf(int $actionId, int $userId): array
    {
        foreach ($this->jobRows($actionId) as $row) {
            if (self::coerceInt($row['id_users']) === $userId) {
                return $row;
            }
        }
        self::fail('The participant has no job.');
    }

    /**
     * @param array<string, mixed> $job
     */
    private function subjectOf(array $job): string
    {
        $email = $this->json($job['config'])['email'] ?? null;
        self::assertIsArray($email);

        return self::asString($email['subject'] ?? null);
    }

    /**
     * The letter of a block key ('qakeysblocka0001' is A): which of the blocks a participant drew.
     *
     * @param list<string> $arm
     */
    private static function letterOf(array $arm): string
    {
        return strtoupper(substr($arm[0], -5, 1));
    }

    private function expectLocked(callable $call, int $assigned): void
    {
        try {
            $call();
            self::fail('Expected 409 randomization_locked');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_CONFLICT, $e->getCode());
            self::assertSame('randomization_locked', $e->getMessage());
            self::assertSame($assigned, $e->getData()['assigned_count'] ?? null);
        }
    }

    public function testSwappingTwoBlocksKeepsTheArmOfEachParticipantAndApplyTextGivesEachJobItsOwnBlockText(): void
    {
        $actionId = $this->twoBlockAction('qa_keys_swap');
        $first = $this->participant('keys.swap.first');
        $second = $this->participant('keys.swap.second');
        $this->saveRecord($first);
        $this->saveRecord($second);
        $firstId = (int) $first->getId();
        $secondId = (int) $second->getId();
        $firstArm = $this->assignedBlocks($actionId, $firstId);
        $secondArm = $this->assignedBlocks($actionId, $secondId);
        self::assertCount(1, $firstArm);
        self::assertNotSame($firstArm, $secondArm, 'Even presentation: the two participants drew different blocks.');
        self::assertSame('Subject ' . self::letterOf($firstArm) . ' v1', $this->subjectOf($this->jobOf($actionId, $firstId)));
        $versionBefore = self::coerceInt($this->db()->fetchOne("SELECT MAX(version) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id", ['id' => $actionId]));

        // The two blocks change places and both texts are rewritten; no arm lock: nothing about what a block may draw changed.
        $swapped = $this->randomizedConfig(self::BLOCK_B, self::BLOCK_A);
        $this->asAdmin()->updateAction($actionId, ['config' => $swapped, 'translations' => $this->allTexts('v2', 'a', 'b'), 'queued_jobs' => 'apply_text']);

        self::assertSame($firstArm, $this->assignedBlocks($actionId, $firstId), 'The participant keeps the arm.');
        self::assertSame($secondArm, $this->assignedBlocks($actionId, $secondId));
        $firstJob = $this->jobOf($actionId, $firstId);
        $secondJob = $this->jobOf($actionId, $secondId);
        self::assertSame($firstArm[0], $this->json($firstJob['position'])['block_key'] ?? null, 'The job still names its block by key.');
        self::assertSame($secondArm[0], $this->json($secondJob['position'])['block_key'] ?? null);
        self::assertSame('Subject ' . self::letterOf($firstArm) . ' v2', $this->subjectOf($firstJob), 'Each queued job got the new text of its own block.');
        self::assertSame('Subject ' . self::letterOf($secondArm) . ' v2', $this->subjectOf($secondJob));
        self::assertGreaterThan($versionBefore, self::coerceInt($this->db()->fetchOne("SELECT MAX(version) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id", ['id' => $actionId])), 'The save is a version.');

        $blocks = $this->blockKeysIn($this->asAdminReader()->getActionById($actionId));
        self::assertSame([self::BLOCK_B, self::BLOCK_A], $blocks, 'The new order is stored, the keys are the same.');
        foreach (['a', 'b'] as $key) {
            self::assertSame(
                'Subject ' . strtoupper($key) . ' v2',
                $this->db()->fetchOne("SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'action'") . " AND owner_id = :a AND text_key = :k", ['a' => $actionId, 'k' => ActionKeyService::textKey('qakeysblock' . $key . '0001', 'qakeysjob' . $key . '00001', null, 'subject')]),
                'The translation of a block follows the key of its block.',
            );
        }
    }

    public function testACopiedBlockGetsNewKeysAndItsTextsFollow(): void
    {
        $created = $this->asAdmin()->createAction([
            'name' => 'qa_keys_copy',
            'id_action_trigger_types' => $this->triggerTypeId('finished'),
            'id_data_tables' => $this->tableId(),
            'config' => $this->config([$this->block(self::BLOCK_A, [$this->keyedEmailJob(self::BLOCK_A, self::JOB_A)])]),
            'translations' => $this->texts(self::BLOCK_A, self::JOB_A, 'Original subject', 'Original body'),
        ]);
        $actionId = self::coerceInt($created['id']);

        // The editor copies the block: the copy arrives with the key of the original.
        $copy = $this->block(self::BLOCK_A, [$this->keyedEmailJob(self::BLOCK_A, self::JOB_A)]);
        $saved = $this->asAdmin()->updateAction($actionId, ['config' => $this->config([
            $this->block(self::BLOCK_A, [$this->keyedEmailJob(self::BLOCK_A, self::JOB_A)]),
            $copy,
        ])]);

        $config = self::asArray($saved['config']);
        $blocks = self::asList($config[ActionConfig::BLOCKS]);
        self::assertCount(2, $blocks);
        $original = self::asArray($blocks[0]);
        $copied = self::asArray($blocks[1]);
        self::assertSame(self::BLOCK_A, $original['key'], 'The original keeps its key.');
        self::assertNotSame(self::BLOCK_A, $copied['key'], 'The copy got a key of its own.');
        self::assertMatchesRegularExpression(ActionKeyService::KEY_PATTERN, self::asString($copied['key']));
        $copiedJob = self::asArray(self::asList($copied[ActionConfig::JOBS])[0]);
        self::assertNotSame(self::JOB_A, $copiedJob['key'], 'So did the job in it.');

        $subjectKey = ActionKeyService::textKey(self::asString($copied['key']), self::asString($copiedJob['key']), null, 'subject');
        $notification = self::asArray($copiedJob[ActionConfig::NOTIFICATION]);
        self::assertSame($subjectKey, $notification[ActionConfig::SUBJECT], 'The text of the copy points at its own keys.');
        self::assertSame(
            'Original subject',
            $this->db()->fetchOne("SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'action'") . " AND owner_id = :a AND text_key = :k", ['a' => $actionId, 'k' => $subjectKey]),
            'The translations follow the keys: the copy has the text of the original.',
        );
        self::assertSame(
            'Original subject',
            $this->db()->fetchOne("SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'action'") . " AND owner_id = :a AND text_key = :k", ['a' => $actionId, 'k' => ActionKeyService::textKey(self::BLOCK_A, self::JOB_A, null, 'subject')]),
            'The original keeps its own.',
        );
    }

    public function testChangingWhatABlockMayDrawAsksForAConfirmationOnceRealParticipantsWereAssigned(): void
    {
        $actionId = $this->twoBlockAction('qa_keys_lock');
        $participant = $this->participant('keys.lock.real');
        $this->saveRecord($participant);
        $participantId = (int) $participant->getId();
        $assigned = $this->assignedBlocks($actionId, $participantId);
        $versionBefore = self::coerceInt($this->db()->fetchOne("SELECT MAX(version) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id", ['id' => $actionId]));

        $withThirdBlock = ['config' => $this->randomizedConfig(self::BLOCK_A, self::BLOCK_B, self::BLOCK_C), 'translations' => $this->allTexts('v1', 'c')];
        // The participant has a queued job: the arm lock is asked first, before the question about the queued jobs.
        $this->expectLocked(fn () => $this->asAdmin()->updateAction($actionId, $withThirdBlock), 1);
        self::assertSame($versionBefore, self::coerceInt($this->db()->fetchOne("SELECT MAX(version) FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id", ['id' => $actionId])), 'Nothing is written when the lock is asked.');
        self::assertCount(2, $this->blockKeysIn($this->asAdminReader()->getActionById($actionId)));

        $this->expectLocked(fn () => $this->asAdmin()->updateAction($actionId, ['config' => $this->randomizedConfig(self::BLOCK_A)]), 1);
        $rekeyed = $this->randomizedConfig('qakeysrekeyed001', self::BLOCK_B);
        $this->expectLocked(fn () => $this->asAdmin()->updateAction($actionId, ['config' => $rekeyed]), 1);
        $drawTwo = $this->randomizedConfig(self::BLOCK_A, self::BLOCK_B);
        $drawTwo[ActionConfig::RANDOMIZER] = [ActionConfig::RANDOMIZER_RANDOM_ELEMENTS => 2, ActionConfig::RANDOMIZER_EVEN_PRESENTATION => true];
        $this->expectLocked(fn () => $this->asAdmin()->updateAction($actionId, ['config' => $drawTwo]), 1);

        // Confirmed, the next question is the one about the queued jobs.
        try {
            $this->asAdmin()->updateAction($actionId, $withThirdBlock + ['randomization_change' => 'confirm']);
            self::fail('Expected the question about the queued jobs');
        } catch (ServiceException $e) {
            self::assertSame('queued_jobs_decision_required', $e->getMessage());
        }

        $this->asAdmin()->updateAction($actionId, $withThirdBlock + ['randomization_change' => 'confirm', 'queued_jobs' => 'keep']);

        self::assertCount(3, $this->blockKeysIn($this->asAdminReader()->getActionById($actionId)));
        self::assertSame($assigned, $this->assignedBlocks($actionId, $participantId), 'Existing assignments stay.');
        $label = self::asString($this->db()->fetchOne("SELECT label FROM revisions WHERE id_revision_kinds = " . LookupCodeSql::revisionKindId("'action'") . " AND item_id = :id AND label IS NOT NULL ORDER BY version DESC LIMIT 1", ['id' => $actionId]));
        self::assertStringContainsString('Allocation change confirmed', $label, 'The revision records the confirmation.');
        self::assertStringContainsString('1 assigned', $label, 'And how many participants were assigned.');
        $summary = self::asString($this->asAdminReader()->getActionById($actionId)['randomization_summary'] ?? null);
        self::assertStringContainsString('Allocation changes after participants were assigned: version', $summary, 'The summary lists the change with its version.');
    }

    public function testATestParticipantsAssignmentNeverLocksTheArms(): void
    {
        $actionId = $this->twoBlockAction('qa_keys_test_user');
        $tester = $this->participant('keys.lock.test', [], true);
        $this->saveRecord($tester);
        self::assertSame(1, self::coerceInt($this->db()->fetchOne("SELECT COUNT(*) FROM action_assignments WHERE id_actions = :a AND sequence = 'test'", ['a' => $actionId])), 'The test participant drew from the test sequence.');

        $this->asAdmin()->updateAction($actionId, [
            'config' => $this->randomizedConfig(self::BLOCK_A, self::BLOCK_B, self::BLOCK_C),
            'translations' => $this->allTexts('v1', 'c'),
            'queued_jobs' => 'keep',
        ]);

        self::assertCount(3, $this->blockKeysIn($this->asAdminReader()->getActionById($actionId)), 'No confirmation was needed.');
    }

    /**
     * @param array<string, mixed> $detail
     * @return list<string> the block keys of the action, in order
     */
    private function blockKeysIn(array $detail): array
    {
        $keys = [];
        foreach (self::asList(self::asArray($detail['config'])[ActionConfig::BLOCKS]) as $block) {
            $keys[] = self::asString(self::asArray($block)['key']);
        }

        return $keys;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Service\Core\UserClock;
use App\Util\ActionConfig;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Which blocks of a randomized action a participant gets (contracts C9, C17).
 *
 * The draws come from a stored sequence per action and kind of participant (`real` or `test`): draw number *n* is a
 * pure function of the action's seed, the sequence name and *n* (`hmac-sha256-v1`: a Fisher-Yates shuffle of the
 * candidate blocks driven by HMAC-SHA256 blocks), so the same seed and the same arrival order always give the same
 * assignments and a paper can say exactly how they were made. The sequence row is locked while a draw is made, so two
 * concurrent triggers never share a position and the counts of the even presentation never lose an update.
 *
 * Test participants (C11) draw from their own sequence, do not count and are not looked at by the even presentation.
 * In `sticky` mode (the default) a participant's first draw is stored in `action_assignments` and reused for every
 * later trigger; in `per_trigger` mode every trigger draws again and the row keeps the latest pick.
 *
 * The method needs an open transaction (the planner's): a lock is only worth something inside one.
 */
final class ActionRandomizer
{
    public const ALGORITHM = 'hmac-sha256-v1';
    public const METHOD_RANDOM = 'random';
    public const METHOD_EVEN_PRESENTATION = 'even_presentation';
    public const MODE_STICKY = 'sticky';
    public const MODE_PER_TRIGGER = 'per_trigger';
    public const SEQUENCE_REAL = 'real';
    public const SEQUENCE_TEST = 'test';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserClock $clock,
    ) {
    }

    /** Whether the version of the action draws blocks at all. */
    public static function isRandomized(ActionSnapshot $snapshot): bool
    {
        return self::configIsRandomized($snapshot->config);
    }

    /**
     * Whether a config draws blocks at all.
     *
     * @param array<string, mixed> $config
     */
    public static function configIsRandomized(array $config): bool
    {
        return ($config[ActionConfig::RANDOMIZE] ?? false) === true;
    }

    /** The mode of a randomized action: `sticky` unless the config says `per_trigger`. */
    public static function modeOf(ActionSnapshot $snapshot): string
    {
        return self::configMode($snapshot->config);
    }

    /**
     * The mode a config asks for: `sticky` unless it says `per_trigger`.
     *
     * @param array<string, mixed> $config
     */
    public static function configMode(array $config): string
    {
        return ($config['randomization_mode'] ?? null) === self::MODE_PER_TRIGGER ? self::MODE_PER_TRIGGER : self::MODE_STICKY;
    }

    /**
     * The blocks the participant gets for this trigger.
     *
     * @param list<string> $blockKeys the keys of all blocks of the pinned version, in order
     * @param bool $persist false for a dry run: the pick is made as it would be (the next position of the sequence)
     *        and nothing is written or locked
     */
    public function pick(ActionSnapshot $snapshot, array $blockKeys, ?int $userId, bool $persist): RandomPick
    {
        $randomizer = is_array($snapshot->config[ActionConfig::RANDOMIZER] ?? null) ? $snapshot->config[ActionConfig::RANDOMIZER] : [];
        $even = ($randomizer[ActionConfig::RANDOMIZER_EVEN_PRESENTATION] ?? false) === true;
        $elements = max(1, is_numeric($randomizer[ActionConfig::RANDOMIZER_RANDOM_ELEMENTS] ?? null) ? (int) $randomizer[ActionConfig::RANDOMIZER_RANDOM_ELEMENTS] : 1);
        $mode = self::modeOf($snapshot);
        $isTest = $userId !== null && $this->clock->isTestUser($userId);
        $sequence = $isTest ? self::SEQUENCE_TEST : self::SEQUENCE_REAL;
        $method = $even && !$isTest ? self::METHOD_EVEN_PRESENTATION : self::METHOD_RANDOM;
        $db = $this->connection();

        // A stored assignment of a sticky action is simply used again (no lock, no position consumed).
        if ($mode === self::MODE_STICKY && $userId !== null) {
            $stored = $this->assignment($snapshot->id, $userId);
            if ($stored !== null) {
                return new RandomPick($stored['block_keys'], $stored['method'], $stored['sequence'], $stored['position'], $mode, false, $stored['inputs']);
            }
        }

        $position = 0;
        $counts = [];
        if ($persist) {
            $position = $this->lockSequence($snapshot->id, $sequence) + 1;
            // Another trigger of the same participant may have stored the assignment while this one waited for the lock.
            if ($mode === self::MODE_STICKY && $userId !== null) {
                $stored = $this->assignment($snapshot->id, $userId);
                if ($stored !== null) {
                    return new RandomPick($stored['block_keys'], $stored['method'], $stored['sequence'], $stored['position'], $mode, false, $stored['inputs']);
                }
            }
        } else {
            $position = $this->readPosition($snapshot->id, $sequence) + 1;
        }

        if ($blockKeys === []) {
            return new RandomPick([], $method, $sequence, $position, $mode, false, []);
        }

        $candidates = $blockKeys;
        if ($method === self::METHOD_EVEN_PRESENTATION) {
            $counts = $this->counts($snapshot->id, $blockKeys);
            $minimum = min($counts);
            $candidates = array_values(array_filter($blockKeys, static fn (string $key): bool => $counts[$key] === $minimum));
        }

        $picked = SeededDraw::pick($snapshot->randomSeed ?? '', $sequence, $position, $candidates, min($elements, count($candidates)));
        $inputs = ['candidates' => $candidates, 'random_elements' => $elements];
        if ($method === self::METHOD_EVEN_PRESENTATION) {
            $inputs['counts'] = $counts;
        }

        if ($persist) {
            $db->executeStatement(
                'UPDATE action_random_sequences SET position = :position WHERE id_actions = :action AND sequence = :sequence',
                ['position' => $position, 'action' => $snapshot->id, 'sequence' => $sequence],
            );
            if (!$isTest) {
                foreach ($picked as $key) {
                    $db->executeStatement(
                        'INSERT INTO action_randomization_counts (id_actions, block_key, picked_count) VALUES (:action, :key, 1)
                         ON DUPLICATE KEY UPDATE picked_count = picked_count + 1',
                        ['action' => $snapshot->id, 'key' => $key],
                    );
                }
            }
            if ($userId !== null) {
                $this->storeAssignment($snapshot, $userId, $picked, $method, $elements, $sequence, $position, $inputs);
            }
        }

        return new RandomPick($picked, $method, $sequence, $position, $mode, true, $inputs);
    }

    /**
     * Number of participants who hold an assignment of the action in the sequence (the arm lock of C17 and the
     * `assigned_count` of its answer).
     */
    public function assignedCount(int $actionId, string $sequence = self::SEQUENCE_REAL): int
    {
        return $this->intOf($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM action_assignments WHERE id_actions = :action AND sequence = :sequence',
            ['action' => $actionId, 'sequence' => $sequence],
        ));
    }

    /**
     * @return array{block_keys: list<string>, method: string, sequence: string, position: int, inputs: array<string, mixed>}|null
     */
    private function assignment(int $actionId, int $userId): ?array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT block_keys, method, sequence, position, inputs FROM action_assignments WHERE id_actions = :action AND id_users = :user',
            ['action' => $actionId, 'user' => $userId],
        );
        if ($row === false) {
            return null;
        }
        $keys = json_decode(is_string($row['block_keys']) ? $row['block_keys'] : '[]', true);
        $inputs = json_decode(is_string($row['inputs']) ? $row['inputs'] : '{}', true);

        return [
            'block_keys' => is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [],
            'method' => is_string($row['method']) ? $row['method'] : self::METHOD_RANDOM,
            'sequence' => is_string($row['sequence']) ? $row['sequence'] : self::SEQUENCE_REAL,
            'position' => is_numeric($row['position']) ? (int) $row['position'] : 0,
            'inputs' => is_array($inputs) ? $this->stringKeys($inputs) : [],
        ];
    }

    /**
     * @param list<string> $picked
     * @param array<string, mixed> $inputs
     */
    private function storeAssignment(ActionSnapshot $snapshot, int $userId, array $picked, string $method, int $elements, string $sequence, int $position, array $inputs): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO action_assignments (id_actions, id_users, block_keys, method, random_elements, sequence, position, inputs, action_ref, algorithm, assigned_at)
             VALUES (:action, :user, :keys, :method, :elements, :sequence, :position, :inputs, :ref, :algorithm, :at)
             ON DUPLICATE KEY UPDATE block_keys = VALUES(block_keys), method = VALUES(method), random_elements = VALUES(random_elements),
                sequence = VALUES(sequence), position = VALUES(position), inputs = VALUES(inputs), action_ref = VALUES(action_ref),
                algorithm = VALUES(algorithm), assigned_at = VALUES(assigned_at)',
            [
                'action' => $snapshot->id,
                'user' => $userId,
                'keys' => json_encode($picked, JSON_THROW_ON_ERROR),
                'method' => $method,
                'elements' => $elements,
                'sequence' => $sequence,
                'position' => $position,
                'inputs' => json_encode($inputs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'ref' => $snapshot->ref() ?? '',
                'algorithm' => self::ALGORITHM,
                'at' => $this->clock->realNow()->format('Y-m-d H:i:s'),
            ],
        );
    }

    /**
     * The row lock of a draw: makes the row when it is missing, locks it, returns the last position handed out.
     *
     * The row is taken with an exclusive lock from the first statement (`ON DUPLICATE KEY UPDATE` locks an existing row
     * exclusively; an `INSERT IGNORE` of an existing row would take a shared lock first, and two draws that both hold a
     * shared lock and ask for the exclusive one wait for each other: a deadlock). The locking read that follows sees
     * the latest committed position whatever the snapshot of this transaction is.
     */
    private function lockSequence(int $actionId, string $sequence): int
    {
        $db = $this->connection();
        $db->executeStatement(
            'INSERT INTO action_random_sequences (id_actions, sequence, position) VALUES (:action, :sequence, 0)
             ON DUPLICATE KEY UPDATE position = position',
            ['action' => $actionId, 'sequence' => $sequence],
        );

        return $this->intOf($db->fetchOne(
            'SELECT position FROM action_random_sequences WHERE id_actions = :action AND sequence = :sequence FOR UPDATE',
            ['action' => $actionId, 'sequence' => $sequence],
        ));
    }

    private function readPosition(int $actionId, string $sequence): int
    {
        return $this->intOf($this->connection()->fetchOne(
            'SELECT position FROM action_random_sequences WHERE id_actions = :action AND sequence = :sequence',
            ['action' => $actionId, 'sequence' => $sequence],
        ));
    }

    /**
     * @param non-empty-list<string> $blockKeys
     * @return non-empty-array<string, int> the count of every block of the version (0 when it was never picked)
     */
    private function counts(int $actionId, array $blockKeys): array
    {
        $counts = array_fill_keys($blockKeys, 0);
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT block_key, picked_count FROM action_randomization_counts WHERE id_actions = :action',
            ['action' => $actionId],
        ) as $row) {
            $key = is_string($row['block_key']) ? $row['block_key'] : '';
            if (array_key_exists($key, $counts)) {
                $counts[$key] = is_numeric($row['picked_count']) ? (int) $row['picked_count'] : 0;
            }
        }

        return $counts;
    }

    private function intOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<mixed> $values
     * @return array<string, mixed>
     */
    private function stringKeys(array $values): array
    {
        $result = [];
        foreach ($values as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

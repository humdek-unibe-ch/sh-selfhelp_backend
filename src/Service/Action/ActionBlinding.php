<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Exception\ServiceException;
use App\Service\Core\LookupService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blinding of randomized actions (contracts C10 and C19): who may see which arm a participant is in.
 *
 * Without the permission `admin.action.arms.read` the arms of a randomized action stay hidden: the detail, the version
 * history and the comparison of the action answer `403 arms_hidden`; a job shows no arm and no block; the texts of a
 * job of a randomized action are replaced; the trigger log keeps `planned` and the action-level reason only. The
 * blinded surfaces ask this class; none of them decides on its own what counts as randomized.
 *
 * An action counts as randomized when its rows say so now, or when it ever assigned a participant or drew from its
 * sequence (it may have stopped randomizing, but its past arms are still blinded).
 */
final class ActionBlinding
{
    public const HIDDEN_TEXT = 'Hidden (randomized)';
    public const NEUTRAL_GROUP_CHANGE = 'Group change by a randomized action';
    public const ERROR_ARMS_HIDDEN = 'arms_hidden';

    /** The lines of the log of a job that state what happened and nothing of what the job says or whom it is for. */
    private const STATUS_LINES = ['Job executed:', 'Job skipped:', 'Job failed:', 'Job cancelled', 'Job marked as deleted', 'Delivery resolved:'];

    public function __construct(
        private readonly ActionAccessService $access,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** Whether the caller is blinded: they do not hold `admin.action.arms.read`. */
    public function applies(): bool
    {
        return !$this->access->canSeeArms();
    }

    public function isRandomizedAction(int $actionId): bool
    {
        return isset($this->randomizedAmong([$actionId])[$actionId]);
    }

    /**
     * Which of the given actions are randomized.
     *
     * @param list<int> $actionIds
     * @return array<int, true> action id => true
     */
    public function randomizedAmong(array $actionIds): array
    {
        $actionIds = array_values(array_unique(array_filter($actionIds, static fn (int $id): bool => $id > 0)));
        if ($actionIds === []) {
            return [];
        }

        $randomized = [];
        $queries = [
            'SELECT id FROM actions WHERE id IN (:ids) AND config LIKE :needle',
            'SELECT DISTINCT id_actions FROM action_assignments WHERE id_actions IN (:ids)',
            'SELECT DISTINCT id_actions FROM action_random_sequences WHERE id_actions IN (:ids)',
        ];
        foreach ($queries as $sql) {
            $params = ['ids' => $actionIds];
            if (str_contains($sql, ':needle')) {
                $params['needle'] = '%"randomize":true%';
            }
            foreach ($this->connection()->fetchFirstColumn($sql, $params, ['ids' => ArrayParameterType::INTEGER]) as $id) {
                if (is_numeric($id)) {
                    $randomized[(int) $id] = true;
                }
            }
        }

        return $randomized;
    }

    /**
     * The detail, history and comparison of a randomized action are for the roles that may see its arms.
     *
     * @throws ServiceException 403 `arms_hidden`
     */
    public function assertArmsVisible(int $actionId): void
    {
        if ($this->applies() && $this->isRandomizedAction($actionId)) {
            throw new ServiceException(self::ERROR_ARMS_HIDDEN, Response::HTTP_FORBIDDEN, ['code' => self::ERROR_ARMS_HIDDEN]);
        }
    }

    /**
     * A trigger outcome as a blinded reader sees it: whether it planned and the action-level reason, nothing about the
     * arm, the blocks, the picks or the values a condition was judged on.
     *
     * @param array<string, mixed> $outcome
     * @return array<string, mixed>
     */
    public function blindOutcome(array $outcome): array
    {
        $blind = ['planned' => ($outcome['planned'] ?? false) === true, 'blocks' => []];
        if (is_string($outcome['reason'] ?? null)) {
            $blind['reason'] = $outcome['reason'];
        }

        return $blind;
    }

    /**
     * Whether an outcome belongs to a randomized action (a randomized plan names its arm).
     *
     * @param array<string, mixed> $outcome
     */
    public static function outcomeIsRandomized(array $outcome): bool
    {
        return array_key_exists('arm', $outcome);
    }

    /**
     * A job as a blinded reader sees it (list row or detail): a job of a randomized action (it carries the `arm` its
     * participant drew) shows no arm, no block, no texts and no group ids. Applied after the payload came from a cache
     * (rule 3.8), so a holder who read the job first never warms it for a blinded role.
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function blindJobPayload(array $job): array
    {
        if (!$this->applies() || !is_array($job['arm'] ?? null)) {
            return $job;
        }

        $job['arm'] = null;
        $job['arm_hidden'] = true;
        if (is_array($job['position'] ?? null)) {
            $job['position']['block'] = null;
            $job['position']['block_key'] = null;
        }
        if (is_string($job['description'] ?? null) && $job['description'] !== '') {
            $job['description'] = self::HIDDEN_TEXT;
        }
        if (is_string($job['email_subject'] ?? null) && $job['email_subject'] !== '') {
            $job['email_subject'] = self::HIDDEN_TEXT;
        }
        if (is_array($job['config'] ?? null)) {
            $job['config'] = $this->blindJobConfig($job['config']);
        }
        if (is_array($job['transactions'] ?? null)) {
            $transactions = [];
            foreach ($job['transactions'] as $transaction) {
                if (is_array($transaction)) {
                    $transactions[] = self::stringKeyed($transaction);
                }
            }
            $job['transactions'] = $this->neutralizeTransactions($transactions);
        }

        return $job;
    }

    /**
     * A row of a payload with string keys (the rows of a payload are built that way; this states it to the types).
     *
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $row): array
    {
        $keyed = [];
        foreach ($row as $key => $value) {
            $keyed[(string) $key] = $value;
        }

        return $keyed;
    }

    /**
     * The transactions of a job as a blinded reader sees them: what a line of the log may say about the arm is replaced.
     * The group a task job added or removed becomes the neutral text (`add_group <name> for user N` carries the group name,
     * F354); the line that scheduled the job and the snapshot of the job it stores (texts, groups, job name) are cut down
     * to the fact; the lines that state a status stay, without the values a condition was judged on.
     *
     * @param list<array<string, mixed>> $transactions
     * @return list<array<string, mixed>>
     */
    public function blindJobTransactions(int $jobId, array $transactions): array
    {
        if (!$this->applies() || $transactions === [] || !$this->isRandomizedJob($jobId)) {
            return $transactions;
        }

        return $this->neutralizeTransactions($transactions);
    }

    /**
     * @param list<array<string, mixed>> $transactions
     * @return list<array<string, mixed>>
     */
    private function neutralizeTransactions(array $transactions): array
    {
        foreach ($transactions as $index => $transaction) {
            $code = $transaction['transaction_type_code'] ?? null;
            if ($code === LookupService::TRANSACTION_TYPES_EXECUTE_TASK_OK || $code === LookupService::TRANSACTION_TYPES_EXECUTE_TASK_FAIL) {
                $transactions[$index]['transaction_verbal_log'] = self::NEUTRAL_GROUP_CHANGE;
                continue;
            }
            $transactions[$index]['transaction_verbal_log'] = self::blindedLogLine($transaction['transaction_verbal_log'] ?? null);
        }

        return $transactions;
    }

    /**
     * One line of the log of a randomized job as a blinded reader sees it. The stored log is JSON: the line, and for the line
     * that scheduled the job the whole job (its texts, its groups, its name). Only a line that states a status stays, cut
     * before the values a condition was judged on; the line that scheduled the job says only that it did.
     */
    private static function blindedLogLine(mixed $log): string
    {
        $line = is_string($log) ? $log : '';
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $line = is_string($decoded['verbal_log'] ?? null) ? $decoded['verbal_log'] : '';
        }

        $line = rtrim((string) preg_replace('/\s+\{.*$/s', '', $line));
        $kept = str_starts_with($line, 'Job scheduled') ? 'Job scheduled' : self::HIDDEN_TEXT;
        foreach (self::STATUS_LINES as $prefix) {
            if (str_starts_with($line, $prefix)) {
                $kept = $line;
                break;
            }
        }

        return json_encode(['verbal_log' => $kept], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Whether the job was planned for a participant of a randomized action (it carries an `arm`). */
    public function isRandomizedJob(int $jobId): bool
    {
        return $this->connection()->fetchOne('SELECT 1 FROM scheduled_jobs WHERE id = :id AND arm IS NOT NULL', ['id' => $jobId]) !== false;
    }

    /**
     * The history of a user's memberships as a blinded reader sees it: a change made by a job of a randomized action shows
     * the neutral text instead of the job (no group name and no block can be derived from it).
     *
     * @param array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int} $page
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function blindMembershipHistory(array $page): array
    {
        if (!$this->applies()) {
            return $page;
        }

        $jobIds = [];
        foreach ($page['items'] as $item) {
            if (is_int($item['job_id'] ?? null)) {
                $jobIds[] = $item['job_id'];
            }
        }
        if ($jobIds === []) {
            return $page;
        }

        $randomized = [];
        foreach ($this->connection()->fetchFirstColumn(
            'SELECT id FROM scheduled_jobs WHERE id IN (:ids) AND arm IS NOT NULL',
            ['ids' => array_values(array_unique($jobIds))],
            ['ids' => ArrayParameterType::INTEGER],
        ) as $id) {
            if (is_numeric($id)) {
                $randomized[(int) $id] = true;
            }
        }

        foreach ($page['items'] as $index => $item) {
            $jobId = $item['job_id'] ?? null;
            if (is_int($jobId) && isset($randomized[$jobId])) {
                $page['items'][$index]['job_id'] = null;
                $page['items'][$index]['label'] = self::NEUTRAL_GROUP_CHANGE;
            }
        }

        return $page;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private function blindJobConfig(array $config): array
    {
        foreach (['email', 'notification'] as $channel) {
            $section = $config[$channel] ?? null;
            if (!is_array($section)) {
                continue;
            }
            foreach (['subject', 'body'] as $field) {
                if (is_string($section[$field] ?? null) && $section[$field] !== '') {
                    $section[$field] = self::HIDDEN_TEXT;
                }
            }
            if (isset($section['attachments'])) {
                $section['attachments'] = [];
            }
            $config[$channel] = $section;
        }
        if (is_array($config['task'] ?? null)) {
            $config['task']['groups'] = [];
        }
        if (isset($config['plugin_config'])) {
            $config['plugin_config'] = [];
        }

        return $config;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

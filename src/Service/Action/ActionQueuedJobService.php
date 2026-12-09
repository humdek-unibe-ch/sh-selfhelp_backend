<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Entity\ScheduledJob;
use App\Entity\User;
use App\Repository\ScheduledJobRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Util\ActionConfig;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What happens to the queued jobs of an action when the action is edited or deleted (contract C5, rule 6.2d).
 *
 * Queued jobs were planned from a version of the action and name it (`action_ref`). Saving a new version never replans
 * them. The editor decides per save:
 *
 *  - `keep`: they stay as they are, on the old version;
 *  - `cancel`: they are marked deleted (reason `action_changed`) and the audit says why;
 *  - `apply_text`: the texts of the new version are rendered again into the queued jobs. Everything else of a job (date,
 *    recipient, conditions, arm, `action_ref`) stays. It is possible only when the edit leaves the table, the trigger and
 *    the non-text content of every queued position as it was, and keeps the position (its block, job and reminder keys,
 *    C17). Each such job gets an audit row naming the version it was planned from and the version its texts come from.
 */
final class ActionQueuedJobService
{
    public const DECISION_KEEP = 'keep';
    public const DECISION_CANCEL = 'cancel';
    public const DECISION_APPLY_TEXT = 'apply_text';

    /** The note on a job whose texts were rendered again: the version they come from. */
    public const CONFIG_TEXT_REF = 'text_ref';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ScheduledJobRepository $jobs,
        private readonly ActionCleanupService $cleanup,
        private readonly ActionPlanner $planner,
        private readonly ActionJobContentBuilder $content,
        private readonly TransactionService $transactions,
        private readonly CacheService $cache,
    ) {
    }

    /** How many jobs of the action are queued (planned and waiting for their time). */
    public function queuedCount(int $actionId): int
    {
        $count = $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM scheduled_jobs j JOIN lookups s ON s.id = j.id_job_status
              WHERE j.id_actions = :action AND s.lookup_code = :queued',
            ['action' => $actionId, 'queued' => LookupService::SCHEDULED_JOBS_STATUS_QUEUED],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /** @return list<ScheduledJob> */
    public function queuedJobs(int $actionId): array
    {
        return array_values($this->jobs->findQueuedJobsForAction($actionId));
    }

    /**
     * Whether "apply text" can be done for the queued jobs: see the class comment.
     *
     * @param list<ScheduledJob> $queued
     */
    public function applyTextPossible(ActionSnapshot $old, ActionSnapshot $new, array $queued): bool
    {
        if ($old->trigger !== $new->trigger || $old->dataTableId !== $new->dataTableId) {
            return false;
        }

        $verdict = [];
        foreach ($queued as $job) {
            $position = $job->getPosition();
            if ($position === null) {
                return false;
            }
            $key = $this->positionKey($position);
            if (!isset($verdict[$key])) {
                $verdict[$key] = $this->samePosition($old->config, $new->config, $position);
            }
            if (!$verdict[$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Cancel every queued job of the action (the editor chose `cancel`).
     *
     * @return int how many jobs were cancelled
     */
    public function cancel(int $actionId, string $transactionBy): int
    {
        return $this->cleanup->cancelQueuedForAction($actionId, $transactionBy, ActionCleanupService::REASON_ACTION_CHANGED);
    }

    /**
     * Render the texts of the new version into the queued jobs; nothing else of a job changes.
     *
     * @param list<ScheduledJob> $queued
     * @return int how many jobs got new texts
     */
    public function applyText(ActionSnapshot $new, array $queued): int
    {
        $applied = 0;
        foreach ($queued as $job) {
            $position = $job->getPosition();
            $element = $position !== null ? self::elementOf($new->config, $position) : null;
            $recipient = $job->getUser() ?? $job->getSubjectUser();
            if ($element === null || !$recipient instanceof User) {
                continue;
            }

            $texts = $this->content->renderTextsOf($new, $element, $recipient, $this->planner->contextOfJob($job, $new));
            $config = $job->getConfig() ?? [];
            foreach (['email', 'notification'] as $channel) {
                $section = $config[$channel] ?? null;
                if (is_array($section)) {
                    $section['subject'] = $texts['subject'];
                    $section['body'] = $texts['body'];
                    $config[$channel] = $section;
                }
            }
            $config[self::CONFIG_TEXT_REF] = $new->ref();
            $job->setConfig($config);
            $this->entityManager->flush();

            $this->transactions->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'scheduled_jobs',
                $job->getId(),
                false,
                sprintf('Texts applied from %s to a job planned from %s', (string) $new->ref(), (string) $job->getActionRef()),
            );
            $jobCache = $this->cache->withCategory(CacheService::CATEGORY_SCHEDULED_JOBS);
            $jobCache->invalidateItemAndLists('scheduledJob_' . $job->getId());
            $jobCache->invalidateEntityScope(CacheService::ENTITY_SCOPE_SCHEDULED_JOB, (int) $job->getId());
            ++$applied;
        }

        return $applied;
    }

    /**
     * The job or reminder a position names, in the config of one version.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $position `block_key`, `job_key`, `reminder_key`
     * @return array<string, mixed>|null
     */
    public static function elementOf(array $config, array $position): ?array
    {
        $blockKey = $position['block_key'] ?? null;
        $jobKey = $position['job_key'] ?? null;
        $reminderKey = $position['reminder_key'] ?? null;
        $blocks = $config[ActionConfig::BLOCKS] ?? null;
        if (!is_string($blockKey) || !is_string($jobKey) || !is_array($blocks)) {
            return null;
        }

        foreach ($blocks as $block) {
            if (!is_array($block) || ($block['key'] ?? null) !== $blockKey || !is_array($block[ActionConfig::JOBS] ?? null)) {
                continue;
            }
            foreach ($block[ActionConfig::JOBS] as $job) {
                if (!is_array($job) || ($job['key'] ?? null) !== $jobKey) {
                    continue;
                }
                if (!is_string($reminderKey) || $reminderKey === '') {
                    return self::stringKeys($job);
                }
                foreach (is_array($job[ActionConfig::REMINDERS] ?? null) ? $job[ActionConfig::REMINDERS] : [] as $reminder) {
                    if (is_array($reminder) && ($reminder['key'] ?? null) === $reminderKey) {
                        return self::stringKeys($reminder);
                    }
                }

                return null;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $oldConfig
     * @param array<string, mixed> $newConfig
     * @param array<string, mixed> $position
     */
    private function samePosition(array $oldConfig, array $newConfig, array $position): bool
    {
        $old = self::elementOf($oldConfig, $position);
        $new = self::elementOf($newConfig, $position);
        if ($old === null || $new === null) {
            return false;
        }

        return $this->withoutTexts($old) === $this->withoutTexts($new);
    }

    /**
     * The element as canonical JSON without the keys of its texts (and, for a job, without its reminders, which are
     * positions of their own): what "non-text content" compares.
     *
     * @param array<string, mixed> $element
     */
    private function withoutTexts(array $element): string
    {
        unset($element[ActionConfig::REMINDERS]);
        $notification = $element[ActionConfig::NOTIFICATION] ?? null;
        if (is_array($notification)) {
            unset($notification[ActionConfig::SUBJECT], $notification[ActionConfig::BODY]);
            $element[ActionConfig::NOTIFICATION] = $notification;
        }

        return json_encode(ActionRevisionAdapter::canonicalize($element), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
    }

    /** @param array<string, mixed> $position */
    private function positionKey(array $position): string
    {
        return implode('|', [
            is_string($position['block_key'] ?? null) ? $position['block_key'] : '',
            is_string($position['job_key'] ?? null) ? $position['job_key'] : '',
            is_string($position['reminder_key'] ?? null) ? $position['reminder_key'] : '',
        ]);
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private static function stringKeys(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Exception\ServiceException;
use App\Util\ActionConfig;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stable keys of the blocks, jobs and reminders of an action (contract C17).
 *
 * Every block, job and reminder in an action's `config` has a `key` of 12 to 32 characters `[a-z0-9]`. The server
 * assigns one when it is missing, invalid or already used by another element of the same config (a copied block
 * arrives with the key of the original and gets a new one) and never changes one that is fine. Keys, never list
 * positions, identify an element: the picked blocks of a participant, the randomization counts, the position of a job,
 * the matching of "apply the new text to the queued jobs" and the keys of the texts of the action (owner `action` of the text store)
 * (`block_<block key>.job_<job key>.notification.subject`, and for a reminder
 * `block_<block key>.job_<job key>.reminders.<reminder key>.notification.subject`).
 *
 * A text sits under a key the client made up before the server gave the element its real key; {@see normalize()} rewrites
 * such a value to the key based name and tells the caller which texts have to follow (`renames`). A notification field
 * holds only a key: a literal text answers `400 action_text_literal`, and an index based key of older editors
 * (`block_0.job_1.notification.subject`) answers `400 action_text_index_key` (no compatibility path, rule 8.1).
 */
final class ActionKeyService
{
    public const KEY_PATTERN = '/^[a-z0-9]{12,32}$/D';

    /** The shape of the key of a text, with any segments; only the three named parts are read. */
    private const TEXT_KEY_PATTERN = '/^block_([^.\s]+)\.job_([^.\s]+)\.(?:reminders\.([^.\s]+)\.)?notification\.(subject|body)$/D';

    /** The fields of a notification that hold a text key. */
    private const TEXT_FIELDS = ['subject', 'body'];

    /** The answer code of a notification field that holds a text instead of a key. */
    public const TEXT_LITERAL = 'action_text_literal';

    /** The answer code of a text key that names a block, job or reminder by its position. */
    public const TEXT_INDEX_KEY = 'action_text_index_key';

    /**
     * Give every block, job and reminder of the config its key, and rewrite the text keys to follow the keys.
     *
     * @param array<string, mixed> $config the decoded `config` of an action
     * @return array{config: array<string, mixed>, renames: array<string, list<string>>} the config with keys, and
     *         for every old text key the key based names that took its place
     * @throws ServiceException 400 `action_text_literal`, `action_text_index_key`
     */
    public function normalize(array $config): array
    {
        self::assertTextKeys($config);

        $blocks = $config[ActionConfig::BLOCKS] ?? null;
        if (!is_array($blocks)) {
            return ['config' => $config, 'renames' => []];
        }

        /** @var array<string, true> $used */
        $used = [];
        $renames = [];
        $newBlocks = [];

        foreach ($blocks as $blockIndex => $block) {
            if (!is_array($block)) {
                $newBlocks[$blockIndex] = $block;
                continue;
            }
            $block = self::assoc($block);
            $blockKey = $block['key'] = $this->claim($block['key'] ?? null, $used);

            $jobs = $block[ActionConfig::JOBS] ?? null;
            if (is_array($jobs)) {
                $newJobs = [];
                foreach ($jobs as $jobIndex => $job) {
                    if (!is_array($job)) {
                        $newJobs[$jobIndex] = $job;
                        continue;
                    }
                    $job = self::assoc($job);
                    $jobKey = $job['key'] = $this->claim($job['key'] ?? null, $used);

                    $job = $this->rewriteTexts($job, $blockKey, $jobKey, null, $renames);

                    $reminders = $job[ActionConfig::REMINDERS] ?? null;
                    if (is_array($reminders)) {
                        $newReminders = [];
                        foreach ($reminders as $reminderIndex => $reminder) {
                            if (!is_array($reminder)) {
                                $newReminders[$reminderIndex] = $reminder;
                                continue;
                            }
                            $reminder = self::assoc($reminder);
                            $reminderKey = $reminder['key'] = $this->claim($reminder['key'] ?? null, $used);
                            $newReminders[$reminderIndex] = $this->rewriteTexts($reminder, $blockKey, $jobKey, $reminderKey, $renames);
                        }
                        $job[ActionConfig::REMINDERS] = $newReminders;
                    }

                    $newJobs[$jobIndex] = $job;
                }
                $block[ActionConfig::JOBS] = $newJobs;
            }

            $newBlocks[$blockIndex] = $block;
        }

        $config[ActionConfig::BLOCKS] = $newBlocks;

        return ['config' => $config, 'renames' => $renames];
    }

    /**
     * Every notification text of the config is a key of the key based shape, never a text and never an index key.
     *
     * @param array<string, mixed> $config
     * @throws ServiceException 400 `action_text_literal`, `action_text_index_key`
     */
    public static function assertTextKeys(array $config): void
    {
        foreach (self::elements($config) as $element) {
            $notification = $element['notification'] ?? null;
            if (!is_array($notification)) {
                continue;
            }
            foreach (self::TEXT_FIELDS as $field) {
                $value = $notification[$field] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                if (!is_string($value) || preg_match(self::TEXT_KEY_PATTERN, $value, $match) !== 1) {
                    throw ServiceException::withText(
                        self::TEXT_LITERAL,
                        sprintf('The notification %s must name a text key, not hold a text.', $field),
                        Response::HTTP_BAD_REQUEST,
                        ['code' => self::TEXT_LITERAL, 'field' => $field],
                    );
                }
                foreach ([$match[1], $match[2], $match[3]] as $segment) {
                    // A position is a short number; an element key has 12 to 32 characters (KEY_PATTERN), digits only by chance
                    if ($segment !== '' && ctype_digit($segment) && strlen($segment) < 12) {
                        throw ServiceException::withText(
                            self::TEXT_INDEX_KEY,
                            sprintf('The text key "%s" names an element by its position; use the element keys.', $value),
                            Response::HTTP_BAD_REQUEST,
                            ['code' => self::TEXT_INDEX_KEY, 'key' => $value],
                        );
                    }
                }
            }
        }
    }

    /**
     * The text key of a job (or, with a reminder key, of a reminder) in the key based form.
     */
    public static function textKey(string $blockKey, string $jobKey, ?string $reminderKey, string $field): string
    {
        return 'block_' . $blockKey . '.job_' . $jobKey . ($reminderKey !== null ? '.reminders.' . $reminderKey : '') . '.notification.' . $field;
    }

    /**
     * The text keys the config refers to.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public static function textKeysIn(array $config): array
    {
        $keys = [];
        foreach (self::elements($config) as $element) {
            foreach (self::TEXT_FIELDS as $field) {
                $notification = $element['notification'] ?? null;
                $value = is_array($notification) ? ($notification[$field] ?? null) : null;
                if (is_string($value) && $value !== '') {
                    $keys[$value] = $value;
                }
            }
        }

        return array_values($keys);
    }

    /**
     * The keys of the blocks of a config, in order.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public static function blockKeys(array $config): array
    {
        $keys = [];
        $blocks = $config[ActionConfig::BLOCKS] ?? null;
        if (is_array($blocks)) {
            foreach ($blocks as $block) {
                if (is_array($block) && is_string($block['key'] ?? null)) {
                    $keys[] = $block['key'];
                }
            }
        }

        return $keys;
    }

    /**
     * The same array with string keys (a decoded JSON object), for the code that reads an element by field name.
     *
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private static function assoc(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /**
     * A new unique key for an element.
     *
     * @param array<string, true> $used
     */
    private function claim(mixed $candidate, array &$used): string
    {
        if (is_string($candidate) && preg_match(self::KEY_PATTERN, $candidate) === 1 && !isset($used[$candidate])) {
            $used[$candidate] = true;

            return $candidate;
        }

        do {
            $key = bin2hex(random_bytes(8));
        } while (isset($used[$key]));
        $used[$key] = true;

        return $key;
    }

    /**
     * @param array<string, mixed> $element a job or a reminder
     * @param array<string, list<string>> $renames
     * @return array<string, mixed>
     */
    private function rewriteTexts(array $element, string $blockKey, string $jobKey, ?string $reminderKey, array &$renames): array
    {
        $notification = $element['notification'] ?? null;
        if (!is_array($notification)) {
            return $element;
        }

        foreach (self::TEXT_FIELDS as $field) {
            $value = $notification[$field] ?? null;
            if (!is_string($value) || preg_match(self::TEXT_KEY_PATTERN, $value, $match) !== 1) {
                continue;
            }
            // A reminder's text has to sit under a reminder segment and a job's text must not.
            if ($match[3] !== '' xor $reminderKey !== null) {
                continue;
            }
            $expected = self::textKey($blockKey, $jobKey, $reminderKey, $field);
            if ($value === $expected) {
                continue;
            }
            $notification[$field] = $expected;
            $renames[$value][] = $expected;
        }
        $element['notification'] = $notification;

        return $element;
    }

    /**
     * The jobs and reminders of a config as flat elements (for reading their notification keys).
     *
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private static function elements(array $config): array
    {
        $elements = [];
        $blocks = $config[ActionConfig::BLOCKS] ?? null;
        if (!is_array($blocks)) {
            return [];
        }
        foreach ($blocks as $block) {
            $jobs = is_array($block) ? ($block[ActionConfig::JOBS] ?? null) : null;
            if (!is_array($jobs)) {
                continue;
            }
            foreach ($jobs as $job) {
                if (!is_array($job)) {
                    continue;
                }
                $job = self::assoc($job);
                $elements[] = $job;
                $reminders = $job[ActionConfig::REMINDERS] ?? null;
                if (is_array($reminders)) {
                    foreach ($reminders as $reminder) {
                        if (is_array($reminder)) {
                            $elements[] = self::assoc($reminder);
                        }
                    }
                }
            }
        }

        return $elements;
    }
}

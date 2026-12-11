<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Repository\LookupCodeSql;
use App\Service\Revision\RevisionPart;

/**
 * The `action` kind of the revision journal (contract C2, C5): everything that decides what an action plans, in the
 * scope `action:<id>`: the name, the trigger and its settings, the table, the blocks with their jobs and reminders
 * (`config`, with the stable keys of C17), whether it is paused, and the texts of its jobs per language.
 *
 * Every version of an action is a revision, so a job and a trigger log can say which version they were planned from
 * (`action:<id>@v<n>`) and the planner can plan from exactly that version later ({@see \App\Service\Action\ActionSnapshot}).
 * The random seed is not a part: it is made once and never changes (C9). Marking an action deleted writes a revision of
 * its own and keeps the state; the marker itself is the live row's `deleted_at`.
 */
final class ActionRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'action';

    public const PART_NAME = 'name';
    public const PART_TRIGGER = 'trigger';
    public const PART_TABLE = 'table';
    public const PART_TRIGGER_CONFIG = 'trigger_config';
    public const PART_CONFIG = 'config';
    public const PART_PAUSED = 'paused';
    public const PART_TRANSLATION_PREFIX = 'translation:';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'action:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM actions WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT a.name, a.config, a.trigger_config, a.id_data_tables, a.paused_at, t.lookup_code AS trigger_code
               FROM actions a
               LEFT JOIN lookups t ON t.id = a.id_action_trigger_types
              WHERE a.id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, self::PART_NAME, 'Name', $this->text($row['name']));
        $this->put($state, self::PART_TRIGGER, 'Trigger', $this->text($row['trigger_code']));
        $this->put($state, self::PART_TABLE, 'Table', $row['id_data_tables'] === null ? '' : (string) $this->integer($row['id_data_tables']));
        $this->put($state, self::PART_TRIGGER_CONFIG, 'Trigger settings', $this->json($this->canonical($this->decode($row['trigger_config']))));
        $this->put($state, self::PART_CONFIG, 'Blocks and jobs', $this->json($this->canonical($this->decode($row['config']))));
        $this->put($state, self::PART_PAUSED, 'Paused', $row['paused_at'] === null ? '0' : '1');

        foreach ($this->connection()->fetchAllAssociative(
            // The texts of the action (owner `action` of the text store)
            'SELECT text_key, id_languages, content FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'action'")
            . ' AND owner_id = :id ORDER BY text_key, id_languages',
            ['id' => $itemId],
        ) as $translation) {
            $this->put(
                $state,
                substr(self::PART_TRANSLATION_PREFIX . $this->text($translation['text_key']), 0, 255),
                'Text ' . $this->text($translation['text_key']),
                $this->text($translation['content']),
                $this->integer($translation['id_languages']),
            );
        }

        return $state;
    }

    /**
     * What the `config` column holds as a PHP value, whether it was stored as an object, as a text or as a text of a text.
     *
     * @return array<mixed>|null null when nothing usable is stored
     */
    public static function decodeStored(mixed $stored): ?array
    {
        if (is_array($stored)) {
            return $stored;
        }
        if (!is_string($stored) || trim($stored) === '') {
            return null;
        }
        $decoded = json_decode($stored, true);
        $guard = 0;
        while (is_string($decoded) && $guard++ < 4) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The same value with the keys of every object sorted, so one state always produces the same bytes. The order of a
     * list is kept (it is the order of blocks and jobs).
     */
    public static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = self::canonicalize($item);
        }
        if (!$isList) {
            ksort($result, SORT_STRING);
        }

        return $result === [] ? [] : $result;
    }

    /**
     * @return array<mixed>
     */
    private function decode(mixed $stored): array
    {
        return self::decodeStored($stored) ?? [];
    }

    private function canonical(mixed $value): mixed
    {
        // An empty object and an empty list are both `[]` once decoded: the part says so for both.
        return self::canonicalize($value);
    }
}

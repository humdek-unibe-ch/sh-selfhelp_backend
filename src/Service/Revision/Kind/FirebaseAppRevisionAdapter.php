<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `firebase_app`: one Firebase key of one app id.
 * The key itself is never a part: `service_account` is `changed (…<key_hint>)`.
 * Written by {@see \App\Service\Push\FirebaseAppService}.
 */
final class FirebaseAppRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'firebase_app';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'firebase_app:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM firebase_apps WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT app_id, label, project_id, key_hint, deleted_at FROM firebase_apps WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        $this->put($state, 'app_id', 'App id', $this->text($row['app_id'] ?? null));
        $this->put($state, 'label', 'Label', $this->text($row['label'] ?? null));
        $this->put($state, 'project_id', 'Project id', $this->text($row['project_id'] ?? null));
        $hint = $this->text($row['key_hint'] ?? null);
        $this->put($state, 'service_account', 'Service account', $hint === '' ? 'changed (…)' : 'changed (…' . $hint . ')');
        $this->put($state, 'deleted_at', 'Deleted at', $this->stored($row['deleted_at'] ?? null));

        return $state;
    }

    private function stored(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return $this->text($value);
    }
}

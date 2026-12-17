<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `user`: the fields a person changes on an account. Password, token, `acl_version`,
 * `last_login` is not a part. `activity_choice` is a part (P7).
 */
final class UserRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'user';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'user:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT id FROM users WHERE id = :id FOR UPDATE';
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT name, email, user_name, blocked, id_status, id_languages, id_timezones, is_test,'
            . ' test_clock_offset_seconds, receives_notifications, receives_emails, activity_choice FROM users WHERE id = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $state = [];
        foreach ([
            'name' => 'Name',
            'email' => 'Email',
            'user_name' => 'User name',
            'blocked' => 'Blocked',
            'id_status' => 'Status',
            'id_languages' => 'Language',
            'id_timezones' => 'Timezone',
            'is_test' => 'Test participant',
            'test_clock_offset_seconds' => 'Test clock offset',
            'receives_notifications' => 'Receives notifications',
            'receives_emails' => 'Receives emails',
            'activity_choice' => 'Activity choice',
        ] as $column => $label) {
            $this->put($state, $column, $label, $this->text($row[$column] ?? null));
        }

        return $state;
    }
}

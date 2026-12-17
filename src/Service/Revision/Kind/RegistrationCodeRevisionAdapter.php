<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision\Kind;

use App\Service\Revision\RevisionPart;

/**
 * The journal kind `registration_code`: the code, its groups, when it was used and who used it.
 *
 * `validation_codes` has no integer primary key (the key is the code). The journal item id is the
 * base-36 integer of the uppercase code, so `revisions.item_id` stays a BIGINT without a new column.
 * Written by {@see \App\Service\Auth\RegistrationCodeService} and {@see \App\Service\Auth\RegistrationService}.
 */
final class RegistrationCodeRevisionAdapter extends SqlKindAdapter
{
    public const KIND = 'registration_code';

    public function kind(): string
    {
        return self::KIND;
    }

    public function scopeKey(int $itemId): string
    {
        return 'registration_code:' . $itemId;
    }

    public function lockSql(): string
    {
        return 'SELECT code FROM validation_codes WHERE CONV(code, 36, 10) = :id FOR UPDATE';
    }

    public static function itemId(string $code): int
    {
        $normalized = strtoupper($code);
        if ($normalized === '' || preg_match('/^[0-9A-Z]+$/', $normalized) !== 1) {
            return 0;
        }

        return (int) base_convert($normalized, 36, 10);
    }

    /**
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array
    {
        $row = $this->connection()->fetchAssociative(
            'SELECT code, consumed, id_users FROM validation_codes WHERE CONV(code, 36, 10) = :id',
            ['id' => $itemId],
        );
        if ($row === false) {
            return [];
        }

        $code = $this->text($row['code'] ?? null);
        $groups = [];
        foreach ($this->connection()->fetchFirstColumn(
            'SELECT id_groups FROM validation_code_groups WHERE code = :code ORDER BY id_groups',
            ['code' => $code],
        ) as $groupId) {
            $groups[] = $this->integer($groupId);
        }

        $state = [];
        $this->put($state, 'code', 'Code', $code);
        $this->put($state, 'group_ids', 'Groups', $this->json($groups));
        $this->put($state, 'consumed_at', 'Consumed at', $this->stored($row['consumed'] ?? null));
        $this->put($state, 'id_users', 'Used by', $this->text($row['id_users'] ?? null));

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

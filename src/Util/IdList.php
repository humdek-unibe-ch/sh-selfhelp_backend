<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Util;

/**
 * Lists of ids as they arrive from a request (decoded JSON): loosely typed, to be made a clean list of ints.
 */
final class IdList
{
    /**
     * Normalize a loosely-typed list of IDs into a clean re-indexed list of ints (a value that is not a scalar becomes 0).
     *
     * @param array<mixed> $ids
     * @return list<int>
     */
    public static function normalize(array $ids): array
    {
        return array_values(array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $ids));
    }
}

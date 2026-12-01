<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * What a kind of item must tell the revision journal (contract C2): how its content splits into parts, which
 * erasure scope it lives in, and which stored files its values may name.
 *
 * The journal is generic: it stores headers, changes and shared values and rebuilds states from checkpoints. An
 * adapter owns everything that depends on the kind: reading the live item into {@see RevisionPart}s (the baseline
 * of an item that existed before its history began), deciding when a version moves, and what a restore does. A
 * kind adds an adapter, never a table.
 *
 * Writing is always inside the transaction of the change it describes, and the writer holds the item locked
 * (a record write holds the row lock), so the journal never has to guess an order between two writers.
 */
interface RevisionKindAdapter
{
    /** The kind stored in `revisions.kind`, 64 characters at most (for example `record`). */
    public function kind(): string;

    /** The erasure scope of the item (for example `record:12`): everything of the item the journal stores carries it, 191 characters at most. */
    public function scopeKey(int $itemId): string;

    /**
     * What the item holds right now, keyed by {@see RevisionPart::identity()}. Read from the live data, never from the
     * journal; the starting point (baseline) of an item whose history begins at its first change.
     *
     * @return array<string, RevisionPart>
     */
    public function liveState(int $itemId): array;

    /** A SQL `LIKE` pattern that finds the values naming stored files, or null when the values of this kind never name files. */
    public function fileMarker(): ?string;

    /**
     * The logical keys of the stored files one value names.
     *
     * @return list<string>
     */
    public function fileKeysIn(string $content): array;
}

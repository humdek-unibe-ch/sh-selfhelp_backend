<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Action;

/**
 * One random setup of the scheduling invariant test: the action, its table and what the history did so far. The labels
 * give every key and every record a name that depends on the order they appeared in, so two runs of the same history
 * compare equal even though the server made the keys of copies up and the databases gave the rows other ids.
 */
final class InvariantSetup
{
    /** @var array<int, list<int>> record ids by participant id, oldest first */
    public array $records = [];

    /** @var array<string, string> */
    private array $keyLabels = [];

    /** @var array<int, string> */
    private array $recordLabels = [];

    private int $textVersion = 1;

    private int $renames = 0;

    public function __construct(
        public readonly string $label,
        public readonly string $name,
        public readonly int $actionId,
        public readonly string $tableName,
        public readonly int $tableId,
        public readonly ?string $stopTableName,
        public readonly bool $randomized,
        public readonly bool $sticky,
    ) {
    }

    /** The label of a block, job or reminder key: `k1`, `k2`, ... in the order they were first named. */
    public function key(string $key): string
    {
        return $this->keyLabels[$key] ??= 'k' . (count($this->keyLabels) + 1);
    }

    /** The label of a record: `r1`, `r2`, ... in the order they were first named. */
    public function record(int $recordId): string
    {
        return $this->recordLabels[$recordId] ??= 'r' . (count($this->recordLabels) + 1);
    }

    public function nextTextVersion(): int
    {
        return ++$this->textVersion;
    }

    public function nextName(): string
    {
        return $this->name . '_r' . ++$this->renames;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * The paged history of one item of a kind that keeps its state in ordinary rows (a group, a role, an asset, the
 * access of a page, the memberships of a user), in the shape of the record history: the revision headers, newest
 * first, with the total and the current version. A header says who (the actor, the person impersonating), when, how
 * (the door, the job) and how many parts changed; the content of a version is read with the journal's `stateAt`
 * where an endpoint offers it. The access check belongs to the endpoint that calls this, never to the journal.
 */
final class RevisionHistoryService
{
    public function __construct(private readonly RevisionJournal $journal)
    {
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function page(string $kind, int $itemId, int $page = 1, int $pageSize = 20): array
    {
        return $this->journal->history($kind, $itemId, $page, $pageSize)
            + ['current_version' => $this->journal->currentVersion($kind, $itemId)];
    }
}

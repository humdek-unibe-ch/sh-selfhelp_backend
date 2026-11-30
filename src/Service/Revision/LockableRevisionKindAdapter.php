<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

/**
 * A kind whose item lives in a row of its own, so the writers of one item can be queued on that row: the lock that
 * makes "read the state, change it, store the revision" one step ({@see RevisionRecorder}). Kinds whose state is
 * built from several tables name the row that stands for the item (a membership: the user; a page's access: the
 * page).
 */
interface LockableRevisionKindAdapter extends RevisionKindAdapter
{
    /**
     * A statement that locks the item's row, taking `:id`. It runs inside the writer's transaction (for example
     * `SELECT id FROM users WHERE id = :id FOR UPDATE`).
     */
    public function lockSql(): string;
}

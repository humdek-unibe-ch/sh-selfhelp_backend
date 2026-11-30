<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Revision;

/**
 * The history of a plugin's items (contract C8, rule 6b): a plugin that versions its items records every version
 * here and keeps no version table of its own. The host stores it in the one revision journal that serves records,
 * pages, actions, assets, groups, roles and memberships, so a version of a plugin item is read, listed and referenced
 * like any other.
 *
 * `$type` is the code of a `resourceTypes` entry the plugin registers in its manifest; `$id` is the item's id in the
 * plugin's own table. A version of an item is named `res:<type>:<id>@v<n>`: that is what a participant's record
 * carries as its content reference (`PluginRecordWriterInterface::saveFor()`, `$contentRef`) and what a published page
 * lists for the items it shows. A version never disappears while something refers to it: the journal is host-owned,
 * nothing a plugin does removes a version, and it stays readable after the plugin is disabled or gone (F314).
 *
 * The host fills what a plugin must never state: the writer (`plugin:<id>@<semver>`, resolved from the plugin that
 * registers the type), the door (`plugin`) and the actor. The actor kind is the one of the request: `user` for a
 * signed-in person, `visitor` for a person without an account on a public endpoint, `job` inside a scheduled job and
 * `system` otherwise (F317).
 *
 * Recording and changing history (`recordVersion`, `markDeleted`, `restore`) refuse a type no enabled plugin registers
 * with an `\InvalidArgumentException` (a programming error); reading never does, because the history of a gone plugin
 * is stored data. Call the recording methods **inside** the transaction of your own change, so the item and its
 * version commit or roll back together; called outside a transaction they open one.
 *
 * Live reads never read the journal (rule 6b): show the item from your own table and use this for history, for the
 * version a participant began on and for restoring an earlier state.
 */
interface PluginRevisionJournalInterface
{
    /** The longest `$label` of a version. */
    public const MAX_LABEL_LENGTH = 255;

    /** The longest key of a snapshot. */
    public const MAX_KEY_LENGTH = 255;

    /**
     * Record the state an item has now as its next version.
     *
     * The snapshot is a map of names to values that JSON can carry (a title, a list of questions, a nested object).
     * Each top-level key is one part of the item: the history lists which parts a version changed, and a part that did
     * not change costs no storage. Object keys inside a value are kept sorted, so the same data in a different key order
     * is not a change. The first call for an item is its `create`; every later one is an `update`.
     *
     * A snapshot equal to the newest state is not a change: nothing is stored and the current version is returned.
     * Recording for an item that is marked deleted is refused with a `\LogicException`: restore it first.
     *
     * @param array<string, mixed> $snapshot the whole state of the item, not only what changed
     * @param string|null $label a short name for the version (255 characters at most); stored with the new version only
     * @return int the version the item has now (1 for the first)
     *
     * @throws \InvalidArgumentException an unregistered type, an id below 1, an empty or too long key, a value JSON cannot carry, a blank or too long label
     * @throws \LogicException the item is marked deleted
     */
    public function recordVersion(string $type, int $id, array $snapshot, ?string $label = null): int;

    /**
     * The newest version of an item, 0 when the journal holds none. Not read from the plugin's own table.
     */
    public function currentVersion(string $type, int $id): int;

    /**
     * The state the item had at a version, rebuilt from the journal; null when the item has no such version. Works for
     * a type whose plugin is disabled or gone.
     *
     * @return array<string, mixed>|null the snapshot as it was recorded (object keys sorted)
     */
    public function stateAt(string $type, int $id, int $version): ?array;

    /**
     * One page of the item's history, newest first. Each entry says which version it is, when it happened, which
     * operation (`create`, `update`, `mark_deleted`, `restore`), who did it (`actor`, `actor_kind`), the label, how
     * many parts changed and, for a restore, which version it brought back.
     *
     * @param int $page 1 or more
     * @param int $pageSize 1 to 100
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function history(string $type, int $id, int $page = 1, int $pageSize = 20): array;

    /**
     * The item was deleted by its plugin: mark it. History is never removed; this adds a `mark_deleted` version that
     * carries the state the item had. Marking an item that is marked already stores nothing and returns the current
     * version.
     *
     * @return int the version the item has now
     *
     * @throws \InvalidArgumentException an unregistered type or an id below 1
     * @throws \LogicException the journal holds no version of the item
     */
    public function markDeleted(string $type, int $id): int;

    /**
     * Bring a marked item back: adds a `restore` version with the state it had when it was marked. An item that is not
     * marked is left alone and the current version is returned.
     *
     * @return int the version the item has now
     *
     * @throws \InvalidArgumentException an unregistered type or an id below 1
     * @throws \LogicException the journal holds no version of the item
     */
    public function restore(string $type, int $id): int;
}

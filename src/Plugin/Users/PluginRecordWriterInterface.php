<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Users;

use App\Exception\ServiceException;
use App\Service\CMS\Effective\PublicSectionScope;

/**
 * Writing a record for another user (contract C20): the door a therapist,
 * coach or teacher plugin uses to put a record into the generic data store
 * that belongs to a participant, not to the person who is signed in.
 *
 * The record is an ordinary row of the data store: the participant owns it,
 * history keeps every change (the revision names the actor and the door
 * `plugin`), and the `table:` change notice reaches the participant and the
 * roles with a grant on the table. Nothing is added beside the store.
 *
 * **Who the history names.** The data store writes the history row with the user who is signed in for the
 * request, and the write context has no field for anybody else. So a non-zero actor must be that user (the
 * effective one: with an impersonation it is the impersonated user, and the history keeps the impersonator
 * beside it); a plugin cannot put another name into the history. With {@see self::SYSTEM_ACTOR} the history
 * names nobody in a job, and the signed-in person when a listener runs inside that person's request.
 *
 * **What kind of actor the history says (F317).** The host decides it and a plugin cannot state it: `user` when a
 * person is signed in and writes for themselves, `on_behalf` when that person writes for another owner they manage
 * (the same word the core forms use when a manager enters a record for a participant; the history names the person
 * as the actor and the participant as the owner), `job` inside a scheduled job (the revision also names the job),
 * `visitor` in a web request nobody is signed in to (a public plugin endpoint), `system` everywhere else (a command,
 * an import). The writer is always the plugin (`plugin:<id>@<semver>`), resolved from the registry.
 *
 * **Guests.** An anonymous visitor is user id `0` in the whole product, the same number as
 * {@see self::SYSTEM_ACTOR}, and `saveFor` cannot tell the two apart by the argument; the history can, by the kind
 * above. A plugin that serves a visitor passes `SYSTEM_ACTOR` only after it has proved the visitor's right itself
 * (for example with a one-time token it issued), never as a default. A visitor can never be the owner of a record
 * written here: the owner is a user that exists. A visitor's record has no owner: {@see self::saveWithoutOwner()},
 * after the plugin checked the visitor may use the page and section it serves (rule 7.7). A visitor who signs in can
 * take that record over with `saveFor` (owner and actor are then the signed-in user). The host cannot tell whether
 * that person started the record, so a plugin names for a take-over only a record it found through a secret it gave
 * the visitor (for example a guest key stored in the record), never a record id from the request: record ids count up,
 * and anyone signed in could claim another visitor's answers (decided 2026-12-03; plugin reviews check it).
 *
 * **The page version (contract C15).** A public plugin endpoint decides like a core form: the call names the page
 * and the section, and the endpoint asks `PublicSectionAccessService::forSection()` (rule 7.7). Pass the scope it
 * returns as `$section` (to `saveFor` or `saveWithoutOwner`) and the host stores the page version that was served
 * (the published `page:<id>@v<n>`, or `page:<id>@draft` for an editor's preview) as the `page_ref` of the record and
 * of its revision. A plugin never builds a page reference itself. A write without a section leaves `page_ref` as it was.
 */
interface PluginRecordWriterInterface
{
    /**
     * The actor of a write that no person makes: a job, or a domain-event listener. It is allowed without a
     * management check, so use it only where the plugin has decided that the write is its own to make.
     */
    public const SYSTEM_ACTOR = 0;

    /**
     * Create a record of `$ownerUserId`, or change one, in a table the plugin owns.
     *
     * Who may write: the actor is the owner, manages the owner
     * ({@see PluginUserScopeInterface::mayManage()}), or is {@see self::SYSTEM_ACTOR} (a job
     * or a listener that runs without a person). Everybody else is refused with
     * {@see UserNotManagedException} before anything is written, and the refusal is audited.
     * A non-zero actor must also be the signed-in user (see above), else the call is a programming error.
     *
     * The write is not a person's form request: it is trusted code, so it sets
     * the owner and the optional trigger type of the row itself, and it compares
     * a version only when the caller names one.
     *
     * @param string $pluginId the writing plugin's manifest id; the plugin must be enabled and declare `dataAccess.ownedDataTablePrefix`
     * @param int $ownerUserId the user the record belongs to (an existing user)
     * @param int $actorUserId who writes: the signed-in user's id, or {@see self::SYSTEM_ACTOR}
     * @param string $tableName must start with the plugin's `ownedDataTablePrefix`, and continue after it
     * @param array<string, mixed> $data the values of the record by field key. `id_users` is the owner's, set by this method;
     *        a different value is refused. `trigger_type` may be given
     * @param string|null $contentRef the content the write was made for (`res:<type>:<id>@v<n>`, contract C19)
     * @param int|null $recordId null creates a record; an id changes that record, which must exist in the table and belong to the
     *        owner. A record without an owner (a visitor's, {@see self::saveWithoutOwner()}) may be taken over when the actor is
     *        the owner: the signed-in visitor becomes its owner. The plugin proves the visitor started that record: it names only a
     *        record it found through a secret it gave that visitor, never an id from the request (see "Guests" above)
     * @param int|null $expectedVersion with `$recordId`: the version the change is based on; a newer one is refused with 409
     * @param string|null $randomSeed the seed of a random draw this write came out of ({@see \App\Plugin\Revision\PluginRandomSeedInterface::seedFor()},
     *        contract C14); stored on the revision (`random_seed`) and in the data export (`_random_seed`)
     * @param PublicSectionScope|null $section the page and section the write was made for, from `PublicSectionAccessService::forSection()`;
     *        the host stores the page version it was served as `page_ref`
     * @param array<string, string> $columnLabels a display label per field key, for columns this write creates or that have none
     * @param string|null $prompt the public id of the scheduled job whose push this write follows (F421). The host stores
     *        `prompt_ref` `job:<id>` only when `$prompt` is not null, the actor is the owner, and that owner is a notification
     *        recipient of the job; otherwise the prompt is ignored
     * @return int the id of the record
     *
     * @throws UserNotManagedException 403 `user_not_managed`: the actor neither is nor manages the owner
     * @throws \InvalidArgumentException a programming error: the plugin is not enabled or owns no table prefix, the table is outside
     *         it, an id or version is unusable (the owner must be a user, 1 or more), a non-zero actor is not the signed-in user,
     *         `id_users` names another user, the content reference is malformed or names a `res:` type no enabled plugin registered,
     *         or the seed is empty or longer than 191 characters
     * @throws ServiceException 404 `user_not_found` (the owner does not exist), 404 `record_not_found` (no such record
     *         of this owner in this table), 409 when `$expectedVersion` is stale, or the data store's own refusal
     */
    public function saveFor(
        string $pluginId,
        int $ownerUserId,
        int $actorUserId,
        string $tableName,
        array $data,
        ?string $contentRef = null,
        ?int $recordId = null,
        ?int $expectedVersion = null,
        ?string $randomSeed = null,
        ?PublicSectionScope $section = null,
        array $columnLabels = [],
        ?string $prompt = null,
    ): int;

    /**
     * Create a record that has no owner, or change one, in a table the plugin owns: a visitor's answer.
     *
     * No person is the actor ({@see self::SYSTEM_ACTOR}), and the host cannot tell a visitor from the system, so the
     * plugin calls this only after it proved the visitor's right itself: the page and the section it serves may be
     * used by this visitor (rule 7.7), and a change names a record the visitor started (for example by a key the
     * plugin handed out). Like a core form, the record keeps no user; the history names nobody.
     *
     * @param string $pluginId the writing plugin's manifest id; the plugin must be enabled and declare `dataAccess.ownedDataTablePrefix`
     * @param string $tableName must start with the plugin's `ownedDataTablePrefix`, and continue after it
     * @param array<string, mixed> $data the values of the record by field key; `id_users` is refused (the record has no owner).
     *        `trigger_type` may be given
     * @param string|null $contentRef the content the write was made for (`res:<type>:<id>@v<n>`, contract C19)
     * @param int|null $recordId null creates a record; an id changes that record, which must exist in the table and have no owner
     * @param int|null $expectedVersion with `$recordId`: the version the change is based on; a newer one is refused with 409
     * @param string|null $randomSeed the seed of a random draw this write came out of ({@see \App\Plugin\Revision\PluginRandomSeedInterface::seedFor()},
     *        contract C14); stored on the revision (`random_seed`) and in the data export (`_random_seed`)
     * @param PublicSectionScope|null $section the page and section the write was made for, from `PublicSectionAccessService::forSection()`;
     *        the host stores the page version it was served as `page_ref`
     * @param array<string, string> $columnLabels a display label per field key, for columns this write creates or that have none
     * @return int the id of the record
     *
     * @throws \InvalidArgumentException a programming error: the plugin is not enabled or owns no table prefix, the table is outside
     *         it, an id or version is unusable, `id_users` is given, or the content reference is malformed
     * @throws ServiceException 404 `record_not_found` (no such record without an owner in this table), 409 when
     *         `$expectedVersion` is stale, or the data store's own refusal
     */
    public function saveWithoutOwner(
        string $pluginId,
        string $tableName,
        array $data,
        ?string $contentRef = null,
        ?int $recordId = null,
        ?int $expectedVersion = null,
        ?string $randomSeed = null,
        ?PublicSectionScope $section = null,
        array $columnLabels = [],
    ): int;

    /**
     * Mark a record of a table the plugin owns as deleted, as the data browser does: it is hidden from lists and
     * keeps its history and files until they are erased on purpose (rule 2, "Rules for files").
     *
     * The plugin decides who may delete; the actor is the signed-in user, or {@see self::SYSTEM_ACTOR}.
     *
     * @throws \InvalidArgumentException a programming error: the plugin is not enabled or owns no table prefix, the table is outside
     *         it, the record id is below 1, or a non-zero actor is not the signed-in user
     * @throws ServiceException 404 `record_not_found` (no such record in this table)
     */
    public function deleteRecord(string $pluginId, int $actorUserId, string $tableName, int $recordId): void;
}

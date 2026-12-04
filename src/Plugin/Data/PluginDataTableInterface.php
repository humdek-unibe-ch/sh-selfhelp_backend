<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Data;

/**
 * The data tables a plugin owns (contract C31): the tables under its
 * `dataAccess.ownedDataTablePrefix` in the generic data store. Records go in
 * through {@see \App\Plugin\Users\PluginRecordWriterInterface} and are read with
 * `DataQueryEngine`; this door creates, describes and deletes (marks) the tables
 * themselves, so a plugin never touches `data_tables` or a core service.
 *
 * Every method takes the plugin id and refuses a table outside its prefix
 * (`\InvalidArgumentException`, a programming error), and a plugin that is not
 * installed and enabled.
 */
interface PluginDataTableInterface
{
    /**
     * The table, created when it does not exist yet: tagged with the plugin (so
     * purge removes it), with a display name for the data browser, and with full
     * rights for the admin role as every new table. A table that exists keeps its
     * rows; it gets the plugin tag and the display name when it has none.
     *
     * With `$grantEditorsOfType` and `$grantEditorsOfId`, a new table also gives
     * full rights to the roles that hold the update right on that plugin item (for
     * example the roles that may edit a survey get its answers' table, as roles
     * that may edit a form page get its table, F15). From then on the two grants
     * are independent.
     *
     * @return int the table's id
     */
    public function ensure(
        string $pluginId,
        string $tableName,
        string $displayName,
        ?string $grantEditorsOfType = null,
        ?int $grantEditorsOfId = null,
    ): int;

    /** The table's id, or null when it does not exist (yet). */
    public function findId(string $pluginId, string $tableName): ?int;

    /**
     * The field keys of the table's data columns, without the standard ones (`record_id`, `id_users`, ...);
     * none for a table that does not exist.
     *
     * @return list<string>
     */
    public function columnNames(string $pluginId, string $tableName): array;

    /**
     * Mark columns as holding uploaded files ({@see PluginRecordFilesInterface}),
     * so the data browser, history and export treat their values as files. Columns
     * that do not exist yet are skipped.
     *
     * @param list<string> $fieldKeys
     */
    public function markFileColumns(string $pluginId, string $tableName, array $fieldKeys): void;

    /**
     * Delete the table as the data browser does: it is marked deleted (rule
     * 5.6c), nothing is removed. Its records, history, files and grants stay, an
     * admin can restore it or erase its content for good, and a later write to
     * the name creates a new table. Nothing happens for a table that does not
     * exist.
     */
    public function delete(string $pluginId, string $tableName): void;

    /**
     * Bring a table marked deleted back, with its records, history, files and
     * grants. Named by id, not by name: several deleted tables may carry one
     * name, so keep {@see findId()} before you delete. Nothing happens for a
     * table that is not deleted or does not exist.
     *
     * @throws \App\Exception\NameTakenException 409 when a live table holds its name by now
     */
    public function restore(string $pluginId, int $tableId): void;

    /**
     * What a user may do with the table's records, from their roles' grants on
     * the table (the data browser's rights): view is read, update is update,
     * delete is delete. The superuser may do everything; nobody may do anything
     * with a table that does not exist.
     *
     * @return array{can_view: bool, can_update: bool, can_delete: bool}
     */
    public function rightsOn(string $pluginId, string $tableName, int $userId): array;

    /**
     * Whether the data store keeps this field key for itself (`record_id`,
     * `id_users`, `trigger_type`, `__`-prefixed meta keys, ...), so a plugin may not
     * use it as a field of its own: a value under it would be dropped or mean
     * something else.
     */
    public function isReservedColumnKey(string $fieldKey): bool;
}

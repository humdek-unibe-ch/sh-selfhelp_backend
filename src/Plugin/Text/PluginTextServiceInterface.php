<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Text;

/**
 * The one way a plugin keeps the texts of its items (the text store, owner `res:<type>`): a person's text in a
 * language, under keys the plugin chooses. The host stores them, lists them on the Translations screen (kind
 * `resource`, with the item rights of {@see \App\Plugin\Resource\PluginResourceServiceInterface::rightsFor()}) and
 * sends the item's change notice. A plugin never keeps a translation table of its own.
 *
 * `$type` is the code of a `resourceTypes` lookup entry an enabled plugin registers; any other type is refused with an
 * `\InvalidArgumentException` (a programming error). A key is ASCII letters, digits and `._~%-`, at most 191 bytes.
 */
interface PluginTextServiceInterface
{
    /**
     * Every text of the item, each resolved along the language chain of `$languageId` (else the language of the
     * request): the language itself, then the effective default language. A key with no text in either is absent.
     *
     * @return array<string, string> key => text
     */
    public function read(string $type, int $id, ?int $languageId = null): array;

    /**
     * Stores the text of a key in a real language (`null` deletes it), then clears the item's cache scope and sends its
     * change notice (as {@see \App\Plugin\Resource\PluginResourceServiceInterface::changed()} with `$published = false`).
     * Call it after your own transaction has committed.
     *
     * @throws \App\Exception\ServiceException 400 `text_key_too_long`
     */
    public function write(string $type, int $id, string $key, int $languageId, ?string $content): void;

    /** Removes every text of the item. Call it when the item is deleted, before `PluginResourceServiceInterface::deleted()`. */
    public function removeOwner(string $type, int $id): void;
}

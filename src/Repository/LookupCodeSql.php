<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

/**
 * SQL fragments that turn a kind code into its lookup id (D263).
 *
 * The text owner kind (`texts.id_text_owner_kinds`) and the journal kind
 * (`revisions.id_revision_kinds`) are lookups; services keep passing the
 * string code and the raw SQL maps it here. The value is a trusted
 * fragment: a named parameter such as `':kind'` or a quoted literal such
 * as `"'global'"`, never user input. An unknown code gives NULL, so an
 * insert fails on the `NOT NULL` column and a filter matches nothing.
 */
final class LookupCodeSql
{
    public const TEXT_OWNER_KINDS = 'textOwnerKinds';
    public const REVISION_KINDS = 'revisionKinds';

    public static function textOwnerKindId(string $sqlValue): string
    {
        return "(SELECT id FROM lookups WHERE type_code = '" . self::TEXT_OWNER_KINDS . "' AND lookup_code = $sqlValue)";
    }

    public static function revisionKindId(string $sqlValue): string
    {
        return "(SELECT id FROM lookups WHERE type_code = '" . self::REVISION_KINDS . "' AND lookup_code = $sqlValue)";
    }

    public static function textOwnerKindCode(string $idColumn): string
    {
        return "(SELECT lookup_code FROM lookups WHERE id = $idColumn)";
    }
}

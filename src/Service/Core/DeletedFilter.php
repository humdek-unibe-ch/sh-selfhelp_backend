<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core;

use Doctrine\ORM\QueryBuilder;

/**
 * Which items of a kind a reader wants, by the deletion marker (contract C3): `deleted_at` is NULL for a live
 * item and set for a marked one. Every list of the kinds that carry the marker takes one of these; the default
 * is {@see self::Exclude}, so a marked item is hidden unless the caller asks for it and may see it
 * (`deleted=only|include`, for callers with the kind's delete right).
 */
enum DeletedFilter: string
{
    /** Live items only: the default of every reader. */
    case Exclude = 'exclude';

    /** Marked items only: the bin an administrator restores from. */
    case Only = 'only';

    /** Live and marked items together. */
    case Include = 'include';

    /** Read the `deleted` query parameter of a list request: `only`, `include`, anything else is {@see self::Exclude}. */
    public static function fromRequestValue(mixed $value): self
    {
        return match (is_string($value) ? strtolower(trim($value)) : '') {
            'only' => self::Only,
            'include' => self::Include,
            default => self::Exclude,
        };
    }

    /**
     * The SQL condition on a table alias (or table name) for a plain SQL query, `1 = 1` when every item is wanted.
     * Use it where a query is written as SQL; the alias is a trusted identifier written in code, never request input.
     */
    public function sql(string $alias): string
    {
        return match ($this) {
            self::Exclude => $alias . '.deleted_at IS NULL',
            self::Only => $alias . '.deleted_at IS NOT NULL',
            self::Include => '1 = 1',
        };
    }

    /**
     * Add the condition to a DQL query builder whose root or joined entity `$alias` carries
     * {@see \App\Entity\DeletedMarkerTrait}.
     */
    public function applyTo(QueryBuilder $queryBuilder, string $alias): void
    {
        match ($this) {
            self::Exclude => $queryBuilder->andWhere($alias . '.deletedAt IS NULL'),
            self::Only => $queryBuilder->andWhere($alias . '.deletedAt IS NOT NULL'),
            self::Include => null,
        };
    }
}

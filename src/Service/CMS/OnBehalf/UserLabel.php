<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\OnBehalf;

/**
 * How a user is named to other people on the screens that show somebody else (the picker of a form that may be filled
 * in for a participant, the participant timeline): the display name, else the user name, else `User <id>`. Never the
 * e-mail address: a name or user name that contains an `@` counts as none, whatever the user typed there.
 *
 * It is one SQL expression so a list names everybody in the query that selects them (rule 11: no query per row).
 */
final class UserLabel
{
    /**
     * The expression of the label of the users table row aliased `$alias`.
     *
     * @param string $alias the alias of `users` in the query; letters, digits and underscore only
     */
    public static function sql(string $alias = 'u'): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a table alias.', $alias));
        }

        return sprintf(
            "COALESCE(NULLIF(CASE WHEN %1\$s.name LIKE '%%@%%' THEN '' ELSE %1\$s.name END, ''), NULLIF(CASE WHEN %1\$s.user_name LIKE '%%@%%' THEN '' ELSE %1\$s.user_name END, ''), CONCAT('User ', %1\$s.id))",
            $alias,
        );
    }
}

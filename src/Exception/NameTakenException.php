<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\HttpFoundation\Response;

/**
 * A restore cannot bring an item back because a live item of the same kind already holds its name (contract C3:
 * names are unique among live items only). The answer is `409` with the error `name_taken`; the item stays marked
 * deleted until the live namesake is renamed or removed.
 */
final class NameTakenException extends ServiceException
{
    public const ERROR = 'name_taken';

    /**
     * @param string $kind what was to be restored (`page`, `role`, `data table`, …), for the log and the data
     * @param string $name the name both items carry
     */
    public function __construct(string $kind, string $name)
    {
        parent::__construct(self::ERROR, Response::HTTP_CONFLICT, ['code' => self::ERROR, 'kind' => $kind, 'name' => $name]);
    }
}

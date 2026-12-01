<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Users;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The actor does not manage the user a plugin tried to write for (contract C20):
 * 403 `user_not_managed`, and nothing was written.
 *
 * It extends {@see ServiceException}, so a controller that catches service
 * exceptions and one that lets it bubble to the API exception listener both
 * answer 403 with the error `user_not_managed`.
 */
final class UserNotManagedException extends ServiceException
{
    /** The error text (and so the machine code) of the 403 answer. */
    public const ERROR = 'user_not_managed';

    /**
     * @param string|null $reason why the write was refused, for the `data.reason` of the answer (a form write on behalf
     *        names `on_behalf_not_allowed`, `on_behalf_not_permitted` or `not_managed`); null: the answer carries no data
     */
    public function __construct(
        private readonly int $actorUserId,
        private readonly int $ownerUserId,
        private readonly ?string $reason = null,
    ) {
        parent::__construct(self::ERROR, Response::HTTP_FORBIDDEN, $reason !== null ? ['reason' => $reason] : null);
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getActorUserId(): int
    {
        return $this->actorUserId;
    }

    public function getOwnerUserId(): int
    {
        return $this->ownerUserId;
    }
}

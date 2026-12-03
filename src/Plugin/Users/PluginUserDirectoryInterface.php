<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Users;

/**
 * Who a user id is (contract C34): the name, and for a caller who may read
 * users also the email, of the users a plugin stores only by id, such as the
 * author of a version. A plugin cannot read the user table itself, so this is
 * the one way to show "published by Jane".
 */
interface PluginUserDirectoryInterface
{
    /** The most distinct ids one call takes. */
    public const MAX_IDS = 1000;

    /**
     * The names of `$userIds`, keyed by id.
     *
     * The name is the one the admin user list shows (`users.name`; '' when the user has none)
     * and is given for every user found. The email is given only when the calling user holds
     * `admin.user.read` (the superuser does); for everyone else, a visitor and a call without a
     * request included, it is null. Ids that are not positive, duplicates, ids of unknown or
     * deleted users are left out. One query for all ids.
     *
     * @param list<int> $userIds
     * @return array<int, array{id: int, name: string, email: ?string}>
     * @throws \InvalidArgumentException more than {@see self::MAX_IDS} distinct positive ids
     */
    public function describe(array $userIds): array;
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Sync;

/**
 * Mercure event names of the one live stream (D318).
 *
 * Stored-data changes travel as {@see self::CHANGED}. Transient state uses the
 * other names, each on a private topic that `GET /auth/events` grants.
 */
final class RealtimeEventNames
{
    public const CHANGED = 'changed';
    public const SYSTEM_UPDATE = 'system-update';
    public const IMPERSONATION_STATUS = 'impersonation-status';
    public const PLUGIN_STATE = 'plugin-state';
    public const PLUGIN_OPERATION_PROGRESS = 'plugin-operation-progress';
    public const PLUGIN = 'plugin';
}

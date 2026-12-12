<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Cache\Core;

/**
 * Redis could not serve a generation or statistics counter (missing client or a failed call).
 */
final class CacheCounterUnavailable extends \RuntimeException
{
}

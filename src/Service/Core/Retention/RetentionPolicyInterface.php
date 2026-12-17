<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Core\Retention;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One retention policy of the daily `retention_cleanup` job (D317).
 * Implementations are tagged `tpfwb.retention_policy`.
 */
#[AutoconfigureTag('tpfwb.retention_policy')]
interface RetentionPolicyInterface
{
    public function name(): string;

    /** Delete rows older than this policy's setting. Returns how many rows went. */
    public function purge(\DateTimeImmutable $now): int;
}

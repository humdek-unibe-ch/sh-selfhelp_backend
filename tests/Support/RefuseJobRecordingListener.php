<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Transaction;
use Doctrine\ORM\Event\PrePersistEventArgs;

/**
 * A database that refuses the audit row which the recording step of a sent job writes, so the commit of that step cannot
 * happen (JobDeliveryOnceTest: a message that left must never be sent again when its result cannot be recorded).
 *
 * Register it on the entity manager's event manager for `Events::prePersist`; `$armed` switches the refusal off again and
 * `$refused` counts how often it was applied.
 */
final class RefuseJobRecordingListener
{
    public bool $armed = true;
    public int $refused = 0;

    public function prePersist(PrePersistEventArgs $args): void
    {
        $entity = $args->getObject();
        // The audit line is stored as JSON: {"verbal_log":"Job executed: done ..."}.
        if ($this->armed && $entity instanceof Transaction && str_contains((string) $entity->getTransactionLog(), 'Job executed:')) {
            ++$this->refused;

            throw new \RuntimeException('qa commit failure');
        }
    }
}

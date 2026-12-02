<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\ScheduledJob;
use Doctrine\Common\EventManager;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;

/**
 * A database that refuses the n-th job of a plan, to prove that a plan is all or nothing.
 *
 * A write that fails half way cannot be produced on demand, but the persist of the second job of a plan is the step after
 * the first one succeeded, so the listener throws exactly there. Everything else goes straight to the real services, so
 * what the runner rolls back are real writes. Register with {@see self::register()}, remove with {@see self::remove()}.
 */
final class FailingPersistListener
{
    public const MESSAGE = 'qa persist failure';

    private int $seen = 0;

    /**
     * @param string $jobType the type code of the jobs that are counted (`email`, `task`, ...)
     * @param int $failAt the 1-based position of the counted job that is refused
     * @param bool $everyTime refuse that job and every one after it (a database that stays broken), not only the one
     */
    public function __construct(
        private readonly string $jobType,
        private readonly int $failAt,
        private readonly bool $everyTime = false,
    ) {
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        $job = $args->getObject();
        if (!$job instanceof ScheduledJob || $job->getJobType()->getLookupCode() !== $this->jobType) {
            return;
        }

        ++$this->seen;
        if ($this->everyTime ? $this->seen >= $this->failAt : $this->seen === $this->failAt) {
            throw new \RuntimeException(self::MESSAGE);
        }
    }

    /** How many counted jobs the listener has seen. */
    public function seen(): int
    {
        return $this->seen;
    }

    public function register(EventManager $events): void
    {
        $events->addEventListener(Events::prePersist, $this);
    }

    public function remove(EventManager $events): void
    {
        $events->removeEventListener(Events::prePersist, $this);
    }
}

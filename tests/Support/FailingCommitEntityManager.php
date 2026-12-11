<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\ORM\Decorator\EntityManagerDecorator;

/**
 * The real entity manager, except that the next `commit()` can be made to fail.
 *
 * A database that refuses the final commit cannot be produced on demand, but
 * it is the one step that comes after every other write, so a service that
 * promises "all or nothing" has to be tested against it. Every other call goes
 * straight to the wrapped manager, so the rollback undoes the real writes.
 */
final class FailingCommitEntityManager extends EntityManagerDecorator
{
    public const MESSAGE = 'qa commit failure';

    private bool $failNext = false;
    private int $failAt = 0;
    private int $commits = 0;

    public function failNextCommit(): void
    {
        $this->failNext = true;
    }

    /**
     * The `$number`-th commit from now fails (1 is the next one), the ones before it succeed: a unit of work whose
     * single steps are savepoints fails at its outermost commit, the last step of all.
     */
    public function failCommitNumber(int $number): void
    {
        $this->failAt = $number;
        $this->commits = 0;
    }

    public function commit(): void
    {
        ++$this->commits;
        if ($this->failNext || ($this->failAt > 0 && $this->commits === $this->failAt)) {
            $this->failNext = false;
            $this->failAt = 0;

            throw new \RuntimeException(self::MESSAGE);
        }

        parent::commit();
    }
}

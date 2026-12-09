<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use Symfony\Contracts\Service\ResetInterface;

/**
 * The scope a piece of work runs in, for the header of every revision written while it runs: the scheduled
 * job that is being executed (F286) and the software that does the work (`plugin:<id>@<semver>`, F289).
 *
 * `ScheduledJobDispatcher` opens a scope around the execution of a job; a handler (core or plugin) then writes
 * records without knowing anything about it, and {@see RevisionTraceResolver} reads the scope when it builds
 * the header. Scopes nest: the innermost job id and the innermost writer that were given win.
 *
 * The state is a stack that {@see self::run()} always unwinds, and the service is reset between requests of
 * a long-running worker, so a scope can never leak into the next piece of work.
 */
final class RevisionOrigin implements ResetInterface
{
    /** @var list<array{jobId: int|null, writer: string|null}> */
    private array $scopes = [];

    /**
     * Run `$work` inside a scope.
     *
     * @template T
     * @param int|null $jobId the scheduled job being executed, or null when the scope names none
     * @param string|null $writer the writer to record (`core@<version>` or `plugin:<id>@<semver>`), or null to keep the outer one
     * @param callable(): T $work
     * @return T
     */
    public function run(?int $jobId, ?string $writer, callable $work): mixed
    {
        $this->scopes[] = ['jobId' => $jobId, 'writer' => $writer];
        try {
            return $work();
        } finally {
            array_pop($this->scopes);
        }
    }

    /** The scheduled job being executed right now, or null. */
    public function jobId(): ?int
    {
        for ($index = count($this->scopes) - 1; $index >= 0; --$index) {
            if ($this->scopes[$index]['jobId'] !== null) {
                return $this->scopes[$index]['jobId'];
            }
        }

        return null;
    }

    /** The writer of the work being done right now, or null when no scope named one. */
    public function writer(): ?string
    {
        for ($index = count($this->scopes) - 1; $index >= 0; --$index) {
            if ($this->scopes[$index]['writer'] !== null) {
                return $this->scopes[$index]['writer'];
            }
        }

        return null;
    }

    public function reset(): void
    {
        $this->scopes = [];
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use App\Service\Auth\UserContextService;
use App\Service\Core\LookupService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds the trace of a write (who, what kind of actor, which job, which software) for the header of a revision
 * (contract C2). The host decides all of it; a client or a plugin never states who it is.
 *
 * The kind of actor:
 *  1. the context named one (the on-behalf flows): that one;
 *  2. a scheduled job is running (the ambient {@see RevisionOrigin}) or the door is `job`: `job`;
 *  3. somebody is signed in: `user`;
 *  4. nobody is signed in and the write belongs to a web request or a person's request: `visitor`
 *     (a person without an account on a public page);
 *  5. otherwise: `system` (a command, an import).
 *
 * The writer: the context's, else the ambient scope's (a plugin job handler), else `core@<selfhelp.cms_version>`.
 */
final class RevisionTraceResolver
{
    public function __construct(
        private readonly UserContextService $userContext,
        private readonly RevisionOrigin $origin,
        private readonly RequestStack $requests,
        #[Autowire('%selfhelp.cms_version%')]
        private readonly string $cmsVersion,
    ) {
    }

    /** The writer of everything the host itself writes. */
    public function coreWriter(): string
    {
        return 'core@' . $this->cmsVersion;
    }

    /** The writer of everything a plugin writes through the host (`plugin:<id>@<semver>`). */
    public static function pluginWriter(string $pluginId, string $version): string
    {
        return 'plugin:' . $pluginId . '@' . $version;
    }

    /**
     * The trace of a write made now.
     *
     * @param string $source the door (`dataRevisionSources` code)
     * @param bool $interactive the write is a person's request (the form endpoints, quick actions, a restore)
     * @param ActorKind|null $actorKind the kind the context named, when it names one
     * @param string|null $writer the writer the context named, when it names one
     */
    public function forWrite(string $source, bool $interactive, ?ActorKind $actorKind = null, ?string $writer = null): RevisionTrace
    {
        $userId = $this->userContext->getEffectiveUserId();
        $jobId = $this->origin->jobId();

        $kind = $actorKind;
        if ($kind === null) {
            if ($jobId !== null || $source === LookupService::DATA_REVISION_SOURCES_JOB) {
                $kind = ActorKind::Job;
            } elseif ($userId !== null) {
                $kind = ActorKind::User;
            } elseif ($interactive || $this->requests->getMainRequest() !== null) {
                $kind = ActorKind::Visitor;
            } else {
                $kind = ActorKind::System;
            }
        }

        return new RevisionTrace(
            $kind,
            $userId,
            $userId !== null ? $this->userContext->getImpersonatedByUserId() : null,
            $jobId,
            $writer ?? $this->origin->writer() ?? $this->coreWriter(),
        );
    }

    /**
     * The trace of what the platform writes on its own account, nobody to name: the baseline of a record whose
     * history begins now. No earlier authorship is invented.
     */
    public function system(): RevisionTrace
    {
        return new RevisionTrace(ActorKind::System, null, null, null, $this->coreWriter());
    }
}

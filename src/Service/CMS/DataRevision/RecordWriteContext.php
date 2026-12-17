<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\DataRevision;

use App\Service\Core\LookupService;
use App\Service\Revision\ActorKind;

/**
 * How one write to a record of the generic data store was reached, as far as the
 * history and the trust boundary need to know. The server builds it; a client
 * never supplies the source, the mode or a guard.
 *
 * Two kinds of writer exist:
 *
 *  - **Trusted system writers** (jobs, imports, plugins, administration) build
 *    the context with `new RecordWriteContext(...)` or pass none. They take the
 *    record lock and advance the version, but compare no version (they have no
 *    draft to protect) and may set the row metadata (`id_users`, `trigger_type`).
 *  - **Interactive writers** (a person's request: the form endpoints, quick
 *    actions, a restore) build it with {@see self::interactive()}. They must name
 *    the version of the record they based the change on, they never set the row
 *    metadata (the server derives owner and trigger), and they may carry guards
 *    that run under the record lock.
 *
 * `expectedVersion` is the version of the record the caller based its change on.
 * `restoredFromVersion` is set only by a restore.
 * `contentRef` is the content the write was made for ({@see ContentRef}, contract C19):
 * core forms name the page version they served, a plugin names the item version
 * ({@see self::withContentRef()}), jobs and imports name none.
 * `pageRef` is the page version served at submit (contract C15); a core form sets it to the
 * same reference as `contentRef` ({@see self::withPageRef()}), everything else leaves it null.
 * `randomSeed` is the seed a plugin drew for the write (contract C14, {@see self::withRandomSeed()}).
 * `actorKind` and `writer` are what the host cannot infer: the on-behalf flows name their actor kind,
 * and a plugin write names the plugin as writer. Left null, the host derives both when it writes the
 * header ({@see \App\Service\Revision\RevisionTraceResolver}).
 * `onBehalfOfUserId` is the participant a person with the right enters the record for (contract C6,
 * {@see self::withOnBehalfOf()}): the participant owns the record, the signed-in person stays the actor.
 * `promptRef` is the push this write was saved after (`job:<id>`, F421, {@see self::withPromptRef()}).
 */
final readonly class RecordWriteContext
{
    /**
     * @param bool $interactive a person's request: the version is mandatory and the row metadata is not the caller's to set
     * @param (\Closure(LockedRecord): void)|null $targetGuard runs under the record lock, after the version check, on the record about to
     *                                                         change; it throws to refuse (the dataset boundary of a list)
     * @param (\Closure(RestorePlan): void)|null $planGuard runs under the record lock on the plan of a restore before it is applied;
     *                                                      it throws to refuse the whole restore
     * @param string|null $contentRef the content reference of the write; null: the write names none. Always well formed: set it through {@see self::withContentRef()}
     * @param string|null $pageRef the page version served at submit; null: the write names none. Always well formed: set it through {@see self::withPageRef()}
     * @param string|null $randomSeed the seed a plugin drew for the write; null: none
     * @param ActorKind|null $actorKind the kind of actor the writer names; null: the host decides
     * @param string|null $writer `core@<version>` or `plugin:<id>@<semver>` when the writer names itself; null: the host decides
     * @param int|null $onBehalfOfUserId the participant the signed-in person writes for; null: the write is the person's own. Set it through {@see self::withOnBehalfOf()}, only after the right to do so was decided
     * @param string|null $triggerType the action trigger the server pins for this write; null: the writer did not pin one. Set it through {@see self::withTrigger()}
     * @param string|null $promptRef the push this write was saved after (`job:<id>`); null: the write names none. Set it through {@see self::withPromptRef()}
     */
    public function __construct(
        public string $source = LookupService::DATA_REVISION_SOURCES_FORM,
        public ?int $expectedVersion = null,
        public ?int $restoredFromVersion = null,
        public bool $interactive = false,
        public ?\Closure $targetGuard = null,
        public ?\Closure $planGuard = null,
        public ?string $contentRef = null,
        public ?string $pageRef = null,
        public ?string $randomSeed = null,
        public ?ActorKind $actorKind = null,
        public ?string $writer = null,
        public ?int $onBehalfOfUserId = null,
        public ?string $triggerType = null,
        public ?string $promptRef = null,
    ) {
    }

    /**
     * The same context with the action trigger the server pins. A client never supplies it;
     * an interactive write that still holds `trigger_type` in the data is refused.
     *
     * @throws \InvalidArgumentException when `$triggerType` is empty
     */
    public function withTrigger(string $triggerType): self
    {
        if ($triggerType === '') {
            throw new \InvalidArgumentException('A pinned trigger type is a non-empty lookup code.');
        }

        return new self(
            $this->source,
            $this->expectedVersion,
            $this->restoredFromVersion,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $this->contentRef,
            $this->pageRef,
            $this->randomSeed,
            $this->actorKind,
            $this->writer,
            $this->onBehalfOfUserId,
            $triggerType,
            $this->promptRef,
        );
    }

    public function trigger(): ?string
    {
        return $this->triggerType;
    }

    /**
     * The same context for a write saved after the push `$ref` names (`job:<id>`). The row keeps the newest
     * prompt any write named; a write without one never clears it.
     *
     * @throws \InvalidArgumentException when `$ref` is empty or longer than the column
     */
    public function withPromptRef(string $ref): self
    {
        if ($ref === '' || strlen($ref) > 191) {
            throw new \InvalidArgumentException('A prompt reference is 1 to 191 characters long.');
        }

        return new self(
            $this->source,
            $this->expectedVersion,
            $this->restoredFromVersion,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $this->contentRef,
            $this->pageRef,
            $this->randomSeed,
            $this->actorKind,
            $this->writer,
            $this->onBehalfOfUserId,
            $this->triggerType,
            $ref,
        );
    }

    public function promptRef(): ?string
    {
        return $this->promptRef;
    }

    /**
     * The context of a person's request. `$expectedVersion` is checked for a
     * real version before anything is written; the guards run under the lock.
     *
     * @param (\Closure(LockedRecord): void)|null $targetGuard
     * @param (\Closure(RestorePlan): void)|null $planGuard
     */
    public static function interactive(
        string $source,
        ?int $expectedVersion,
        ?\Closure $targetGuard = null,
        ?\Closure $planGuard = null,
    ): self {
        return new self($source, $expectedVersion, null, true, $targetGuard, $planGuard);
    }

    /**
     * The context of a translation written through the Translations screen or its import (door
     * `LookupService::DATA_REVISION_SOURCES_TRANSLATION`). It is a person's request, so the version the person saw is
     * mandatory. A save through this door changes only translated cells and **does not fire the table's actions**
     * ({@see self::firesActions()}): translating a text is not a participant event, and a planned job would run for
     * every translated row. The revision's door says so afterwards.
     */
    public static function translation(?int $expectedVersion): self
    {
        return self::interactive(LookupService::DATA_REVISION_SOURCES_TRANSLATION, $expectedVersion);
    }

    /**
     * Whether a save through this context hands the record to the actions of its table (the planning job of rule 6.2d).
     * Only the door `translation` does not: the writer of translated cells is not an event the actions react to.
     */
    public function firesActions(): bool
    {
        return $this->source !== LookupService::DATA_REVISION_SOURCES_TRANSLATION;
    }

    /** The default door for a caller that did not name one: people save through forms, everything else is the platform. */
    public static function forTransactionBy(string $transactionBy): self
    {
        return new self(
            $transactionBy === LookupService::TRANSACTION_BY_BY_USER
                ? LookupService::DATA_REVISION_SOURCES_FORM
                : LookupService::DATA_REVISION_SOURCES_SYSTEM,
        );
    }

    /**
     * The same context for a write made for the content `$contentRef` names (contract C19): a plugin passes
     * `res:<type>:<id>@v<n>`, a core form `page:<id>@v<n>` or `page:<id>@draft`. The save refuses a `res:` type
     * that no enabled plugin registered, before anything is written.
     *
     * @throws \InvalidArgumentException when `$contentRef` is not a well formed reference
     */
    public function withContentRef(string $contentRef): self
    {
        ContentRef::assertWellFormed($contentRef);

        return new self(
            $this->source,
            $this->expectedVersion,
            $this->restoredFromVersion,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $contentRef,
            $this->pageRef,
            $this->randomSeed,
            $this->actorKind,
            $this->writer,
            $this->onBehalfOfUserId,
            $this->triggerType,
            $this->promptRef,
        );
    }

    /**
     * The same context for a write made on the page version `$pageRef` names (contract C15): `page:<id>@v<n>` or
     * `page:<id>@draft`. The header of the revision and the record row both keep it, so a record can always be
     * traced to the page that collected it. A core form passes the same reference as its content reference.
     *
     * @throws \InvalidArgumentException when `$pageRef` is not a well formed page reference
     */
    public function withPageRef(string $pageRef): self
    {
        if (!ContentRef::isPageRef($pageRef)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a page reference: use page:<id>@v<n> or page:<id>@draft.', $pageRef));
        }

        return new self(
            $this->source,
            $this->expectedVersion,
            $this->restoredFromVersion,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $this->contentRef,
            $pageRef,
            $this->randomSeed,
            $this->actorKind,
            $this->writer,
            $this->onBehalfOfUserId,
            $this->triggerType,
            $this->promptRef,
        );
    }

    /**
     * The same context for a write made through a form of a core page: the page version the person was served is both the
     * content the write was made for (contract C19) and the page version at submit (contract C15), so both carry the same
     * reference (`page:<id>@v<n>` or `page:<id>@draft`).
     *
     * @throws \InvalidArgumentException when `$pageRef` is not a well formed page reference
     */
    public function forPage(string $pageRef): self
    {
        return $this->withContentRef($pageRef)->withPageRef($pageRef);
    }

    /**
     * The same context for a write that came out of a random draw (contract C14): the seed is stored on the header of
     * the revision, so the draw can be re-run from the history.
     *
     * @throws \InvalidArgumentException when the seed is empty or longer than the column
     */
    public function withRandomSeed(string $randomSeed): self
    {
        if ($randomSeed === '' || strlen($randomSeed) > 191) {
            throw new \InvalidArgumentException('A random seed is 1 to 191 characters long.');
        }

        return new self(
            $this->source,
            $this->expectedVersion,
            $this->restoredFromVersion,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $this->contentRef,
            $this->pageRef,
            $randomSeed,
            $this->actorKind,
            $this->writer,
            $this->onBehalfOfUserId,
            $this->triggerType,
            $this->promptRef,
        );
    }

    /**
     * The same context for a writer that knows what kind of actor it is (the on-behalf flows). The host never
     * infers `on_behalf`; a client never chooses it.
     */
    public function withActorKind(ActorKind $actorKind): self
    {
        return new self(
            $this->source,
            $this->expectedVersion,
            $this->restoredFromVersion,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $this->contentRef,
            $this->pageRef,
            $this->randomSeed,
            $actorKind,
            $this->writer,
            $this->onBehalfOfUserId,
            $this->triggerType,
            $this->promptRef,
        );
    }

    /**
     * The same context for a writer that names itself (`plugin:<id>@<semver>`); the host resolves it from the plugin
     * registry, a plugin never states it.
     *
     * @throws \InvalidArgumentException when `$writer` is empty or longer than the column
     */
    public function withWriter(string $writer): self
    {
        if ($writer === '' || strlen($writer) > 191) {
            throw new \InvalidArgumentException('A writer is 1 to 191 characters long.');
        }

        return new self(
            $this->source,
            $this->expectedVersion,
            $this->restoredFromVersion,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $this->contentRef,
            $this->pageRef,
            $this->randomSeed,
            $this->actorKind,
            $writer,
            $this->onBehalfOfUserId,
            $this->triggerType,
            $this->promptRef,
        );
    }

    /**
     * The same context for a person who writes for a participant (contract C6): the participant owns the record and
     * every check of "own record" is made for the participant, while the history names the signed-in person as the
     * actor with the kind `on_behalf` and the participant as the owner. The caller decides first that the form
     * allows it and that the person manages the participant ({@see \App\Service\CMS\OnBehalf\OnBehalfGuard}); this
     * method only carries the decision.
     *
     * @throws \InvalidArgumentException when `$participantId` is not a user id (1 or more)
     */
    public function withOnBehalfOf(int $participantId): self
    {
        if ($participantId < 1) {
            throw new \InvalidArgumentException('The participant of a write on behalf is a user (id 1 or more).');
        }

        return new self(
            $this->source,
            $this->expectedVersion,
            $this->restoredFromVersion,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $this->contentRef,
            $this->pageRef,
            $this->randomSeed,
            ActorKind::OnBehalf,
            $this->writer,
            $participantId,
            $this->triggerType,
            $this->promptRef,
        );
    }

    /**
     * The same context for a restore from `$version`. A restore applies an earlier state, so it takes the
     * references that state was written with (`$contentRef` and `$pageRef`, null when that revision named none); a
     * reference the caller set is replaced.
     */
    public function restoringFrom(int $version, ?string $contentRef = null, ?string $pageRef = null): self
    {
        return new self(
            $this->source,
            $this->expectedVersion,
            $version,
            $this->interactive,
            $this->targetGuard,
            $this->planGuard,
            $contentRef,
            $pageRef,
            $this->randomSeed,
            $this->actorKind,
            $this->writer,
            $this->onBehalfOfUserId,
            $this->triggerType,
            $this->promptRef,
        );
    }
}

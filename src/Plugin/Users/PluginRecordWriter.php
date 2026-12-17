<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Users;

use App\Exception\ServiceException;
use App\Entity\Plugin\Plugin;
use App\Plugin\Data\PluginOwnedTables;
use App\Service\Auth\UserContextService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataService;
use App\Service\CMS\Effective\PageContentRefService;
use App\Service\CMS\Effective\PublicSectionScope;
use App\Service\Core\LookupService;
use App\Service\Push\PushOpenService;
use App\Service\Revision\ActorKind;
use App\Service\Revision\RevisionTraceResolver;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes a record for another user through {@see DataService::saveData()}
 * (contract C20). The data store keeps doing what it always does: version,
 * history, change notices, domain events; this class only decides whether the
 * write is allowed and builds the context that names the door.
 *
 * Order, so that a refusal never leaves a half-done write behind and its audit
 * row is not rolled back with one (rule 4.6d): arguments, table prefix and the
 * identity of the actor (programming errors), then who may write (audited), then
 * the owner and the target record, then the write itself.
 *
 * The history names the user who is signed in, because the data store reads it
 * from the session and the write context carries no author. A non-zero actor
 * is therefore accepted only when it is that user, so the history and the actor
 * the permission was checked for can never differ. Decided 2026-11-26 (task
 * `2026-11-25-plugin-resource-hooks`, part 12).
 */
final class PluginRecordWriter implements PluginRecordWriterInterface
{
    public function __construct(
        private readonly PluginOwnedTables $tables,
        private readonly PluginUserScopeInterface $scope,
        private readonly DataService $dataService,
        private readonly Connection $connection,
        private readonly UserContextService $userContext,
        private readonly PageContentRefService $pageRefs,
        private readonly PushOpenService $pushOpen,
    ) {
    }

    public function saveFor(
        string $pluginId,
        int $ownerUserId,
        int $actorUserId,
        string $tableName,
        array $data,
        ?string $contentRef = null,
        ?int $recordId = null,
        ?int $expectedVersion = null,
        ?string $randomSeed = null,
        ?PublicSectionScope $section = null,
        array $columnLabels = [],
        ?string $prompt = null,
    ): int {
        if ($ownerUserId < 1) {
            throw new \InvalidArgumentException('The owner of a record is a user (id 1 or more).');
        }
        if ($actorUserId < self::SYSTEM_ACTOR) {
            throw new \InvalidArgumentException('The actor is a user id, or SYSTEM_ACTOR (0) for the system.');
        }
        $this->assertRecordAndVersion($recordId, $expectedVersion);
        if (array_key_exists('id_users', $data) && $data['id_users'] !== $ownerUserId) {
            throw new \InvalidArgumentException('The owner of the record is the ownerUserId argument; leave id_users out of the data.');
        }
        $plugin = $this->tables->assertOwned($pluginId, $tableName);
        $this->assertActorIsSignedIn($actorUserId);

        // A malformed content reference is a programming error: it is refused here, before the audited check below.
        $context = $this->context($plugin, $contentRef, $expectedVersion, $randomSeed, $section);
        if ($prompt !== null && $actorUserId === $ownerUserId) {
            $promptRef = $this->pushOpen->promptRefFor($ownerUserId, $prompt);
            if ($promptRef !== null) {
                $context = $context->withPromptRef($promptRef);
            }
        }

        $forSomebodyElse = $actorUserId !== self::SYSTEM_ACTOR && $actorUserId !== $ownerUserId;
        if ($forSomebodyElse && !$this->scope->mayManage($actorUserId, $ownerUserId)) {
            throw new UserNotManagedException($actorUserId, $ownerUserId);
        }
        // A signed-in person who writes for somebody they manage (checked above) enters the record on that person's
        // behalf: the history says so with the word the core forms use. The host decides it, a plugin cannot state or
        // withhold it (decided 2026-11-28, part 4 of the December 2026 rework).
        if ($forSomebodyElse) {
            $context = $context->withActorKind(ActorKind::OnBehalf);
        }

        if ($this->connection->fetchOne('SELECT 1 FROM users WHERE id = :id', ['id' => $ownerUserId]) === false) {
            throw new ServiceException('user_not_found', Response::HTTP_NOT_FOUND);
        }

        if ($recordId !== null) {
            $owner = $this->ownerOfRecord($tableName, $recordId);
            // A visitor's record (no owner) is taken over only by the signed-in user it then belongs to.
            $takeOver = $owner === null && $actorUserId === $ownerUserId;
            if ($owner !== $ownerUserId && !$takeOver) {
                throw new ServiceException('record_not_found', Response::HTTP_NOT_FOUND);
            }
        }

        $data['id_users'] = $ownerUserId;

        return $this->save($tableName, $data, $actorUserId, $recordId, $columnLabels, $context);
    }

    public function saveWithoutOwner(
        string $pluginId,
        string $tableName,
        array $data,
        ?string $contentRef = null,
        ?int $recordId = null,
        ?int $expectedVersion = null,
        ?string $randomSeed = null,
        ?PublicSectionScope $section = null,
        array $columnLabels = [],
    ): int {
        $this->assertRecordAndVersion($recordId, $expectedVersion);
        if (array_key_exists('id_users', $data)) {
            throw new \InvalidArgumentException('A record without an owner names no user; leave id_users out of the data.');
        }
        $plugin = $this->tables->assertOwned($pluginId, $tableName);
        // The data store gives a new record the signed-in user as owner; that user's record is written with saveFor.
        $signedIn = $this->userContext->getEffectiveUserId();
        if ($signedIn !== null) {
            throw new \InvalidArgumentException(sprintf('User %d is signed in: a record of a signed-in user has them as owner, so a plugin writes it with saveFor.', $signedIn));
        }
        $context = $this->context($plugin, $contentRef, $expectedVersion, $randomSeed, $section);

        if ($recordId !== null && $this->ownerOfRecord($tableName, $recordId) !== null) {
            throw new ServiceException('record_not_found', Response::HTTP_NOT_FOUND);
        }

        return $this->save($tableName, $data, self::SYSTEM_ACTOR, $recordId, $columnLabels, $context);
    }

    public function deleteRecord(string $pluginId, int $actorUserId, string $tableName, int $recordId): void
    {
        if ($actorUserId < self::SYSTEM_ACTOR) {
            throw new \InvalidArgumentException('The actor is a user id, or SYSTEM_ACTOR (0) for the system.');
        }
        $this->assertRecordAndVersion($recordId, null);
        $plugin = $this->tables->assertOwned($pluginId, $tableName);
        $this->assertActorIsSignedIn($actorUserId);

        $table = $this->dataService->getDataTableByName($tableName);
        $deleted = $table !== null && $this->dataService->deleteData(
            (int) $table->getId(),
            $recordId,
            false,
            $this->context($plugin, null, null, null, null),
        );
        if (!$deleted) {
            throw new ServiceException('record_not_found', Response::HTTP_NOT_FOUND);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $columnLabels
     */
    private function save(string $tableName, array $data, int $actorUserId, ?int $recordId, array $columnLabels, RecordWriteContext $context): int
    {
        $saved = $this->dataService->saveData(
            $tableName,
            $data,
            $actorUserId !== self::SYSTEM_ACTOR ? LookupService::TRANSACTION_BY_BY_USER : LookupService::TRANSACTION_BY_BY_SYSTEM,
            $recordId !== null ? ['record_id' => $recordId] : null,
            false,
            $columnLabels === [] ? null : $columnLabels,
            $context,
        );
        if ($saved === false) {
            throw new ServiceException('record_not_found', Response::HTTP_NOT_FOUND);
        }

        return $saved;
    }

    /**
     * The door is the plugin's, and so is the writer (F289): the host resolves `plugin:<id>@<semver>` from the
     * registry, the plugin never states it. The seed of the draw the write came out of (C14) and the page version the
     * section was served at (C15) are stored on the record and its revision. A malformed content reference throws.
     */
    private function context(Plugin $plugin, ?string $contentRef, ?int $expectedVersion, ?string $randomSeed, ?PublicSectionScope $section): RecordWriteContext
    {
        $context = (new RecordWriteContext(source: LookupService::DATA_REVISION_SOURCES_PLUGIN, expectedVersion: $expectedVersion))
            ->withWriter(RevisionTraceResolver::pluginWriter($plugin->getPluginId(), $plugin->getVersion()));
        if ($contentRef !== null) {
            $context = $context->withContentRef($contentRef);
        }
        if ($randomSeed !== null) {
            $context = $context->withRandomSeed($randomSeed);
        }
        if ($section !== null) {
            $context = $context->withPageRef($this->pageRefs->forEffective($section->effective));
        }

        return $context;
    }

    /**
     * The owner of a record of the table (null: the record has none).
     *
     * @throws ServiceException 404 `record_not_found` when the table has no such record
     */
    private function ownerOfRecord(string $tableName, int $recordId): ?int
    {
        $table = $this->dataService->getDataTableByName($tableName);
        $row = $table !== null ? $this->dataService->findRecordInTable((int) $table->getId(), $recordId) : null;
        if ($row === null) {
            throw new ServiceException('record_not_found', Response::HTTP_NOT_FOUND);
        }

        return $row->getIdUsers();
    }

    private function assertRecordAndVersion(?int $recordId, ?int $expectedVersion): void
    {
        if ($recordId !== null && $recordId < 1) {
            throw new \InvalidArgumentException('A record id is 1 or more.');
        }
        if ($expectedVersion !== null && ($recordId === null || $expectedVersion < 1)) {
            throw new \InvalidArgumentException('An expected version is 1 or more and belongs to a change of a record that exists.');
        }
    }

    /**
     * A person named as actor must be the one who is signed in: the history shows that person (the effective user,
     * the impersonated one when an administrator impersonates), and this class does not let it differ from the actor
     * the permission was checked for. {@see self::SYSTEM_ACTOR} names nobody and is always accepted.
     */
    private function assertActorIsSignedIn(int $actorUserId): void
    {
        if ($actorUserId === self::SYSTEM_ACTOR) {
            return;
        }

        $signedIn = $this->userContext->getEffectiveUserId();
        if ($signedIn !== $actorUserId) {
            throw new \InvalidArgumentException(sprintf(
                'Actor %d is not the signed-in user (%s): the history of a record names the signed-in user, so a plugin names that user, or SYSTEM_ACTOR (0) when no person writes.',
                $actorUserId,
                $signedIn === null ? 'nobody' : (string) $signedIn,
            ));
        }
    }
}

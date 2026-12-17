<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Revision;

use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes the revision journal (contract C2): a change or a snapshot as the next revision of an item, inside the
 * transaction of the change, and hides a revision from the lists. Values are stored once per scope. Reached
 * through {@see RevisionJournal} (task 2026-12-08-architecture-cleanup part 10).
 */
final class RevisionJournalWriter extends BaseService
{
    private const INSERT_CHUNK = 200;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupService $lookupService,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Store one persisted change of an item as the next revision.
     *
     * Every {@see RevisionJournal::CHECKPOINT_EVERY}th version is a checkpoint and also stores `$stateAfter`.
     *
     * @param list<array{before: ?RevisionPart, after: ?RevisionPart}> $changes what changed ({@see RevisionJournal::diff()}); may be empty (the delete of an empty record)
     * @param array<string, RevisionPart>|null $stateAfter the whole state after the change; required for a checkpoint version
     * @return int the id of the revision header
     */
    public function append(RevisionDraft $draft, array $changes, ?array $stateAfter = null): int
    {
        $this->assertInTransaction();

        $checkpoint = $draft->version % RevisionJournal::CHECKPOINT_EVERY === 0;
        if ($checkpoint && $stateAfter === null) {
            throw new \LogicException('A checkpoint version stores the state after the change; pass it.');
        }

        $revisionId = $this->insertHeader($draft, $checkpoint);

        $known = [];
        $entries = [];
        foreach ($changes as $change) {
            $part = $change['after'] ?? $change['before'];
            if ($part === null) {
                continue;
            }
            $entries[] = [
                'part' => $part,
                'before' => $change['before'] !== null ? $this->valueId($draft->scopeKey, $change['before']->value, $known) : null,
                'after' => $change['after'] !== null ? $this->valueId($draft->scopeKey, $change['after']->value, $known) : null,
                'snapshot' => false,
            ];
        }
        if ($checkpoint) {
            foreach ($stateAfter as $part) {
                $entries[] = ['part' => $part, 'before' => null, 'after' => $this->valueId($draft->scopeKey, $part->value, $known), 'snapshot' => true];
            }
        }
        $this->insertEntries($revisionId, $entries);

        return $revisionId;
    }

    /**
     * Store the whole state of an item as a checkpoint revision: the starting point of an item whose history begins
     * after it already existed (the `baseline`), or a version that is stored whole.
     *
     * @param array<string, RevisionPart> $parts
     * @return int the id of the revision header
     */
    public function appendSnapshot(RevisionDraft $draft, array $parts): int
    {
        $this->assertInTransaction();

        $revisionId = $this->insertHeader($draft, true);

        $known = [];
        $entries = [];
        foreach ($parts as $part) {
            $entries[] = ['part' => $part, 'before' => null, 'after' => $this->valueId($draft->scopeKey, $part->value, $known), 'snapshot' => true];
        }
        $this->insertEntries($revisionId, $entries);

        return $revisionId;
    }

    /**
     * Take a revision out of the lists ("delete" a page version): the revision, its values and every record that
     * names it stay, so a reference to it still resolves with {@see RevisionJournal::stateAt()}. Runs in the caller's
     * transaction.
     *
     * @return bool false when the revision does not exist or is hidden already
     */
    public function hide(string $kind, int $itemId, int $version): bool
    {
        $this->assertInTransaction();

        return (int) $this->connection()->executeStatement(
            'UPDATE revisions SET hidden_at = :at WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind')
            . ' AND item_id = :item AND version = :version AND hidden_at IS NULL',
            [
                'at' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'kind' => $kind,
                'item' => $itemId,
                'version' => $version,
            ],
        ) === 1;
    }

    private function insertHeader(RevisionDraft $draft, bool $checkpoint): int
    {
        $trace = $draft->trace;
        $this->connection()->executeStatement(
            'INSERT INTO revisions (id_revision_kinds, item_id, version, scope_key, created_at, id_users, id_impersonating_users, actor_kind,'
            . ' id_owner_users, id_sources, id_operations, id_transactions, id_scheduled_jobs, writer, content_ref, page_ref,'
            . ' membership_ref, random_seed, restored_from_version, is_checkpoint, label, published_at)'
            . ' VALUES (' . LookupCodeSql::revisionKindId(':kind') . ', :item, :version, :scope, :at, :actor, :impersonator, :actorKind, :owner, :source, :operation,'
            . ' :tx, :job, :writer, :contentRef, :pageRef, :membershipRef, :seed, :restored, :checkpoint, :label, :published)',
            [
                'kind' => $draft->kind,
                'item' => $draft->itemId,
                'version' => $draft->version,
                'scope' => $draft->scopeKey,
                'at' => \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'actor' => $trace->userId,
                'impersonator' => $trace->impersonatingUserId,
                'actorKind' => $trace->actorKind->value,
                'owner' => $draft->ownerUserId,
                'source' => $this->lookupId(LookupService::DATA_REVISION_SOURCES, $draft->source),
                'operation' => $this->lookupId(LookupService::DATA_REVISION_OPERATIONS, $draft->operation),
                'tx' => $draft->transactionId,
                'job' => $trace->scheduledJobId,
                'writer' => $trace->writer,
                'contentRef' => $draft->contentRef,
                'pageRef' => $draft->pageRef,
                'membershipRef' => $draft->membershipRef,
                'seed' => $draft->randomSeed,
                'restored' => $draft->restoredFromVersion,
                'checkpoint' => $checkpoint ? 1 : 0,
                'label' => $draft->label,
                'published' => $draft->publishedAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        );

        return $this->asInt($this->connection()->lastInsertId());
    }

    /**
     * @param list<array{part: RevisionPart, before: ?int, after: ?int, snapshot: bool}> $entries
     */
    private function insertEntries(int $revisionId, array $entries): void
    {
        foreach (array_chunk($entries, self::INSERT_CHUNK) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $index => $entry) {
                $placeholders[] = "(:rev$index, :path$index, :label$index, :lang$index, :snap$index, :before$index, :after$index)";
                $params["rev$index"] = $revisionId;
                $params["path$index"] = $entry['part']->path;
                $params["label$index"] = $entry['part']->label !== null ? mb_substr($entry['part']->label, 0, 255) : null;
                $params["lang$index"] = $entry['part']->languageId;
                $params["snap$index"] = $entry['snapshot'] ? 1 : 0;
                $params["before$index"] = $entry['before'];
                $params["after$index"] = $entry['after'];
            }
            $this->connection()->executeStatement(
                'INSERT INTO revision_changes (id_revisions, path, label, id_languages, is_snapshot, id_before_values, id_after_values)'
                . ' VALUES ' . implode(', ', $placeholders),
                $params,
            );
        }
    }

    /**
     * The id of the stored value with exactly this content in this scope, stored now when there is none. The digest
     * finds the candidates; the bytes decide, so a collision can never hand out someone else's content (a different
     * value with the same digest is stored beside the other: the index is not unique). The scope is the item, which
     * the caller holds locked.
     *
     * @param array<string, array{id: int, content: string}> $known values of this scope already resolved by the current call, by digest
     */
    private function valueId(string $scopeKey, string $content, array &$known): int
    {
        $hash = hash('sha256', $content);
        if (isset($known[$hash]) && $known[$hash]['content'] === $content) {
            return $known[$hash]['id'];
        }
        $length = strlen($content);

        $existing = $this->connection()->fetchOne(
            'SELECT id FROM revision_values WHERE scope_key = :scope AND content_hash = :hash'
            . ' AND byte_length = :length AND BINARY content = BINARY :content LIMIT 1',
            ['scope' => $scopeKey, 'hash' => $hash, 'length' => $length, 'content' => $content],
        );
        if ($existing !== false) {
            $id = $this->asInt($existing);
            $known[$hash] = ['id' => $id, 'content' => $content];

            return $id;
        }

        $this->connection()->executeStatement(
            'INSERT INTO revision_values (scope_key, content_hash, byte_length, encoding_version, content)'
            . ' VALUES (:scope, :hash, :length, :encoding, :content)',
            ['scope' => $scopeKey, 'hash' => $hash, 'length' => $length, 'encoding' => 1, 'content' => $content],
        );
        $id = $this->asInt($this->connection()->lastInsertId());
        $known[$hash] = ['id' => $id, 'content' => $content];

        return $id;
    }

    private function lookupId(string $type, string $code): int
    {
        $id = $this->lookupService->getLookupIdByCode($type, $code);
        if ($id === null) {
            throw ServiceException::withText('lookup_missing', "Lookup $type/$code is missing", Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->asInt($id);
    }

    private function assertInTransaction(): void
    {
        if (!$this->connection()->isTransactionActive()) {
            throw new \LogicException('The revision journal is written inside the transaction of the change it describes.');
        }
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

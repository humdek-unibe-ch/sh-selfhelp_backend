<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Revision;

use App\Exception\ServiceException;
use App\Plugin\Registry\PluginRegistryService;
use App\Plugin\Resource\RegisteredResourceTypes;
use App\Repository\LookupCodeSql;
use App\Service\Core\LookupService;
use App\Service\Revision\RevisionDraft;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionPart;
use App\Service\Revision\RevisionTraceResolver;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The plugin API of the one revision journal (contract C8): the versions of a plugin's items live in
 * {@see RevisionJournal} under the kind `res:<type>`, one item per `(kind, id)`, and this class is the only door a
 * plugin has to them.
 *
 * What the host decides, never the plugin: the door (`plugin`), the writer (`plugin:<id>@<semver>`, resolved from the
 * enabled plugin that registers the type) and the actor (the signed-in person, a visitor, a job or the system, as
 * {@see RevisionTraceResolver} derives it, F317). A snapshot is stored as parts, one per top-level key, so the history
 * lists what changed and an unchanged part costs no storage; every 20th version is a checkpoint, so a state is never
 * rebuilt from more than 20 versions.
 *
 * Writes join the caller's transaction (the item and its version commit together) or open one. A write first takes a
 * lock on the item's newest version, so two requests recording the same item one after the other get versions 5 and 6
 * and never both 5.
 */
final class PluginRevisionJournal implements PluginRevisionJournalInterface
{
    /** The journal kind of the items of a plugin type (`res:<type>`, the same prefix as a content reference). */
    private const KIND_PREFIX = 'res:';

    public function __construct(
        private readonly RevisionJournal $journal,
        private readonly RegisteredResourceTypes $types,
        private readonly PluginRegistryService $registry,
        private readonly RevisionTraceResolver $traces,
        private readonly Connection $connection,
    ) {
    }

    public function recordVersion(string $type, int $id, array $snapshot, ?string $label = null): int
    {
        $pluginId = $this->assertWritable($type, $id);
        $parts = $this->partsOf($snapshot);
        $label = $this->cleanLabel($label);
        $kind = self::kindOf($type);

        return $this->inTransaction(function () use ($type, $id, $pluginId, $parts, $label, $kind): int {
            $current = $this->lockedCurrentVersion($kind, $id);

            $before = [];
            if ($current > 0) {
                if ($this->operationOf($kind, $id, $current) === LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED) {
                    throw new \LogicException(sprintf('%s %d is marked deleted; restore it before recording a new version.', $type, $id));
                }
                $before = $this->journal->stateAt($kind, $id, $current);
            }

            $changes = RevisionJournal::diff($before, $parts);
            if ($current > 0 && $changes === []) {
                return $current;
            }

            $version = $current + 1;
            $this->journal->append(
                $this->draft(
                    $type,
                    $id,
                    $version,
                    $current === 0 ? LookupService::DATA_REVISION_OPERATIONS_CREATE : LookupService::DATA_REVISION_OPERATIONS_UPDATE,
                    $pluginId,
                    $label,
                ),
                $changes,
                $parts,
            );

            return $version;
        });
    }

    public function currentVersion(string $type, int $id): int
    {
        $this->assertTypeShape($type);

        return $id < 1 ? 0 : $this->journal->currentVersion(self::kindOf($type), $id);
    }

    public function stateAt(string $type, int $id, int $version): ?array
    {
        $this->assertTypeShape($type);
        if ($id < 1 || $version < 1) {
            return null;
        }

        try {
            $parts = $this->journal->stateAt(self::kindOf($type), $id, $version);
        } catch (ServiceException $e) {
            if ($e->getCode() === Response::HTTP_NOT_FOUND) {
                return null;
            }
            throw $e;
        }

        $state = [];
        foreach ($parts as $part) {
            try {
                $state[$part->path] = json_decode($part->value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \RuntimeException(sprintf('The stored part "%s" of %s %d at version %d is not valid JSON.', $part->path, $type, $id, $version), 0, $e);
            }
        }
        // The same keys in the same order whatever order the parts were stored in.
        ksort($state, SORT_STRING);

        return $state;
    }

    public function history(string $type, int $id, int $page = 1, int $pageSize = 20): array
    {
        $this->assertTypeShape($type);
        if ($id < 1) {
            $page = max(1, $page);
            $pageSize = min(RevisionJournal::MAX_PAGE_SIZE, max(1, $pageSize));

            return ['items' => [], 'total' => 0, 'page' => $page, 'page_size' => $pageSize];
        }

        return $this->journal->history(self::kindOf($type), $id, $page, $pageSize);
    }

    public function markDeleted(string $type, int $id): int
    {
        $pluginId = $this->assertWritable($type, $id);
        $kind = self::kindOf($type);

        return $this->inTransaction(function () use ($type, $id, $pluginId, $kind): int {
            $current = $this->lockedCurrentVersion($kind, $id);
            if ($current < 1) {
                throw new \LogicException(sprintf('The journal holds no version of %s %d; record one before marking it deleted.', $type, $id));
            }
            if ($this->operationOf($kind, $id, $current) === LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED) {
                return $current;
            }

            // The version keeps the state the item had: what was deleted stays readable and comes back unchanged on restore.
            $state = $this->journal->stateAt($kind, $id, $current);
            $version = $current + 1;
            $this->journal->append(
                $this->draft($type, $id, $version, LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED, $pluginId, null),
                [],
                $state,
            );

            return $version;
        });
    }

    public function restore(string $type, int $id): int
    {
        $pluginId = $this->assertWritable($type, $id);
        $kind = self::kindOf($type);

        return $this->inTransaction(function () use ($type, $id, $pluginId, $kind): int {
            $current = $this->lockedCurrentVersion($kind, $id);
            if ($current < 1) {
                throw new \LogicException(sprintf('The journal holds no version of %s %d; there is nothing to restore.', $type, $id));
            }
            if ($this->operationOf($kind, $id, $current) !== LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED) {
                return $current;
            }

            $state = $this->journal->stateAt($kind, $id, $current);
            $version = $current + 1;
            $this->journal->append(
                $this->draft($type, $id, $version, LookupService::DATA_REVISION_OPERATIONS_RESTORE, $pluginId, null, $current - 1),
                [],
                $state,
            );

            return $version;
        });
    }

    /** The journal kind of the items of a plugin type. */
    public static function kindOf(string $type): string
    {
        return self::KIND_PREFIX . $type;
    }

    /**
     * A write needs a type an enabled plugin registers and an item id; the writer is that plugin.
     *
     * @return string the manifest id of the plugin that registers the type
     * @throws \InvalidArgumentException
     */
    private function assertWritable(string $type, int $id): string
    {
        $this->types->assertRegistered($type);
        if ($id < 1) {
            throw new \InvalidArgumentException('The id of an item is 1 or more.');
        }

        $pluginId = $this->types->pluginIdOf($type);
        if ($pluginId === null) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a resource type of an enabled plugin.', $type));
        }

        return $pluginId;
    }

    /**
     * Reading is allowed for any well formed type: the history of a plugin that is gone is stored data.
     *
     * @throws \InvalidArgumentException
     */
    private function assertTypeShape(string $type): void
    {
        if (preg_match(RegisteredResourceTypes::CODE_PATTERN, $type) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not the code of a resource type.', $type));
        }
    }

    /**
     * @param array<array-key, mixed> $snapshot
     * @return array<string, RevisionPart> keyed by the identity of the part
     * @throws \InvalidArgumentException
     */
    private function partsOf(array $snapshot): array
    {
        if ($snapshot !== [] && array_is_list($snapshot)) {
            throw new \InvalidArgumentException('A snapshot is a map of names to values, not a list.');
        }

        $parts = [];
        foreach ($snapshot as $key => $value) {
            $path = (string) $key;
            if ($path === '' || strlen($path) > self::MAX_KEY_LENGTH) {
                throw new \InvalidArgumentException(sprintf('A snapshot key is 1 to %d characters long.', self::MAX_KEY_LENGTH));
            }

            try {
                $json = json_encode(
                    self::canonical($value),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
                );
            } catch (\JsonException $e) {
                throw new \InvalidArgumentException(sprintf('The value of "%s" cannot be stored: %s', $path, $e->getMessage()), 0, $e);
            }

            $part = new RevisionPart($path, null, null, $json);
            $parts[$part->identity()] = $part;
        }

        return $parts;
    }

    /**
     * The same value with the keys of every object sorted, so one state always produces the same bytes; the order of
     * a list is kept.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);
        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = self::canonical($item);
        }
        if (!$isList) {
            ksort($result, SORT_STRING);
        }

        return $result;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function cleanLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $label = trim($label);
        if ($label === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            throw new \InvalidArgumentException(sprintf('A label is 1 to %d characters long.', self::MAX_LABEL_LENGTH));
        }

        return $label;
    }

    private function draft(string $type, int $id, int $version, string $operation, string $pluginId, ?string $label, ?int $restoredFromVersion = null): RevisionDraft
    {
        $plugin = $this->registry->findByPluginId($pluginId);
        if ($plugin === null) {
            throw new \LogicException(sprintf('Plugin "%s" registers type "%s" but is not installed.', $pluginId, $type));
        }

        $kind = self::kindOf($type);

        return new RevisionDraft(
            kind: $kind,
            itemId: $id,
            scopeKey: $kind . ':' . $id,
            version: $version,
            operation: $operation,
            source: LookupService::DATA_REVISION_SOURCES_PLUGIN,
            trace: $this->traces->forWrite(
                LookupService::DATA_REVISION_SOURCES_PLUGIN,
                false,
                null,
                RevisionTraceResolver::pluginWriter($pluginId, $plugin->getVersion()),
            ),
            restoredFromVersion: $restoredFromVersion,
            label: $label,
        );
    }

    /**
     * The newest version of the item, read with a lock so that a second writer waits for the first one to commit and
     * then sees its version.
     */
    private function lockedCurrentVersion(string $kind, int $id): int
    {
        $version = $this->connection->fetchOne(
            'SELECT MAX(version) FROM revisions WHERE id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND item_id = :item FOR UPDATE',
            ['kind' => $kind, 'item' => $id],
        );

        return is_numeric($version) ? (int) $version : 0;
    }

    private function operationOf(string $kind, int $id, int $version): ?string
    {
        $operation = $this->connection->fetchOne(
            'SELECT op.lookup_code FROM revisions r JOIN lookups op ON op.id = r.id_operations'
            . ' WHERE r.id_revision_kinds = ' . LookupCodeSql::revisionKindId(':kind') . ' AND r.item_id = :item AND r.version = :version',
            ['kind' => $kind, 'item' => $id, 'version' => $version],
        );

        return is_string($operation) ? $operation : null;
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function inTransaction(\Closure $work): mixed
    {
        if ($this->connection->isTransactionActive()) {
            return $work();
        }

        return $this->connection->transactional($work);
    }
}

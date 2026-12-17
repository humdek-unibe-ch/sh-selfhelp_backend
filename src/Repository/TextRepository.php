<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Text;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The SQL of the `texts` table, the only place that mutates it. Only {@see \App\Service\Text\TextStore} calls the
 * mutating methods (`upsert`, `delete*`, `copyOwner`); `TextStoreOnlyWriterGuardTest` fails on any other caller.
 *
 * This class knows no language chain and no key rule: a caller passes the language ids to read and the keys to
 * write. Reads return plain rows so a service can pick along its own chain.
 *
 * @extends ServiceEntityRepository<Text>
 */
class TextRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Text::class);
    }

    /**
     * The stored texts of owners of one kind.
     *
     * @param list<int> $ownerIds
     * @param list<int>|null $languageIds only these languages; null = every language
     * @param list<string>|null $keys only these keys; null = every key
     * @param string|null $keyPrefix only keys that start with this prefix
     *
     * @return list<array{owner_id: int, text_key: string, language_id: int, content: string}>
     */
    public function fetch(string $ownerKind, array $ownerIds, ?array $languageIds = null, ?array $keys = null, ?string $keyPrefix = null): array
    {
        if ($ownerIds === [] || $languageIds === [] || $keys === []) {
            return [];
        }

        $sql = 'SELECT owner_id, text_key, id_languages, content FROM texts WHERE ' . self::ownerKindIs() . ' AND owner_id IN (:owners)';
        $params = ['kind' => $ownerKind, 'owners' => $ownerIds];
        $types = ['owners' => ArrayParameterType::INTEGER];
        if ($languageIds !== null) {
            $sql .= ' AND id_languages IN (:languages)';
            $params['languages'] = $languageIds;
            $types['languages'] = ArrayParameterType::INTEGER;
        }
        if ($keys !== null) {
            $sql .= ' AND text_key IN (:keys)';
            $params['keys'] = $keys;
            $types['keys'] = ArrayParameterType::STRING;
        }
        if ($keyPrefix !== null) {
            $sql .= ' AND text_key LIKE :prefix';
            $params['prefix'] = self::likeEscape($keyPrefix) . '%';
        }
        $sql .= ' ORDER BY owner_id, text_key, id_languages';

        $rows = [];
        foreach ($this->connection()->fetchAllAssociative($sql, $params, $types) as $row) {
            $rows[] = [
                'owner_id' => self::intOf($row['owner_id'] ?? 0),
                'text_key' => self::stringOf($row['text_key'] ?? ''),
                'language_id' => self::intOf($row['id_languages'] ?? 0),
                'content' => self::stringOf($row['content'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * Every text key of an owner with the languages that have a row for it, `key => list of language ids`.
     *
     * @return array<string, list<int>>
     */
    public function keysOf(string $ownerKind, int $ownerId): array
    {
        $keys = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT text_key, id_languages FROM texts WHERE ' . self::ownerKindIs() . ' AND owner_id = :owner ORDER BY text_key, id_languages',
            ['kind' => $ownerKind, 'owner' => $ownerId],
        ) as $row) {
            $keys[self::stringOf($row['text_key'] ?? '')][] = self::intOf($row['id_languages'] ?? 0);
        }

        return $keys;
    }

    /**
     * The owners of a kind that have at least one text.
     *
     * @return list<int>
     */
    public function ownerIdsOf(string $ownerKind): array
    {
        return array_map(
            static fn (mixed $id): int => self::intOf($id),
            $this->connection()->fetchFirstColumn('SELECT DISTINCT owner_id FROM texts WHERE ' . self::ownerKindIs() . ' ORDER BY owner_id', ['kind' => $ownerKind]),
        );
    }

    /**
     * The owners of a kind that have a text under a key whose content contains a search text (any language).
     *
     * @return list<int>
     */
    public function ownersContaining(string $ownerKind, string $key, string $search): array
    {
        return array_map(self::intOf(...), $this->connection()->fetchFirstColumn(
            'SELECT DISTINCT owner_id FROM texts WHERE ' . self::ownerKindIs() . " AND text_key = :key AND content LIKE :search ESCAPE '!' ORDER BY owner_id",
            ['kind' => $ownerKind, 'key' => $key, 'search' => '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'],
        ));
    }

    /** Writes one text; a second write of the same owner, key and language replaces its content. */
    public function upsert(string $ownerKind, int $ownerId, string $key, int $languageId, string $content, \DateTimeImmutable $now): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO texts (id_text_owner_kinds, owner_id, text_key, id_languages, content, updated_at) '
            . 'VALUES (' . LookupCodeSql::textOwnerKindId(':kind') . ', :owner, :key, :language, :content, :now) AS incoming '
            . 'ON DUPLICATE KEY UPDATE content = incoming.content, updated_at = incoming.updated_at',
            [
                'kind' => $ownerKind,
                'owner' => $ownerId,
                'key' => $key,
                'language' => $languageId,
                'content' => $content,
                'now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
            ['owner' => ParameterType::INTEGER, 'language' => ParameterType::INTEGER],
        );
    }

    /** Deletes one key of an owner in one language, or in every language when `$languageId` is null. */
    public function delete(string $ownerKind, int $ownerId, string $key, ?int $languageId = null): int
    {
        if ($languageId === null) {
            return (int) $this->connection()->executeStatement(
                'DELETE FROM texts WHERE ' . self::ownerKindIs() . ' AND owner_id = :owner AND text_key = :key',
                ['kind' => $ownerKind, 'owner' => $ownerId, 'key' => $key],
            );
        }

        return (int) $this->connection()->executeStatement(
            'DELETE FROM texts WHERE ' . self::ownerKindIs() . ' AND owner_id = :owner AND text_key = :key AND id_languages = :language',
            ['kind' => $ownerKind, 'owner' => $ownerId, 'key' => $key, 'language' => $languageId],
        );
    }

    /**
     * Deletes the keys of an owner that start with `$prefix` and are not in `$keep` (the prune of a structured
     * property after a save: an item that no longer exists loses its texts).
     *
     * @param list<string> $keep
     */
    public function deleteKeysWithPrefixExcept(string $ownerKind, int $ownerId, string $prefix, array $keep): int
    {
        $sql = 'DELETE FROM texts WHERE ' . self::ownerKindIs() . ' AND owner_id = :owner AND text_key LIKE :prefix';
        $params = ['kind' => $ownerKind, 'owner' => $ownerId, 'prefix' => self::likeEscape($prefix) . '%'];
        $types = [];
        if ($keep !== []) {
            $sql .= ' AND text_key NOT IN (:keep)';
            $params['keep'] = $keep;
            $types['keep'] = ArrayParameterType::STRING;
        }

        return (int) $this->connection()->executeStatement($sql, $params, $types);
    }

    /** Deletes every text of an owner (the owner itself is deleted or its texts are replaced). */
    public function deleteOwner(string $ownerKind, int $ownerId): int
    {
        return (int) $this->connection()->executeStatement(
            'DELETE FROM texts WHERE ' . self::ownerKindIs() . ' AND owner_id = :owner',
            ['kind' => $ownerKind, 'owner' => $ownerId],
        );
    }

    /** Removes every text of every owner of a kind. */
    public function deleteOwnerKind(string $ownerKind): int
    {
        return (int) $this->connection()->executeStatement('DELETE FROM texts WHERE ' . self::ownerKindIs(), ['kind' => $ownerKind]);
    }

    /**
     * Copies every text of one owner to another of the same kind (a section duplicate). The target must have no
     * text of its own yet: {@see \App\Service\Text\TextStore::copyOwner()} deletes the target's texts first.
     */
    public function copyOwner(string $ownerKind, int $fromId, int $toId, \DateTimeImmutable $now): int
    {
        return (int) $this->connection()->executeStatement(
            'INSERT INTO texts (id_text_owner_kinds, owner_id, text_key, id_languages, content, updated_at) '
            . 'SELECT id_text_owner_kinds, :to, text_key, id_languages, content, :now FROM texts WHERE ' . self::ownerKindIs() . ' AND owner_id = :from',
            ['kind' => $ownerKind, 'from' => $fromId, 'to' => $toId, 'now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
    }

    /** The filter on the owner kind; the statement binds the kind code as `:kind`. */
    private static function ownerKindIs(): string
    {
        return 'id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId(':kind');
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    /** Escapes `%`, `_` and the escape character for a LIKE pattern (keys contain `%XX` escapes). */
    private static function likeEscape(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    private static function intOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function stringOf(mixed $value): string
    {
        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : '');
    }
}

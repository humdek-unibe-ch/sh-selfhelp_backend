<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Repository\TextRepository;
use App\Service\CMS\Translation\TranslationResolver;
use App\Util\TranslationContentHelper;
use Psr\Clock\ClockInterface;

/**
 * The text store: every text a person reads in a language, one row per owner, key and real language (`texts`).
 *
 * This is the only class that writes `texts` (the repository's mutating methods are called from here and from
 * nowhere else; `TextStoreOnlyWriterGuardTest` fails on any other caller). The owner is named by kind and id: a
 * `section` (its fields' texts and the texts inside its structured properties), a `page` (its title and
 * description), a `navigation_item` (`label`, `description`, `aria_label`), `navigation_settings` (owner id 0,
 * `logo_alt`), an `action` (the keys its config names), an `asset` (`alt`), `global` (owner id 0, one key per
 * global variable), `system` (owner id 0, an override of a system text, {@see SystemTextResolver}) or `res:<type>` (an
 * item of a plugin resource type, keys the plugin chooses, {@see \App\Plugin\Text\PluginTextServiceInterface}). It does no cache clearing and sends no change notice: the service that owns the owner's write
 * path does, in the same operation (rule 3.4).
 *
 * Reading never invents a text. {@see self::all()} returns every stored row; {@see self::resolved()} applies the
 * language chain of {@see TranslationResolver} (the requested language, then the effective default) and leaves a
 * missing text missing. Properties (values that are the same for everybody) are not texts: see {@see PropertyStore}.
 */
final class TextStore
{
    public const OWNER_SECTION = 'section';
    public const OWNER_PAGE = 'page';
    public const OWNER_NAVIGATION_ITEM = 'navigation_item';
    public const OWNER_NAVIGATION_SETTINGS = 'navigation_settings';
    public const OWNER_ACTION = 'action';
    public const OWNER_ASSET = 'asset';
    public const OWNER_GLOBAL = 'global';
    public const OWNER_SYSTEM = 'system';
    /** The owner kind of an item of a plugin resource type is this prefix and the type code. */
    public const OWNER_RESOURCE_PREFIX = 'res:';

    public function __construct(
        private readonly TextRepository $texts,
        private readonly ClockInterface $clock,
    ) {
    }

    // ---- reads -----------------------------------------------------------------------------------------------

    /**
     * Every stored text of the owners.
     *
     * @param list<int> $ownerIds
     * @param list<int>|null $languageIds only these languages; null = every language
     * @param list<string>|null $keys only these keys; null = every key
     * @param string|null $keyPrefix only keys that start with this prefix (a structured property's texts)
     *
     * @return array<int, array<string, array<int, string>>> owner id => key => language id => content
     */
    public function all(string $ownerKind, array $ownerIds, ?array $languageIds = null, ?array $keys = null, ?string $keyPrefix = null): array
    {
        TextKey::assertOwnerKind($ownerKind);

        $byOwner = [];
        foreach ($this->texts->fetch($ownerKind, $ownerIds, $languageIds, $keys, $keyPrefix) as $row) {
            $byOwner[$row['owner_id']][$row['text_key']][$row['language_id']] = $row['content'];
        }

        return $byOwner;
    }

    /**
     * The text of every key along a language chain: the first language of the chain whose text is not missing
     * ({@see TranslationResolver::pickAlong()}). A key with no text anywhere along the chain is not in the answer.
     *
     * @param list<int> $ownerIds
     * @param list<int> $chain the language ids in order ({@see TranslationResolver::chain()})
     * @param list<string>|null $keys only these keys; null = every key
     *
     * @return array<int, array<string, string>> owner id => key => content
     */
    public function resolved(string $ownerKind, array $ownerIds, array $chain, ?array $keys = null, ?string $keyPrefix = null): array
    {
        if ($chain === []) {
            return [];
        }

        $resolved = [];
        foreach ($this->all($ownerKind, $ownerIds, $chain, $keys, $keyPrefix) as $ownerId => $byKey) {
            foreach ($byKey as $key => $byLanguage) {
                $picked = TranslationResolver::pickAlong($byLanguage, $chain);
                if ($picked !== null) {
                    $resolved[$ownerId][$key] = $picked;
                }
            }
        }

        return $resolved;
    }

    /**
     * The keys an owner has a text for, each with the languages that have one.
     *
     * @return array<string, list<int>> key => language ids
     */
    public function keysOf(string $ownerKind, int $ownerId): array
    {
        TextKey::assertOwnerKind($ownerKind);

        return $this->texts->keysOf($ownerKind, $ownerId);
    }

    /**
     * The owners of a kind that have at least one text.
     *
     * @return list<int>
     */
    public function ownerIdsOf(string $ownerKind): array
    {
        TextKey::assertOwnerKind($ownerKind);

        return $this->texts->ownerIdsOf($ownerKind);
    }

    /**
     * The owners of a kind that have a text under a key containing a search text, in any language (a search by alt).
     *
     * @return list<int>
     */
    public function ownersContaining(string $ownerKind, string $key, string $search): array
    {
        TextKey::assertOwnerKind($ownerKind);

        return $this->texts->ownersContaining($ownerKind, $key, $search);
    }

    // ---- writes (the only ones) ------------------------------------------------------------------------------

    /**
     * Stores the text of a key in a real language; an earlier text of the same owner, key and language is
     * replaced. The content is stored as given (an empty text stays an empty row: readers treat it as missing).
     *
     * @throws \App\Exception\ServiceException 400 `text_key_too_long`
     * @throws \InvalidArgumentException a programming error: an owner kind or a key of a shape no caller may give, or a
     *         language that is not a real one (id 0 or less)
     */
    public function write(string $ownerKind, int $ownerId, string $key, int $languageId, string $content): void
    {
        TextKey::assertOwnerKind($ownerKind);
        TextKey::assertValid($key);
        if ($languageId <= 0) {
            throw new \InvalidArgumentException('A text belongs to a real language: ' . $languageId . ' is none.');
        }

        $this->texts->upsert($ownerKind, $ownerId, $key, $languageId, $content, $this->utcNow());
    }

    /**
     * Removes the text of a key in one language, or in every language when `$languageId` is null.
     */
    public function delete(string $ownerKind, int $ownerId, string $key, ?int $languageId = null): void
    {
        TextKey::assertOwnerKind($ownerKind);

        $this->texts->delete($ownerKind, $ownerId, $key, $languageId);
    }

    /**
     * Removes the texts of the keys of an owner that start with `$prefix` and are not in `$keepKeys` (the prune after a
     * save of a structured property: an item that is gone loses its texts).
     *
     * @param list<string> $keepKeys
     */
    public function pruneKeys(string $ownerKind, int $ownerId, string $prefix, array $keepKeys): int
    {
        TextKey::assertOwnerKind($ownerKind);

        return $this->texts->deleteKeysWithPrefixExcept($ownerKind, $ownerId, $prefix, $keepKeys);
    }

    /** Removes every text of an owner (the owner is deleted). */
    public function deleteOwner(string $ownerKind, int $ownerId): void
    {
        TextKey::assertOwnerKind($ownerKind);

        $this->texts->deleteOwner($ownerKind, $ownerId);
    }

    /** Removes every text of every owner of a kind (the resource type of a purged plugin). */
    public function deleteOwnerKind(string $ownerKind): void
    {
        TextKey::assertOwnerKind($ownerKind);

        $this->texts->deleteOwnerKind($ownerKind);
    }

    /**
     * Copies every text of an owner to another owner of the same kind (a section duplicate); the target's own texts
     * are replaced.
     */
    public function copyOwner(string $ownerKind, int $fromId, int $toId): void
    {
        TextKey::assertOwnerKind($ownerKind);

        $this->texts->deleteOwner($ownerKind, $toId);
        $this->texts->copyOwner($ownerKind, $fromId, $toId, $this->utcNow());
    }

    private function utcNow(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * Whether a stored text is missing for the chain's readers: absent, `''` or effectively empty rich text.
     */
    public static function isMissing(?string $content): bool
    {
        return TranslationContentHelper::isEffectivelyEmpty($content);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Exception\ServiceException;
use App\Service\CMS\Admin\PageEditLockService;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Reads the translation units for the Translations screen (contracts C3 and C4): the entries of one target language
 * with their source, hashes and rights, and the counts per language and kind. The units of the items the caller may
 * read come from the kind adapters; the source is the value in the effective default language, the target the value
 * in the requested language. Nothing a caller's answer holds is cached (rule 3.8): the rights are the caller's.
 *
 * @phpstan-type TranslationEntry array{unit_id: string, kind: string, item_id: int, item_label: string, context: string, format: string, field_type: string, field_name: string|null, variables: array{context: string, id: int|null}|null, source: string|null, source_hash: string, target: string|null, target_hash: string, missing: bool, can_update: bool, page_id: int|null, context_page_ids: list<int>, locked_by: array{user_id: int, name: string}|null, expected_version: int|null}
 * @phpstan-type EntriesAnswer array{language_id: int, source_language_id: int, total: int, page: int, per_page: int, entries: list<TranslationEntry>}
 * @phpstan-type SummaryAnswer array{default_language_id: int, languages: list<array{language_id: int, locale: string, language: string, kinds: list<array{kind: string, missing: int, total: int}>}>}
 */
final class TranslationReader implements ResetInterface
{
    public const STATUS_MISSING = 'missing';
    public const STATUS_ALL = 'all';

    public const ERROR_INVALID_LANGUAGE = 'invalid_language';

    /** @var array<int, array{user_id: int, name: string}|null> page id => the person who holds the edit lock, read once */
    private array $locks = [];

    public function __construct(
        private readonly TranslationAccess $access,
        private readonly TranslationAdapters $adapters,
        private readonly TranslationResolver $resolver,
        private readonly PageEditLockService $pageLocks,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** A new request starts (a worker process serves many): the locks read for the last one are history. */
    public function reset(): void
    {
        $this->locks = [];
    }

    /**
     * The kinds whose units are written in the effective default language too: their default text has no other
     * editor (the global values; the system texts follow in part 3). Every other kind is edited in the default language
     * only in its own editor.
     */
    public const DEFAULT_LANGUAGE_KINDS = [TranslationKind::GLOBAL, TranslationKind::SYSTEM];

    /** Whether the units of a kind are written in a language (the default language only for {@see self::DEFAULT_LANGUAGE_KINDS}). */
    public static function isTarget(string $kind, int $languageId, int $defaultLanguageId): bool
    {
        return $languageId !== $defaultLanguageId || in_array($kind, self::DEFAULT_LANGUAGE_KINDS, true);
    }

    /**
     * A language the Translations screen can fill: a real language that exists. The effective default language is one too
     * for the kinds in {@see self::DEFAULT_LANGUAGE_KINDS}; {@see self::isTarget()} leaves it out for every other kind.
     *
     * @throws ServiceException 400 `invalid_language`
     */
    public function assertTargetLanguage(int $languageId): void
    {
        // The default language is a target too, for the kinds whose default text has no other editor (DEFAULT_LANGUAGE_KINDS)
        if ($languageId <= 0 || !$this->languageExists($languageId)) {
            throw new ServiceException(
                self::ERROR_INVALID_LANGUAGE,
                Response::HTTP_BAD_REQUEST,
                ['code' => self::ERROR_INVALID_LANGUAGE, 'language_id' => $languageId],
            );
        }
    }

    /**
     * The units of the items the caller may read, of one kind or of all.
     *
     * @return list<TranslationUnitRow>
     */
    public function readableUnits(?string $kind = null, ?int $targetLanguageId = null): array
    {
        $defaultLanguageId = $targetLanguageId === null ? null : $this->resolver->effectiveDefaultLanguageId();
        $caller = $this->access->caller();
        $units = [];
        foreach ($this->adapters->all() as $adapterKind => $adapter) {
            if ($kind !== null && $kind !== $adapterKind) {
                continue;
            }
            if ($targetLanguageId !== null && $defaultLanguageId !== null && !self::isTarget($adapterKind, $targetLanguageId, $defaultLanguageId)) {
                continue;
            }
            foreach ($adapter->units($caller, null) as $unit) {
                if ($unit->canRead) {
                    $units[] = $unit;
                }
            }
        }

        return $units;
    }

    /**
     * One page of the entries of a language (contract C3).
     *
     * @return EntriesAnswer
     * @throws ServiceException 400 `invalid_language`
     */
    public function entries(int $languageId, ?string $kind, string $status, ?string $query, int $page, int $perPage): array
    {
        $this->assertTargetLanguage($languageId);
        $sourceLanguageId = $this->resolver->effectiveDefaultLanguageId();

        $matching = [];
        foreach ($this->readableUnits($kind, $languageId) as $unit) {
            $target = $unit->shownIn($languageId);
            if ($status === self::STATUS_MISSING && $target !== null) {
                continue;
            }
            if ($query !== null && $query !== '' && !self::matches($query, $unit->shownIn($sourceLanguageId), $target, $unit->itemLabel)) {
                continue;
            }
            $matching[] = $unit;
        }
        usort($matching, static fn (TranslationUnitRow $a, TranslationUnitRow $b): int => self::compare($a, $b));

        $slice = array_slice($matching, ($page - 1) * $perPage, $perPage);
        $entries = [];
        foreach ($slice as $unit) {
            $entries[] = $this->entryOf($unit, $sourceLanguageId, $languageId);
        }

        return [
            'language_id' => $languageId,
            'source_language_id' => $sourceLanguageId,
            'total' => count($matching),
            'page' => $page,
            'per_page' => $perPage,
            'entries' => $entries,
        ];
    }

    /**
     * Counts per real language except the default, per kind the caller may read (contract C4).
     *
     * @return SummaryAnswer
     */
    public function summary(): array
    {
        $sourceLanguageId = $this->resolver->effectiveDefaultLanguageId();
        $units = $this->readableUnits(null);

        $languages = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, locale, language FROM languages WHERE id <> :default AND deleted_at IS NULL ORDER BY id',
            ['default' => $sourceLanguageId],
            ['default' => ParameterType::INTEGER],
        ) as $row) {
            $languageId = Rows::int($row['id'] ?? 0);
            $kinds = [];
            foreach (TranslationKind::ALL as $kind) {
                $total = 0;
                $missing = 0;
                foreach ($units as $unit) {
                    if ($unit->kind !== $kind) {
                        continue;
                    }
                    ++$total;
                    if ($unit->shownIn($languageId) === null) {
                        ++$missing;
                    }
                }
                if ($total > 0) {
                    $kinds[] = ['kind' => $kind, 'missing' => $missing, 'total' => $total];
                }
            }
            $languages[] = [
                'language_id' => $languageId,
                'locale' => Rows::string($row['locale'] ?? ''),
                'language' => Rows::string($row['language'] ?? ''),
                'kinds' => $kinds,
            ];
        }

        return ['default_language_id' => $sourceLanguageId, 'languages' => $languages];
    }

    /**
     * One entry of the answer of contract C3.
     *
     * @return TranslationEntry
     */
    public function entryOf(TranslationUnitRow $unit, int $sourceLanguageId, int $languageId): array
    {
        $source = $unit->shownIn($sourceLanguageId);
        $target = $unit->shownIn($languageId);
        $writePage = self::writePageOf($unit);

        return [
            'unit_id' => $unit->unitId,
            'kind' => $unit->kind,
            'item_id' => $unit->itemId,
            'item_label' => $unit->itemLabel,
            'context' => $unit->context,
            'format' => $unit->format,
            'field_type' => $unit->fieldType,
            'field_name' => $unit->fieldName,
            'variables' => $unit->variables,
            'source' => $source,
            'source_hash' => TranslationUnitRow::hashOf($source),
            'target' => $target,
            'target_hash' => TranslationUnitRow::hashOf($target),
            'missing' => $target === null,
            'can_update' => $unit->canUpdate,
            'page_id' => $unit->pageId,
            'context_page_ids' => $unit->contextPageIds,
            'locked_by' => $writePage === null ? null : $this->lockedBy($writePage),
            'expected_version' => $unit->expectedVersion,
        ];
    }

    /**
     * The person who holds the edit lock of a page, or null when nobody else does (the caller's own lock is no
     * obstacle). Read once per page and request.
     *
     * @return array{user_id: int, name: string}|null
     */
    public function lockedBy(int $pageId): ?array
    {
        if (!array_key_exists($pageId, $this->locks)) {
            $status = $this->pageLocks->status($pageId, $this->access->caller()->userId);
            $holder = is_array($status['holder'] ?? null) ? $status['holder'] : null;
            $this->locks[$pageId] = ($status['held'] ?? false) === true && ($status['mine'] ?? false) !== true && $holder !== null
                ? ['user_id' => Rows::int($holder['id'] ?? 0), 'name' => Rows::string($holder['name'] ?? '')]
                : null;
        }

        return $this->locks[$pageId];
    }

    /**
     * The page whose edit lock a write of the unit meets by default: the first page the caller may write the unit
     * through, else the page the unit is listed under.
     */
    public static function writePageOf(TranslationUnitRow $unit): ?int
    {
        return $unit->contextPageIds[0] ?? $unit->pageId;
    }

    /** Whether a page's units may be written now: false while another person holds its edit lock. */
    public function pageIsFree(int $pageId): bool
    {
        return $this->lockedBy($pageId) === null;
    }

    private function languageExists(int $languageId): bool
    {
        return $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM languages WHERE id = :id AND deleted_at IS NULL',
            ['id' => $languageId],
            ['id' => ParameterType::INTEGER],
        ) !== false;
    }

    private static function matches(string $query, ?string $source, ?string $target, string $itemLabel): bool
    {
        foreach ([$source, $target, $itemLabel] as $haystack) {
            if ($haystack !== null && mb_stripos($haystack, $query) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kind, item label, unit id (contract C3). Byte order, so the order is the same on every server.
     */
    private static function compare(TranslationUnitRow $a, TranslationUnitRow $b): int
    {
        return strcmp($a->kind, $b->kind)
            ?: strcmp(mb_strtolower($a->itemLabel), mb_strtolower($b->itemLabel))
            ?: strcmp($a->itemLabel, $b->itemLabel)
            ?: strcmp($a->unitId, $b->unitId);
    }
}

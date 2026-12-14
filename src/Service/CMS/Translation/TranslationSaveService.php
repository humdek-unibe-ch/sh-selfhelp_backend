<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saves translated texts (contracts C5 and C9). One request names up to 200 texts of one target language; each text
 * gets its own result and the other texts are saved even when one is refused. The texts of one item (a page, an
 * action, a menu item, a record) are written together, in the item's own transaction, through the item's domain
 * service, so its validation, journal, cache clearing and change notice are the item's own. Nothing is written around
 * the services; a text in no language is refused (a target language is a language that exists, contract C10).
 *
 * The judgement of one text, in this order: the unit does not exist (`not_found`); the caller may not change it, or
 * the page it names as the context of the write does not show it or is not one the caller may update (`no_right`);
 * it already holds the value (`unchanged`: a repeated request is harmless); another person holds the edit
 * lock of its page (`page_locked`); the source or the target is not what the person saw (`source_changed`,
 * `target_changed`), the record has a newer version (`stale_version`); the field refuses the value (`invalid_value`);
 * the action has queued jobs and the request did not say what to do with them (`queued_jobs_choice_required`).
 *
 * The import of a file (a later part) calls {@see self::save()} with the lines it accepted, so the file and the screen
 * write by the same code.
 */
final class TranslationSaveService
{
    public const MAX_ENTRIES = 200;

    public function __construct(
        private readonly TranslationAccess $access,
        private readonly TranslationAdapters $adapters,
        private readonly TranslationReader $reader,
        private readonly TranslationResolver $resolver,
    ) {
    }

    /**
     * @param list<array{unit_id: string, value: string, source_hash: string, seen_target_hash: string, expected_version: int|null, context_page_id?: int|null}> $entries
     * @return array{saved: int, unchanged: int, refused: int, results: list<array{unit_id: string, status: string, reason?: string}>, actions_with_queued_jobs: list<array{action_id: int, name: string, queued: int}>}
     * @throws ServiceException 400 `invalid_language`, 400 for a malformed request
     */
    public function save(int $languageId, ?string $queuedJobs, array $entries): array
    {
        $this->reader->assertTargetLanguage($languageId);
        if ($entries === [] || count($entries) > self::MAX_ENTRIES) {
            throw ServiceException::withText('invalid_entry_count', 'A save names between 1 and ' . self::MAX_ENTRIES . ' texts.', Response::HTTP_BAD_REQUEST);
        }
        if ($queuedJobs !== null && !in_array($queuedJobs, TranslationRefusal::QUEUED_CHOICES, true)) {
            throw ServiceException::withText('invalid_queued_jobs', 'queued_jobs must be one of: ' . implode(', ', TranslationRefusal::QUEUED_CHOICES), Response::HTTP_BAD_REQUEST);
        }

        $caller = $this->access->caller();
        $sourceLanguageId = $this->resolver->effectiveDefaultLanguageId();

        // Parse the unit ids and read, per kind and in one call, the units the request names.
        /** @var array<int, ParsedUnitId|null> $parsed */
        $parsed = [];
        /** @var array<string, array<int, true>> $itemIdsByKind */
        $itemIdsByKind = [];
        foreach ($entries as $index => $entry) {
            $unit = TranslationUnitId::parse($entry['unit_id']);
            $parsed[$index] = $unit;
            if ($unit !== null) {
                $itemIdsByKind[$unit->kind][$unit->itemId] = true;
            }
        }
        /** @var array<string, TranslationUnitRow> $rows */
        $rows = [];
        foreach ($itemIdsByKind as $kind => $itemIds) {
            $adapter = $this->adapters->for($kind);
            if ($adapter === null) {
                continue;
            }
            foreach ($adapter->units($caller, array_keys($itemIds)) as $row) {
                $rows[$row->unitId] = $row;
            }
        }

        // Judge every text. A text that passes is a candidate for its item's write.
        /** @var array<int, array{status: string, reason: string|null}> $outcome */
        $outcome = [];
        /** @var array<string, list<TranslationWrite>> $candidates item key => writes */
        $candidates = [];
        /** @var array<string, true> $seen */
        $seen = [];
        foreach ($entries as $index => $entry) {
            $unit = $parsed[$index];
            $row = $rows[$entry['unit_id']] ?? null;
            if ($unit === null || $row === null || isset($seen[$entry['unit_id']])) {
                // An id twice in one request is a second claim on the same text: only the first counts.
                $outcome[$index] = $unit !== null && $row !== null
                    ? ['status' => TranslationRefusal::REFUSED, 'reason' => TranslationRefusal::INVALID_VALUE]
                    : ['status' => TranslationRefusal::REFUSED, 'reason' => TranslationRefusal::NOT_FOUND];
                continue;
            }
            $seen[$entry['unit_id']] = true;
            if (!TranslationReader::isTarget($unit->kind, $languageId, $sourceLanguageId)) {
                // The default language of this kind is written in its own editor, not here
                $outcome[$index] = ['status' => TranslationRefusal::REFUSED, 'reason' => TranslationRefusal::NOT_FOUND];
                continue;
            }
            if (!$row->canRead || !$row->canUpdate) {
                $outcome[$index] = ['status' => TranslationRefusal::REFUSED, 'reason' => TranslationRefusal::NO_RIGHT];
                continue;
            }

            // A text with a context (a section text) is written through a page that shows it and that the caller may update
            $contextPageId = null;
            $lockPageId = $row->pageId;
            if ($row->contextPageIds !== []) {
                $contextPageId = $entry['context_page_id'] ?? TranslationReader::writePageOf($row);
                if ($contextPageId === null || !in_array($contextPageId, $row->contextPageIds, true)) {
                    $outcome[$index] = ['status' => TranslationRefusal::REFUSED, 'reason' => TranslationRefusal::NO_RIGHT];
                    continue;
                }
                $lockPageId = $contextPageId;
            }

            $write = new TranslationWrite($unit, $entry['value'], $entry['source_hash'], $entry['seen_target_hash'], $entry['expected_version'], $row, $contextPageId);
            $verdict = TranslationJudge::verdict($row, $write, $sourceLanguageId, $languageId);
            if ($verdict === TranslationJudge::UNCHANGED) {
                $outcome[$index] = ['status' => TranslationRefusal::UNCHANGED, 'reason' => null];
                continue;
            }
            if ($lockPageId !== null && !$this->reader->pageIsFree($lockPageId)) {
                $outcome[$index] = ['status' => TranslationRefusal::REFUSED, 'reason' => TranslationRefusal::PAGE_LOCKED];
                continue;
            }
            if ($verdict !== null) {
                $outcome[$index] = ['status' => TranslationRefusal::REFUSED, 'reason' => $verdict];
                continue;
            }
            $adapter = $this->adapters->for($row->kind);
            if ($adapter === null || !$adapter->isValidValue($row, $entry['value'])) {
                $outcome[$index] = ['status' => TranslationRefusal::REFUSED, 'reason' => TranslationRefusal::INVALID_VALUE];
                continue;
            }
            $candidates[$unit->itemKey()][] = $write;
            $outcome[$index] = ['status' => TranslationRefusal::SAVED, 'reason' => null];
        }

        // An action with queued jobs is saved only with the answer of the person.
        /** @var array<int, array{action_id: int, name: string, queued: int}> $withQueued */
        $withQueued = [];
        /** @var array<string, string|null> $verdicts unit id => null (written), `unchanged`, or the reason */
        $verdicts = [];
        foreach ($candidates as $itemKey => $writes) {
            $first = $writes[0];
            $adapter = $this->adapters->for($first->unit->kind);
            if ($adapter === null) {
                continue;
            }
            if ($first->unit->kind === TranslationKind::ACTION && $queuedJobs === null) {
                $queued = $this->adapters->actions()->queuedCount($first->unit->itemId);
                if ($queued > 0) {
                    $withQueued[$first->unit->itemId] = ['action_id' => $first->unit->itemId, 'name' => $first->row->itemLabel, 'queued' => $queued];
                    foreach ($writes as $write) {
                        $verdicts[$write->unit->unitId] = TranslationRefusal::QUEUED_JOBS_CHOICE_REQUIRED;
                    }
                    unset($candidates[$itemKey]);
                    continue;
                }
            }

            try {
                $written = $adapter->write($caller, $languageId, $writes, $first->unit->kind === TranslationKind::ACTION ? $queuedJobs : null);
            } catch (ServiceException $e) {
                $reason = match ($e->getCode()) {
                    Response::HTTP_FORBIDDEN => TranslationRefusal::NO_RIGHT,
                    Response::HTTP_NOT_FOUND => TranslationRefusal::NOT_FOUND,
                    Response::HTTP_CONFLICT => TranslationRefusal::STALE_VERSION,
                    Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                    default => null,
                };
                if ($reason === null) {
                    throw $e;
                }
                $written = [];
                foreach ($writes as $write) {
                    $written[$write->unit->unitId] = $reason;
                }
            }
            foreach ($written as $unitId => $result) {
                $verdicts[$unitId] = $result;
                if ($result === TranslationRefusal::QUEUED_JOBS_CHOICE_REQUIRED && $first->unit->kind === TranslationKind::ACTION) {
                    $withQueued[$first->unit->itemId] = [
                        'action_id' => $first->unit->itemId,
                        'name' => $first->row->itemLabel,
                        'queued' => $this->adapters->actions()->queuedCount($first->unit->itemId),
                    ];
                }
            }
        }

        // The results, in the order of the request.
        $results = [];
        $saved = 0;
        $unchanged = 0;
        $refused = 0;
        foreach ($entries as $index => $entry) {
            $status = $outcome[$index]['status'];
            $reason = $outcome[$index]['reason'];
            if ($status === TranslationRefusal::SAVED && array_key_exists($entry['unit_id'], $verdicts)) {
                $verdict = $verdicts[$entry['unit_id']];
                if ($verdict === TranslationRefusal::UNCHANGED) {
                    $status = TranslationRefusal::UNCHANGED;
                } elseif ($verdict !== null) {
                    $status = TranslationRefusal::REFUSED;
                    $reason = $verdict;
                }
            }
            $result = ['unit_id' => $entry['unit_id'], 'status' => $status];
            if ($status === TranslationRefusal::REFUSED && $reason !== null) {
                $result['reason'] = $reason;
            }
            $results[] = $result;
            match ($status) {
                TranslationRefusal::SAVED => ++$saved,
                TranslationRefusal::UNCHANGED => ++$unchanged,
                default => ++$refused,
            };
        }
        ksort($withQueued);

        return [
            'saved' => $saved,
            'unchanged' => $unchanged,
            'refused' => $refused,
            'results' => $results,
            'actions_with_queued_jobs' => array_values($withQueued),
        ];
    }
}

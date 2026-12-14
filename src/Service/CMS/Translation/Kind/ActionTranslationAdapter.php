<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Exception\ServiceException;
use App\Repository\LookupCodeSql;
use App\Service\Action\ActionBlinding;
use App\Service\Action\ActionKeyService;
use App\Service\Action\ActionQueuedJobService;
use App\Service\Action\ActionTemplateContextBuilder;
use App\Service\CMS\Admin\AdminActionService;
use App\Service\CMS\Translation\Rows;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\CMS\Translation\TranslationWrite;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The texts of actions (contract C2): the subject and the body of the notifications of the jobs and reminders, kept
 * in the text store (owner `action`) under the text keys the action's config refers to. A text row no config key points at is
 * not a unit (nothing sends it).
 *
 * Reads: the actions the caller may read and their translation rows, two queries. Writes (contract C9): all the
 * units of one action go through {@see AdminActionService::updateAction()} as one save, so the action gets one new
 * version, and the save's own checks apply (read on its table, update on the groups it changes). An action with
 * queued jobs is saved with the answer of the person (`apply_text`, `keep`, `cancel`) like in the action editor;
 * without an answer the service asks and nothing is written.
 */
final class ActionTranslationAdapter implements TranslationKindAdapter
{
    private const KEY_PATTERN = '/^block_([^.\s]+)\.job_([^.\s]+)\.(?:reminders\.([^.\s]+)\.)?notification\.(subject|body)$/D';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AdminActionService $actionService,
        private readonly ActionQueuedJobService $queuedJobs,
        private readonly ActionTemplateContextBuilder $templates,
        private readonly ActionBlinding $blinding,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::ACTION;
    }

    public function readPermissions(): array
    {
        return ['admin.action.read'];
    }

    public function updatePermissions(): array
    {
        return ['admin.action.update'];
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        $connection = $this->entityManager->getConnection();
        if ($itemIds === null) {
            if (!$caller->readsKind(TranslationKind::ACTION)) {
                return [];
            }
            $readable = $caller->idsWithBit(LookupService::RESOURCE_TYPES_ACTION, DataAccessSecurityService::PERMISSION_READ);
            if ($readable === []) {
                return [];
            }
            $sql = 'SELECT id, name, config, id_data_tables FROM actions WHERE deleted_at IS NULL' . ($readable === null ? '' : ' AND id IN (:ids)') . ' ORDER BY id';
            $params = $readable === null ? [] : ['ids' => $readable];
            $types = $readable === null ? [] : ['ids' => ArrayParameterType::INTEGER];
        } else {
            if ($itemIds === []) {
                return [];
            }
            $sql = 'SELECT id, name, config, id_data_tables FROM actions WHERE deleted_at IS NULL AND id IN (:ids) ORDER BY id';
            $params = ['ids' => $itemIds];
            $types = ['ids' => ArrayParameterType::INTEGER];
        }

        /** @var array<int, array{name: string, keys: list<string>, table_id: int|null}> $actions */
        $actions = [];
        foreach ($connection->fetchAllAssociative($sql, $params, $types) as $row) {
            $config = json_decode(Rows::string($row['config'] ?? ''), true);
            $tableId = $row['id_data_tables'] ?? null;
            $actions[Rows::int($row['id'] ?? 0)] = [
                'name' => Rows::string($row['name'] ?? ''),
                'keys' => is_array($config) ? $this->textKeysIn($config) : [],
                'table_id' => $tableId === null || $tableId === '' ? null : Rows::int($tableId),
            ];
        }
        if ($this->blinding->applies()) {
            // The texts of a randomized action are the texts of its arms (rule 5.6b): not for a caller who may not see arms.
            $actions = array_diff_key($actions, $this->blinding->randomizedAmong(array_keys($actions)));
        }
        if ($actions === []) {
            return [];
        }

        $rows = $connection->fetchAllAssociative(
            'SELECT owner_id AS action_id, text_key AS translation_key, id_languages AS language_id, content
             FROM texts
             WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'action'") . ' AND owner_id IN (:ids)
             ORDER BY owner_id, text_key, id_languages',
            ['ids' => array_keys($actions)],
            ['ids' => ArrayParameterType::INTEGER],
        );

        /** @var array<string, array{action: int, key: string, values: array<int, string>}> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $actionId = Rows::int($row['action_id'] ?? 0);
            $key = Rows::string($row['translation_key'] ?? '');
            if (!in_array($key, $actions[$actionId]['keys'] ?? [], true)) {
                continue;
            }
            $id = $actionId . '|' . $key;
            $grouped[$id] ??= ['action' => $actionId, 'key' => $key, 'values' => []];
            $grouped[$id]['values'][Rows::int($row['language_id'] ?? 0)] = Rows::string($row['content'] ?? '');
        }

        $mayRead = $caller->readsKind(TranslationKind::ACTION);
        $mayUpdate = $caller->updatesKind(TranslationKind::ACTION);
        $units = [];
        foreach ($grouped as $group) {
            $actionId = $group['action'];
            $isBody = str_ends_with($group['key'], '.body');
            // K1a: action subject (TextInputWithMentions) and body (RichTextField) both store HTML.
            $units[] = new TranslationUnitRow(
                TranslationUnitId::action($actionId, $group['key']),
                TranslationKind::ACTION,
                $actionId,
                $actions[$actionId]['name'],
                $actions[$actionId]['name'] . ' › ' . self::contextOf($group['key']),
                TranslationUnitRow::FORMAT_HTML,
                $group['values'],
                $mayRead && $caller->mayRead(LookupService::RESOURCE_TYPES_ACTION, $actionId),
                $mayUpdate && $caller->mayUpdate(LookupService::RESOURCE_TYPES_ACTION, $actionId),
                null,
                null,
                $isBody ? 'textarea' : 'text',
                null,
                ['context' => 'action', 'id' => $actions[$actionId]['table_id']],
            );
        }

        return array_values(array_filter($units, static fn (TranslationUnitRow $unit): bool => $unit->exists()));
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && !$this->templates->hasLegacyPlaceholders($value);
    }

    /**
     * The number of jobs of the action that wait to run.
     */
    public function queuedCount(int $actionId): int
    {
        return count($this->queuedJobs->queuedJobs($actionId));
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        if ($writes === []) {
            return [];
        }
        $actionId = $writes[0]->unit->itemId;
        $translations = [];
        foreach ($writes as $write) {
            $translations[] = ['translation_key' => $write->unit->name, 'id_languages' => $languageId, 'content' => $write->value];
        }
        $payload = ['translations' => $translations];
        if ($queuedJobs !== null) {
            $payload['queued_jobs'] = $queuedJobs;
        }

        $reason = null;
        try {
            $this->actionService->updateAction($actionId, $payload);
        } catch (ServiceException $e) {
            $reason = match (true) {
                $e->getCode() === Response::HTTP_FORBIDDEN => TranslationRefusal::NO_RIGHT,
                $e->getCode() === Response::HTTP_NOT_FOUND => TranslationRefusal::NOT_FOUND,
                $e->getCode() === Response::HTTP_CONFLICT && $e->getMessage() === 'queued_jobs_decision_required' => TranslationRefusal::QUEUED_JOBS_CHOICE_REQUIRED,
                $e->getCode() === Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                default => null,
            };
            if ($reason === null) {
                throw $e;
            }
        }

        $results = [];
        foreach ($writes as $write) {
            $results[$write->unit->unitId] = $reason;
        }

        return $results;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return list<string>
     */
    private function textKeysIn(array $config): array
    {
        $assoc = [];
        foreach ($config as $key => $value) {
            $assoc[(string) $key] = $value;
        }

        return ActionKeyService::textKeysIn($assoc);
    }

    /**
     * The place of a text in the action, as the editor names it.
     */
    private static function contextOf(string $key): string
    {
        if (preg_match(self::KEY_PATTERN, $key, $match) !== 1) {
            return $key;
        }
        $place = 'block ' . $match[1] . ' › job ' . $match[2];
        if ($match[3] !== '') {
            $place .= ' › reminder ' . $match[3];
        }

        return $place . ' › ' . ucfirst($match[4]);
    }
}

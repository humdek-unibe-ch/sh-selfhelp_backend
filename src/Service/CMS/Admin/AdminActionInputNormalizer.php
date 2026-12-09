<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Action;
use App\Entity\DataTable;
use App\Entity\Lookup;
use App\Repository\LookupRepository;
use App\Service\Action\ActionAccessService;
use App\Service\Action\ActionKeyService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Revision\Kind\ActionRevisionAdapter;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What a save of an action sends, read and checked before anything is written: the trigger and the settings that go
 * with it (C5), the table of a record trigger, the config as JSON text with the stable keys of C17, and a choice such as
 * what to do with the queued jobs.
 *
 * Every condition must be the text the condition builder saves, files an action mails out must be assets the caller may
 * view (F75), plugin jobs must be valid (C12) and a task job needs update on its groups (rule 4.6d). It writes nothing.
 */
class AdminActionInputNormalizer extends BaseService
{
    /** The triggers that listen to a table. */
    private const RECORD_TRIGGERS = [
        LookupService::ACTION_TRIGGER_TYPES_STARTED,
        LookupService::ACTION_TRIGGER_TYPES_UPDATED,
        LookupService::ACTION_TRIGGER_TYPES_FINISHED,
        LookupService::ACTION_TRIGGER_TYPES_DELETED,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LookupRepository $lookupRepository,
        private readonly ActionAttachmentValidator $attachmentValidator,
        private readonly ActionPluginJobValidator $pluginJobValidator,
        private readonly ActionConditionValidator $conditionValidator,
        private readonly ActionAccessService $access,
        private readonly ActionKeyService $keys,
    ) {
    }

    /**
     * The config as JSON text with the stable keys of C17 assigned, and the renames the texts have to follow. Every
     * condition must be the text the condition builder saves, files an action mails out must be assets the caller may
     * view (F75), plugin jobs must be valid (C12) and a task job needs update on its groups (rule 4.6d).
     *
     * @return array{json: string|null, renames: array<string, list<string>>, kept: list<string>} `kept`: the text keys the
     *         normalized config still refers to (an old key that a copy left behind is one of them)
     */
    public function normalizedConfig(mixed $config): array
    {
        $decoded = ActionRevisionAdapter::decodeStored($config);
        if ($decoded === null) {
            return ['json' => null, 'renames' => [], 'kept' => []];
        }
        $assoc = $this->asAssocArray($decoded);

        $this->conditionValidator->assertShape($assoc);
        $this->attachmentValidator->assertAllowed($assoc);
        $this->pluginJobValidator->assertValid($assoc);
        $this->access->assertCanUpdateTaskGroups($assoc);

        $normalized = $this->keys->normalize($assoc);
        $json = json_encode($normalized['config'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'json' => $json === false ? null : $json,
            'renames' => $normalized['renames'],
            'kept' => ActionKeyService::textKeysIn($normalized['config']),
        ];
    }

    public function triggerLookup(mixed $id): Lookup
    {
        $lookup = $this->lookupRepository->find($id);
        if (!$lookup instanceof Lookup || $lookup->getTypeCode() !== LookupService::ACTION_TRIGGER_TYPES) {
            $this->throwBadRequest('Invalid action trigger type');
        }

        return $lookup;
    }

    /**
     * The table of an action: required for the record triggers, none for the others.
     *
     * @param array<string, mixed> $data
     */
    public function tableFor(string $triggerCode, array $data, ?Action $current): ?DataTable
    {
        if (!in_array($triggerCode, self::RECORD_TRIGGERS, true)) {
            return null;
        }

        $tableId = array_key_exists('id_data_tables', $data) ? $data['id_data_tables'] : $current?->getDataTable()?->getId();
        if ($tableId === null || $tableId === '') {
            $this->throwBadRequest('Field "id_data_tables" is required');
        }
        $table = $this->entityManager->find(DataTable::class, $this->asInt($tableId));
        if (!$table instanceof DataTable || $table->isDeleted()) {
            $this->throwBadRequest('Invalid data table');
        }

        return $table;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function configInput(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $this->asAssocArray($value) : null;
    }

    /**
     * The settings of a non-record trigger (contract C5), checked against the trigger. A record trigger has none.
     *
     * @param array<string, mixed>|null $config
     * @return array<string, mixed>|null
     */
    public function triggerConfigFor(string $triggerCode, ?array $config): ?array
    {
        if (in_array($triggerCode, self::RECORD_TRIGGERS, true)) {
            return null;
        }
        $config ??= [];
        $groupIds = [];
        foreach ($this->asArray($config['group_ids'] ?? []) as $groupId) {
            if (is_numeric($groupId) && (int) $groupId > 0) {
                $groupIds[] = (int) $groupId;
            }
        }
        $groupIds = array_values(array_unique($groupIds));
        if ($groupIds !== []) {
            $found = $this->connection()->fetchFirstColumn('SELECT id FROM `groups` WHERE id IN (:ids)', ['ids' => $groupIds], ['ids' => ArrayParameterType::INTEGER]);
            if (count($found) !== count($groupIds)) {
                $this->throwBadRequest('Unknown group id in trigger_config.group_ids');
            }
        }

        switch ($triggerCode) {
            case LookupService::ACTION_TRIGGER_TYPES_GROUP_JOINED:
            case LookupService::ACTION_TRIGGER_TYPES_GROUP_LEFT:
                if ($groupIds === []) {
                    $this->throwBadRequest('trigger_config.group_ids needs at least one group');
                }

                return ['group_ids' => $groupIds];

            case LookupService::ACTION_TRIGGER_TYPES_USER_REGISTERED:
                return $groupIds === [] ? [] : ['group_ids' => $groupIds];

            case LookupService::ACTION_TRIGGER_TYPES_USER_INACTIVE:
                $days = $config['inactive_days'] ?? null;
                if (!is_numeric($days) || (int) $days < 1) {
                    $this->throwBadRequest('trigger_config.inactive_days must be a whole number of days, 1 or more');
                }

                return ['inactive_days' => (int) $days] + ($groupIds === [] ? [] : ['group_ids' => $groupIds]);

            case LookupService::ACTION_TRIGGER_TYPES_TIME:
                $time = $this->asAssocArray($config['time'] ?? []);
                $at = $time['at'] ?? null;
                if (!is_string($at) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $at) !== 1) {
                    $this->throwBadRequest('trigger_config.time.at must be a time of day as HH:MM');
                }
                if ($groupIds === []) {
                    $this->throwBadRequest('trigger_config.group_ids needs at least one group');
                }
                $normalized = ['at' => $at];
                $days = [];
                foreach ($this->asArray($time['days_of_week'] ?? []) as $day) {
                    if (is_string($day) && in_array(strtolower($day), ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], true)) {
                        $days[] = strtolower($day);
                    }
                }
                if ($days !== []) {
                    $normalized['days_of_week'] = array_values(array_unique($days));
                }

                return ['time' => $normalized, 'group_ids' => $groupIds];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $allowed
     */
    public function optionalChoice(array $data, string $field, array $allowed): ?string
    {
        $value = $data[$field] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $this->throwBadRequest(sprintf('%s must be one of: %s', $field, implode(', ', $allowed)));
        }

        return $value;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}

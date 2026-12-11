<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Plugin\Resource\PluginResourceServiceInterface;
use App\Plugin\Resource\RegisteredResourceTypes;
use App\Plugin\Text\PluginTextServiceInterface;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Text\TextStore;

/**
 * The texts of the items of plugin resource types (owner `res:<type>`, written by the plugin through
 * {@see PluginTextServiceInterface}): one unit per item and key, `text:res:<type>:<id>:<key>`, for every type an enabled
 * plugin registers. The kind opens with the text rights (`admin.text.read` to list and export, `admin.text.update` to
 * edit and import; user decision 2026-12-10), and each item also needs the plugin's item right
 * ({@see PluginResourceServiceInterface::rightsFor()}: view to list, update to edit). Values are plain text. Live: a
 * write sends the item's change notice.
 */
final class ResourceTranslationAdapter implements TranslationKindAdapter
{
    public function __construct(
        private readonly TextStore $texts,
        private readonly RegisteredResourceTypes $types,
        private readonly PluginResourceServiceInterface $resources,
        private readonly PluginTextServiceInterface $pluginTexts,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::RESOURCE;
    }

    public function readPermissions(): array
    {
        return ['admin.text.read'];
    }

    public function updatePermissions(): array
    {
        return ['admin.text.update'];
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        if (!$caller->readsKind(TranslationKind::RESOURCE)) {
            return [];
        }
        $mayUpdate = $caller->updatesKind(TranslationKind::RESOURCE);
        $units = [];
        foreach ($this->types->all() as $type) {
            $owner = TextStore::OWNER_RESOURCE_PREFIX . $type['code'];
            $ids = $itemIds ?? $this->texts->ownerIdsOf($owner);
            if ($ids === []) {
                continue;
            }
            $rights = $this->resources->rightsFor($type['code'], $ids, $caller->userId);
            foreach ($this->texts->all($owner, $ids) as $itemId => $byKey) {
                $right = $rights[$itemId] ?? ['can_view' => false, 'can_update' => false, 'can_delete' => false];
                if ($itemIds === null && !$right['can_view']) {
                    continue;
                }
                $label = $type['label'] . ' #' . $itemId;
                foreach ($byKey as $key => $values) {
                    $unit = new TranslationUnitRow(
                        TranslationUnitId::resource($type['code'], $itemId, $key),
                        TranslationKind::RESOURCE,
                        $itemId,
                        $label,
                        $label . ' › ' . $key,
                        TranslationUnitRow::FORMAT_TEXT,
                        $values,
                        $right['can_view'],
                        $mayUpdate && $right['can_update'],
                        null,
                        null,
                        'text',
                        $key,
                    );
                    if ($unit->exists()) {
                        $units[] = $unit;
                    }
                }
            }
        }

        return $units;
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && strlen($value) <= 65535;
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        $results = [];
        foreach ($writes as $write) {
            $this->pluginTexts->write($write->unit->resourceType, $write->unit->itemId, $write->unit->name, $languageId, $write->value);
            $results[$write->unit->unitId] = null;
        }

        return $results;
    }
}

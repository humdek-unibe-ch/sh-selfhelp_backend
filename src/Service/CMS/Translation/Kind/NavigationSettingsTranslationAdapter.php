<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Exception\ServiceException;
use App\Navigation\NavigationSettingsTexts;
use App\Service\CMS\Admin\AdminNavigationService;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Text\TextStore;
use Symfony\Component\HttpFoundation\Response;

/**
 * The logo alt of the navigation settings (owner `navigation_settings`, id 0): one unit,
 * `text:navigation_settings:0:logo_alt`, when it has a text. Read with `admin.navigation.read`, written with
 * `admin.navigation.update` through {@see AdminNavigationService::writeLogoAlt()} (journal kind `navigation_settings`,
 * door `translation`, navigation caches and notice its own). Live.
 */
final class NavigationSettingsTranslationAdapter implements TranslationKindAdapter
{
    public function __construct(
        private readonly TextStore $texts,
        private readonly AdminNavigationService $navigation,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::NAVIGATION_SETTINGS;
    }

    public function readPermissions(): array
    {
        return ['admin.navigation.read'];
    }

    public function updatePermissions(): array
    {
        return ['admin.navigation.update'];
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        if (!$caller->readsKind(TranslationKind::NAVIGATION_SETTINGS) || ($itemIds !== null && !in_array(NavigationSettingsTexts::OWNER_ID, $itemIds, true))) {
            return [];
        }
        $values = $this->texts->all(TextStore::OWNER_NAVIGATION_SETTINGS, [NavigationSettingsTexts::OWNER_ID], null, [NavigationSettingsTexts::LOGO_ALT])[NavigationSettingsTexts::OWNER_ID][NavigationSettingsTexts::LOGO_ALT] ?? [];
        $unit = new TranslationUnitRow(
            TranslationUnitId::text(TranslationKind::NAVIGATION_SETTINGS, NavigationSettingsTexts::OWNER_ID, NavigationSettingsTexts::LOGO_ALT),
            TranslationKind::NAVIGATION_SETTINGS,
            NavigationSettingsTexts::OWNER_ID,
            'Navigation settings',
            'Navigation settings › Logo alt text',
            TranslationUnitRow::FORMAT_TEXT,
            $values,
            true,
            $caller->updatesKind(TranslationKind::NAVIGATION_SETTINGS),
        );

        return $unit->exists() ? [$unit] : [];
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 255;
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        $results = [];
        foreach ($writes as $write) {
            try {
                $this->navigation->writeLogoAlt($languageId, $write->value);
                $results[$write->unit->unitId] = null;
            } catch (ServiceException $e) {
                $results[$write->unit->unitId] = match ($e->getCode()) {
                    Response::HTTP_FORBIDDEN => TranslationRefusal::NO_RIGHT,
                    Response::HTTP_NOT_FOUND => TranslationRefusal::NOT_FOUND,
                    Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                    default => throw $e,
                };
            }
        }

        return $results;
    }
}

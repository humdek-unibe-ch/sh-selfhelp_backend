<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Service\CMS\Translation\Kind\ActionTranslationAdapter;
use App\Service\CMS\Translation\Kind\AssetTranslationAdapter;
use App\Service\CMS\Translation\Kind\GlobalTranslationAdapter;
use App\Service\CMS\Translation\Kind\NavigationSettingsTranslationAdapter;
use App\Service\CMS\Translation\Kind\NavigationTranslationAdapter;
use App\Service\CMS\Translation\Kind\PageTranslationAdapter;
use App\Service\CMS\Translation\Kind\RecordTranslationAdapter;
use App\Service\CMS\Translation\Kind\ResourceTranslationAdapter;
use App\Service\CMS\Translation\Kind\SectionTranslationAdapter;
use App\Service\CMS\Translation\Kind\SystemTranslationAdapter;
use App\Service\CMS\Translation\Kind\TranslationKindAdapter;

/**
 * The adapters of the kinds of {@see TranslationKind::ALL} (contract C2), by kind. The reader, the save, the list of pages to publish and the
 * export and import of files all take their units from here: one list, so a new kind is added in one place.
 */
final class TranslationAdapters
{
    /** @var array<string, TranslationKindAdapter> */
    private readonly array $byKind;

    public function __construct(
        private readonly ActionTranslationAdapter $actions,
        NavigationTranslationAdapter $navigation,
        private readonly PageTranslationAdapter $pages,
        RecordTranslationAdapter $records,
        SectionTranslationAdapter $sections,
        AssetTranslationAdapter $assets,
        GlobalTranslationAdapter $globals,
        NavigationSettingsTranslationAdapter $navigationSettings,
        SystemTranslationAdapter $system,
        ResourceTranslationAdapter $resources,
    ) {
        $this->byKind = [
            TranslationKind::ACTION => $actions,
            TranslationKind::ASSET => $assets,
            TranslationKind::GLOBAL => $globals,
            TranslationKind::NAVIGATION_ITEM => $navigation,
            TranslationKind::NAVIGATION_SETTINGS => $navigationSettings,
            TranslationKind::PAGE => $pages,
            TranslationKind::RECORD => $records,
            TranslationKind::RESOURCE => $resources,
            TranslationKind::SECTION => $sections,
            TranslationKind::SYSTEM => $system,
        ];
    }

    /**
     * @return array<string, TranslationKindAdapter> kind => adapter, in the order of {@see TranslationKind::ALL}
     */
    public function all(): array
    {
        return $this->byKind;
    }

    public function for(string $kind): ?TranslationKindAdapter
    {
        return $this->byKind[$kind] ?? null;
    }

    public function actions(): ActionTranslationAdapter
    {
        return $this->actions;
    }

    public function pages(): PageTranslationAdapter
    {
        return $this->pages;
    }
}

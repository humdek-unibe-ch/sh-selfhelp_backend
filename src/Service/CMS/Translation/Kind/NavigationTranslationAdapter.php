<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Exception\ServiceException;
use App\Service\CMS\Admin\AdminNavigationService;
use App\Service\CMS\Translation\Rows;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\CMS\Translation\TranslationWrite;
use App\Service\Core\LookupService;
use App\Service\Sync\ChangeNoticeService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The texts of menu items (contract C2): `label`, `description` and `aria_label` per language. The label of a page
 * item is never a unit: the title of its page drives it; its description and accessible label are.
 *
 * Reads: one query for every item with its translation rows. A menu has no per-item grants: the caller needs
 * `admin.navigation.read` to see the units and `admin.navigation.update` to change them (contract C8).
 *
 * Writes (contract C9): through {@see AdminNavigationService::writeMenuItemTexts()}, the menu item write service, which
 * appends a `navigation_item` revision with the door `translation`, clears the navigation caches and logs the change.
 */
final class NavigationTranslationAdapter implements TranslationKindAdapter
{
    private const MAX_LENGTH = ['label' => 255, 'description' => 500, 'aria_label' => 255];

    private const TEXT_LABELS = ['label' => 'Label', 'description' => 'Description', 'aria_label' => 'Accessible label'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslationResolver $resolver,
        private readonly AdminNavigationService $navigationService,
        private readonly ChangeNoticeService $notices,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::NAVIGATION_ITEM;
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        $mayRead = $caller->holds('admin.navigation.read');
        if ($itemIds === null && !$mayRead) {
            return [];
        }
        if ($itemIds !== null && $itemIds === []) {
            return [];
        }
        $mayUpdate = $caller->holds('admin.navigation.update');

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT i.id AS item_id, i.label AS stored_label, itype.lookup_code AS item_type, mk.lookup_code AS menu_key,
                    p.keyword AS page_keyword, t.id_languages AS language_id,
                    t.label AS t_label, t.description AS t_description, t.aria_label AS t_aria_label
             FROM navigation_menu_items i
             INNER JOIN navigation_menus m ON m.id = i.id_navigation_menus
             INNER JOIN lookups mk ON mk.id = m.id_navigation_menu_key
             INNER JOIN lookups itype ON itype.id = i.id_item_type
             LEFT JOIN pages p ON p.id = i.id_pages
             INNER JOIN navigation_menu_item_translations t ON t.id_navigation_menu_items = i.id AND t.id_languages > 1
             WHERE (i.id_pages IS NULL OR p.deleted_at IS NULL)' . ($itemIds === null ? '' : ' AND i.id IN (:ids)') . '
             ORDER BY i.id, t.id_languages',
            $itemIds === null ? [] : ['ids' => $itemIds],
            $itemIds === null ? [] : ['ids' => ArrayParameterType::INTEGER],
        );

        /** @var array<int, array{stored: string|null, type: string, menu: string, page: string|null, texts: array<string, array<int, string>>}> $items */
        $items = [];
        foreach ($rows as $row) {
            $itemId = Rows::int($row['item_id'] ?? 0);
            $items[$itemId] ??= [
                'stored' => Rows::stringOrNull($row['stored_label'] ?? null),
                'type' => Rows::string($row['item_type'] ?? ''),
                'menu' => Rows::string($row['menu_key'] ?? ''),
                'page' => Rows::stringOrNull($row['page_keyword'] ?? null),
                'texts' => ['label' => [], 'description' => [], 'aria_label' => []],
            ];
            $languageId = Rows::int($row['language_id'] ?? 0);
            foreach (['label' => 't_label', 'description' => 't_description', 'aria_label' => 't_aria_label'] as $text => $column) {
                $value = Rows::stringOrNull($row[$column] ?? null);
                if ($value !== null) {
                    $items[$itemId]['texts'][$text][$languageId] = $value;
                }
            }
        }

        $defaultLanguageId = $this->resolver->effectiveDefaultLanguageId();
        $units = [];
        foreach ($items as $itemId => $item) {
            $isPageItem = $item['type'] === LookupService::NAVIGATION_ITEM_TYPE_PAGE;
            $label = $isPageItem
                ? ($item['page'] ?? '#' . $itemId)
                : (TranslationResolver::pickAlong($item['texts']['label'], [$defaultLanguageId]) ?? $item['stored'] ?? '#' . $itemId);
            foreach (TranslationUnitId::MENU_TEXTS as $text) {
                if ($text === 'label' && $isPageItem) {
                    continue;
                }
                $unit = new TranslationUnitRow(
                    TranslationUnitId::menuItem($itemId, $text),
                    TranslationKind::NAVIGATION_ITEM,
                    $itemId,
                    $label,
                    'Menu ' . $item['menu'] . ' › ' . $label . ' › ' . self::TEXT_LABELS[$text],
                    TranslationUnitRow::FORMAT_TEXT,
                    $item['texts'][$text],
                    $mayRead,
                    $mayUpdate,
                    null,
                    null,
                    'text',
                    null,
                    null,
                );
                if ($unit->exists()) {
                    $units[] = $unit;
                }
            }
        }

        return $units;
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        $text = substr($row->unitId, (int) strrpos($row->unitId, ':') + 1);

        return mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= (self::MAX_LENGTH[$text] ?? 255);
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        if ($writes === []) {
            return [];
        }
        $texts = [];
        foreach ($writes as $write) {
            $texts[$write->unit->name] = $write->value;
        }

        $reason = null;
        try {
            $this->navigationService->writeMenuItemTexts($writes[0]->unit->itemId, $languageId, $texts);
        } catch (ServiceException $e) {
            $reason = match ($e->getCode()) {
                Response::HTTP_FORBIDDEN => TranslationRefusal::NO_RIGHT,
                Response::HTTP_NOT_FOUND => TranslationRefusal::NOT_FOUND,
                Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                default => null,
            };
            if ($reason === null) {
                throw $e;
            }
        }
        if ($reason === null) {
            // The menu changed for everybody; the notice goes out once the write is committed.
            $this->notices->navigationChanged();
        }

        $results = [];
        foreach ($writes as $write) {
            $results[$write->unit->unitId] = $reason;
        }

        return $results;
    }
}

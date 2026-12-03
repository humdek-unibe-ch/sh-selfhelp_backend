<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Field;
use App\Entity\Language;
use App\Entity\Page;
use App\Entity\PagesFieldsTranslation;
use App\Entity\Section;
use App\Service\ACL\ACLService;
use App\Service\Action\ActionKeyService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminNavigationService;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\DataGridFactory;
use App\Tests\Support\Factories\PageSectionFactory;

/**
 * Builders for the tests of the Translations screen, for a {@see QaKernelTestCase} that also uses
 * {@see InteractsWithActionPlanning} (the action kind) and has a `tearDown()` that calls
 * `forgetCmsDefaultLanguageCaches()`: one small world per kind of text, written with the texts in the source language
 * only, so every text is missing in the target language.
 *
 * The source language is the effective default language (German, id 2); the target is English (id 3). The language-
 * independent row (id 1) is never used for text: it holds properties only.
 */
trait InteractsWithTranslations
{
    use InteractsWithCmsDefaultLanguage;

    protected const SOURCE = 2;
    protected const TARGET = 3;

    private ?PageSectionFactory $translationPageFactory = null;

    /** Make German the effective default language, so the source of every unit is the German text. */
    protected function useGermanAsSource(): void
    {
        $this->writeCmsDefaultLanguage(self::SOURCE);
    }

    protected function translationPages(): PageSectionFactory
    {
        return $this->translationPageFactory ??= new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
    }

    /**
     * A page with a title and one `text` section, both with German text only.
     *
     * @return array{page: Page, section: Section, pageId: int, sectionId: int, title: string, text: string}
     */
    protected function pageWorld(string $keyword, ?string $titleDe = 'Titel', ?string $textDe = 'Hallo Welt'): array
    {
        $page = $this->translationPages()->createPage($keyword, true);
        $pageId = (int) $page->getId();
        if ($titleDe !== null) {
            $this->setPageTitle($page, self::SOURCE, $titleDe);
        }
        $section = $this->translationPages()->createSection($keyword . '_text', 'text');
        $this->translationPages()->linkSectionToPage($page, $section, 10);
        if ($textDe !== null) {
            $this->translationPages()->setSectionField($section, 'text', $textDe, self::SOURCE);
        }
        $sectionId = (int) $section->getId();

        return [
            'page' => $page,
            'section' => $section,
            'pageId' => $pageId,
            'sectionId' => $sectionId,
            'title' => TranslationUnitId::pageField($pageId, 'title'),
            'text' => TranslationUnitId::sectionField($pageId, $sectionId, 'text'),
        ];
    }

    /** A page title in one language, written straight to the table (a fixture, not a write path under test). */
    protected function setPageTitle(Page $page, int $languageId, string $content): void
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => 'title']);
        $language = $this->em->find(Language::class, $languageId);
        self::assertInstanceOf(Field::class, $field);
        self::assertInstanceOf(Language::class, $language);

        $row = $this->em->getRepository(PagesFieldsTranslation::class)->findOneBy(['page' => $page, 'field' => $field, 'language' => $language]);
        if (!$row instanceof PagesFieldsTranslation) {
            $row = new PagesFieldsTranslation();
            $row->setPage($page);
            $row->setField($field);
            $row->setLanguage($language);
        }
        $row->setContent($content);
        $this->em->persist($row);
        $this->em->flush();
        $this->translationPages()->invalidatePageScopedCaches();
    }

    /**
     * A group item of the footer menu with a German label.
     *
     * @return array{itemId: int, label: string}
     */
    protected function menuWorld(string $labelDe = 'QA Rechtliches'): array
    {
        $created = $this->service(AdminNavigationService::class)->createMenuItem(LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER, [
            'item_type' => 'group',
            'translations' => [['language_id' => self::SOURCE, 'label' => $labelDe]],
        ]);
        $item = $created['item'] ?? null;
        self::assertIsArray($item);
        $itemId = $item['id'] ?? null;
        self::assertIsInt($itemId);

        return ['itemId' => $itemId, 'label' => TranslationUnitId::menuItem($itemId, 'label')];
    }

    /**
     * A record of a table whose one input is translatable, with the German text only. The rows are written straight to
     * the tables (a fixture, not a write path under test).
     *
     * @return array{tableId: int, tableName: string, rowId: int, sectionId: int, columnKey: string, unit: string}
     */
    protected function recordWorld(string $tableName, string $textDe = 'Hallo Datensatz'): array
    {
        $section = $this->translationPages()->createSection($tableName . '_input', 'input');
        $this->translationPages()->setSectionField($section, 'translatable', '1', 1);
        $sectionId = (int) $section->getId();
        $columnKey = 'section_' . $sectionId;

        $grid = new DataGridFactory($this->em->getConnection());
        $tableId = $grid->table($tableName, [$columnKey => 'text']);
        $rowId = $grid->row($tableId, null, [$columnKey => [self::SOURCE => $textDe]]);

        return [
            'tableId' => $tableId,
            'tableName' => $tableName,
            'rowId' => $rowId,
            'sectionId' => $sectionId,
            'columnKey' => $columnKey,
            'unit' => TranslationUnitId::record($tableId, $rowId, $columnKey),
        ];
    }

    /**
     * An action with one email job whose subject and body are texts in German, made through the admin service (so it
     * has its first version and its texts).
     *
     * @return array{actionId: int, subject: string, body: string, block: string, job: string}
     */
    protected function actionWorld(string $name, string $block, string $job, string $subject = 'Betreff', string $body = 'Text'): array
    {
        $created = $this->asAdmin()->createAction([
            'name' => $name,
            'id_action_trigger_types' => $this->triggerTypeId('finished'),
            'id_data_tables' => $this->tableId(),
            'config' => $this->config([$this->block($block, [$this->keyedEmailJob($block, $job)])]),
            'translations' => $this->texts($block, $job, $subject, $body),
        ]);
        $actionId = self::coerceInt($created['id']);

        return [
            'actionId' => $actionId,
            'subject' => TranslationUnitId::action($actionId, ActionKeyService::textKey($block, $job, null, 'subject')),
            'body' => TranslationUnitId::action($actionId, ActionKeyService::textKey($block, $job, null, 'body')),
            'block' => $block,
            'job' => $job,
        ];
    }
}

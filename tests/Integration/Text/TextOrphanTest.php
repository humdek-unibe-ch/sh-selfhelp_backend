<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\DataTable;
use App\Plugin\Cache\PluginCacheInvalidator;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Lifecycle\PluginPurger;
use App\Repository\LookupCodeSql;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminPageService;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Service\Text\TextStore;
use App\Tests\Support\Factories\ActionFactory;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\Plugin\QaItemPluginFixture;
use App\Tests\Support\Plugin\QaPlatformPluginFixture;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * No text points at an owner that is gone (F645, D266). A text is a row of `texts` with an owner kind and an owner
 * id, and no foreign key can say that the owner exists; every delete that removes an owner removes its texts. This
 * test runs the deletes that remove owners (a section delete, a page delete that only marks the page, a plugin
 * purge) and then looks for a text of every kind whose owner is missing.
 */
#[Group('text-store')]
final class TextOrphanTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    /** The owner kinds whose owner is a row of a table, with that table. */
    private const OWNER_TABLES = [
        TextStore::OWNER_SECTION => 'sections',
        TextStore::OWNER_PAGE => 'pages',
        TextStore::OWNER_ACTION => 'actions',
        TextStore::OWNER_ASSET => 'assets',
        TextStore::OWNER_NAVIGATION_ITEM => 'navigation_menu_items',
    ];

    private Connection $db;
    private bool $platformPluginInstalled = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->em->getConnection();
        $this->useGermanAsSource();
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        if ($this->platformPluginInstalled) {
            QaPlatformPluginFixture::forgetCaches($this->service(CacheService::class), $this->service(PluginCacheInvalidator::class));
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testNoTextPointsAtAMissingOwnerAfterDeletesAndAPurge(): void
    {
        $texts = $this->service(TextStore::class);

        // A page P with a title and a section S with a label in two languages.
        $pages = $this->translationPages();
        $page = $pages->createPage('qa_orphan_page', true);
        $section = $pages->createSection('qa_orphan_section', 'select');
        $pages->linkSectionToPage($page, $section, 10);
        $pages->setSectionField($section, 'label', 'Wahl', self::SOURCE);
        $pages->setSectionField($section, 'label', 'Choice', self::TARGET);
        $pageId = (int) $page->getId();
        $sectionId = (int) $section->getId();
        $texts->write(TextStore::OWNER_PAGE, $pageId, 'title', self::SOURCE, 'Titel');
        self::assertSame(2, $this->textCount(TextStore::OWNER_SECTION, $sectionId), 'The section has its label in two languages.');

        // A plugin with an action A that has a text and an item of its resource type with a text.
        $plugin = QaPlatformPluginFixture::install($this->em, $this->service(PluginCatalogueSynchronizer::class), $this->service(PluginCacheInvalidator::class));
        $this->platformPluginInstalled = true;
        $data = $this->service(DataService::class);
        self::assertIsInt($data->saveData(
            'qa_orphan_plugin_table',
            ['title' => 'Plugin data', 'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            null,
            false,
        ));
        $this->db->executeStatement('UPDATE data_tables SET id_plugins = :plugin WHERE name = :name', ['plugin' => $plugin->getId(), 'name' => 'qa_orphan_plugin_table']);
        $pluginTable = $this->em->getRepository(DataTable::class)->findOneBy(['name' => 'qa_orphan_plugin_table']);
        self::assertInstanceOf(DataTable::class, $pluginTable);
        $pluginActionId = (int) (new ActionFactory($this->em))->createAction($pluginTable, LookupService::ACTION_TRIGGER_TYPES_FINISHED, [], 'qa_orphan_plugin_action')->getId();
        $texts->write(TextStore::OWNER_ACTION, $pluginActionId, 'qa_orphan_subject', self::SOURCE, 'Betreff');
        $texts->write(TextStore::OWNER_RESOURCE_PREFIX . QaItemPluginFixture::TYPE_CODE, 1, 'label', self::SOURCE, 'Item');

        // A core action C with a text.
        self::assertIsInt($data->saveData(
            'qa_orphan_core_table',
            ['title' => 'Core data', 'trigger_type' => LookupService::ACTION_TRIGGER_TYPES_FINISHED],
            LookupService::TRANSACTION_BY_BY_SYSTEM,
            null,
            false,
        ));
        $coreTable = $this->em->getRepository(DataTable::class)->findOneBy(['name' => 'qa_orphan_core_table']);
        self::assertInstanceOf(DataTable::class, $coreTable);
        $coreActionId = (int) (new ActionFactory($this->em))->createAction($coreTable, LookupService::ACTION_TRIGGER_TYPES_FINISHED, [], 'qa_orphan_core_action')->getId();
        $texts->write(TextStore::OWNER_ACTION, $coreActionId, 'qa_orphan_core_subject', self::SOURCE, 'Kern');

        $this->service(AdminSectionService::class)->deleteSection($sectionId);
        // Each delete is a request of its own: nothing of the first stays in the entity manager.
        $this->em->clear();
        $this->service(AdminPageService::class)->deletePage($pageId);
        $purger = $this->service(PluginPurger::class);
        (new \ReflectionMethod($purger, 'deletePluginTaggedRows'))->invoke($purger, $plugin->getId());
        $this->em->clear();

        foreach (self::OWNER_TABLES as $kind => $table) {
            self::assertSame(0, $this->asInt($this->db->fetchOne(
                'SELECT COUNT(*) FROM texts t WHERE t.id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId(':kind')
                . " AND NOT EXISTS (SELECT 1 FROM $table o WHERE o.id = t.owner_id)",
                ['kind' => $kind],
            )), "$kind texts point at a missing owner");
        }
        self::assertSame(0, $this->asInt($this->db->fetchOne(
            "SELECT COUNT(*) FROM texts t JOIN lookups l ON l.id = t.id_text_owner_kinds WHERE l.lookup_code LIKE 'res:%'"
            . " AND l.id_plugins IS NULL AND NOT EXISTS (SELECT 1 FROM lookups r WHERE r.type_code = 'resourceTypes'"
            . " AND CONCAT('res:', r.lookup_code) = l.lookup_code)",
        )), 'res: texts point at a missing owner');

        self::assertSame(0, $this->textCount(TextStore::OWNER_SECTION, $sectionId), 'The deleted section took its texts along.');
        self::assertGreaterThan(0, $this->textCount(TextStore::OWNER_PAGE, $pageId), 'P is marked, not gone: its texts are still there.');
        self::assertSame(0, $this->textCount(TextStore::OWNER_ACTION, $pluginActionId), 'The purged action took its text along.');
        self::assertSame(1, $this->textCount(TextStore::OWNER_ACTION, $coreActionId), 'The text of the core action is still there.');
    }

    private function textCount(string $ownerKind, int $ownerId): int
    {
        return $this->asInt($this->db->fetchOne(
            'SELECT COUNT(*) FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId(':kind') . ' AND owner_id = :id',
            ['kind' => $ownerKind, 'id' => $ownerId],
        ));
    }
}

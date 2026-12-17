<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Field;
use App\Entity\Page;
use App\Entity\Plugin\Plugin;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Manifest\PluginManifest;
use App\Repository\LookupCodeSql;
use App\Repository\StyleRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\Admin\StyleSchemaService;
use App\Service\CMS\Common\SectionSettings;
use App\Service\CMS\Frontend\PagePayloadBuilder;
use App\Service\Text\PropertyStore;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * The five settings of a section (`condition`, `data_config`, `css`, `css_mobile`, `debug`) are fields that are not
 * translatable, stored in `section_properties` like every other property (F511): `sections` has no column for them, a
 * save writes one row, and the page payload carries them flat on the section.
 *
 * Also P1-A15: `fields.translatable` is the one flag that says a field has a value per language; the style schema
 * answers it for every field and has no `display`.
 */
#[Group('text-store')]
final class SectionSettingsPropertiesTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    private const GERMAN = 1;
    private const ENGLISH = 2;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->service(Connection::class);
        $this->writeCmsDefaultLanguage(self::GERMAN);
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testTheFiveSettingsAreNoColumnsOfSectionsAndFieldsHaveTheTranslatableFlagOnly(): void
    {
        $sections = $this->columnsOf('sections');
        foreach (SectionSettings::NAMES as $name) {
            self::assertNotContains($name, $sections, 'The setting ' . $name . ' is a property in section_properties, not a column of sections.');
        }
        self::assertSame(['id', 'id_styles', 'name'], $sections);

        $fields = $this->columnsOf('fields');
        self::assertContains('translatable', $fields);
        self::assertNotContains('display', $fields, 'fields.display became fields.translatable.');
    }

    public function testSavingCssWritesExactlyOneSectionPropertiesRowAndThePayloadShowsItFlat(): void
    {
        $world = $this->world('qa_ssp_css');
        $cssId = $this->fieldId(SectionSettings::CSS);

        $this->save($world, SectionSettings::CSS, 'px-4');

        self::assertSame(
            [['id_sections' => $world['sectionId'], 'id_fields' => $cssId, 'value' => 'px-4']],
            $this->propertyRows($world['sectionId'], SectionSettings::CSS),
            'One row, the value as saved.',
        );
        self::assertSame(0, $this->textRows($world['sectionId'], SectionSettings::CSS), 'A setting is never stored as a text.');

        $node = $this->nodeOf($this->render($world['page'], self::GERMAN), $world['sectionId']);
        self::assertSame('px-4', $node['css'] ?? null, 'The payload carries the setting flat on the section, not as a field node.');

        // A second save replaces the value, it does not add a row
        $this->save($world, SectionSettings::CSS, 'px-6 py-2');
        self::assertSame(['px-6 py-2'], array_column($this->propertyRows($world['sectionId'], SectionSettings::CSS), 'value'));
        self::assertSame('px-6 py-2', $this->nodeOf($this->render($world['page'], self::GERMAN), $world['sectionId'])['css'] ?? null);

        // The store reads it back for the section, by name
        $stored = $this->service(PropertyStore::class)->ofSections([$world['sectionId']], SectionSettings::NAMES);
        self::assertSame(['css' => 'px-6 py-2'], $stored[$world['sectionId']] ?? null);
    }

    public function testAnEmptySettingAndDebugSwitchedOffAreNotStored(): void
    {
        $world = $this->world('qa_ssp_unset');
        $this->save($world, SectionSettings::CSS_MOBILE, 'flex-col');
        $this->save($world, SectionSettings::DEBUG, '1');
        self::assertCount(1, $this->propertyRows($world['sectionId'], SectionSettings::CSS_MOBILE));
        self::assertCount(1, $this->propertyRows($world['sectionId'], SectionSettings::DEBUG));

        $this->save($world, SectionSettings::CSS_MOBILE, '');
        $this->save($world, SectionSettings::DEBUG, '0');

        self::assertSame([], $this->propertyRows($world['sectionId'], SectionSettings::CSS_MOBILE), 'An empty setting leaves no row: the section has none.');
        self::assertSame([], $this->propertyRows($world['sectionId'], SectionSettings::DEBUG), 'Debug switched off leaves no row either.');
    }

    public function testASectionWithAConditionStillHidesForAVisitorTheConditionExcludes(): void
    {
        $world = $this->world('qa_ssp_condition');
        $german = $this->section($world['page'], 'qa_ssp_condition_german', 20);
        $english = $this->section($world['page'], 'qa_ssp_condition_english', 30);
        $everyone = $this->section($world['page'], 'qa_ssp_condition_everyone', 40);
        $this->save(['sectionId' => $german] + $world, SectionSettings::CONDITION, '{"==":[{"var":"language"},1]}');
        $this->save(['sectionId' => $english] + $world, SectionSettings::CONDITION, '{"==":[{"var":"language"},2]}');

        self::assertSame(
            '{"==":[{"var":"language"},2]}',
            $this->propertyRows($english, SectionSettings::CONDITION)[0]['value'] ?? null,
            'The condition is a property row like the others.',
        );

        $inGerman = $this->idsOf($this->render($world['page'], self::GERMAN));
        self::assertContains($german, $inGerman, 'A visitor the condition includes sees the section.');
        self::assertNotContains($english, $inGerman, 'A visitor the condition excludes does not get the section at all.');
        self::assertContains($everyone, $inGerman, 'A section without a condition is for everyone.');

        $inEnglish = $this->idsOf($this->render($world['page'], self::ENGLISH));
        self::assertNotContains($german, $inEnglish);
        self::assertContains($english, $inEnglish);
        self::assertContains($everyone, $inEnglish);
    }

    public function testEveryStyleOfTheSchemaAnswersTranslatablePerFieldAndHasNoDisplayFlag(): void
    {
        $this->service(CacheService::class)->withCategory(CacheService::CATEGORY_STYLES)->invalidateAllListsInCategory();
        $schema = $this->service(StyleSchemaService::class)->getSchema();
        self::assertNotEmpty($schema);

        $checked = 0;
        foreach ($schema as $styleName => $style) {
            $fields = $style['fields'] ?? [];
            self::assertIsArray($fields);
            foreach (SectionSettings::NAMES as $setting) {
                self::assertArrayHasKey($setting, $fields, 'The style ' . $styleName . ' carries the setting ' . $setting . ' (rule 5.2a).');
            }
            foreach ($fields as $fieldName => $meta) {
                self::assertIsArray($meta);
                self::assertIsBool($meta['translatable'] ?? null, 'The field ' . $fieldName . ' of ' . $styleName . ' answers translatable.');
                self::assertArrayNotHasKey('display', $meta, 'The field ' . $fieldName . ' of ' . $styleName . ' has no display flag.');
                if (SectionSettings::isSetting((string) $fieldName)) {
                    self::assertFalse($meta['translatable'], 'The setting ' . $fieldName . ' has one value, not one per language.');
                    self::assertSame(
                        StyleRepository::deriveFieldScope((string) $fieldName, false),
                        $meta['scope'] ?? null,
                    );
                }
                ++$checked;
            }
        }
        self::assertGreaterThan(100, $checked);
    }

    public function testASectionOfAPluginStyleSavesTheFiveSettings(): void
    {
        $plugin = new Plugin('qa-ssp-plugin', 'QA settings plugin', '1.0.0', '0.1.0', new \DateTimeImmutable('now'));
        $this->em->persist($plugin);
        $this->em->flush();
        // The manifest lists no setting at all
        $this->service(PluginCatalogueSynchronizer::class)->sync($plugin, new PluginManifest([
            'id' => 'qa-ssp-plugin',
            'styleGroups' => [['name' => 'qa-ssp-group', 'description' => 'QA group', 'position' => 992]],
            'styles' => [['name' => 'qa-ssp-style', 'group' => 'qa-ssp-group', 'fields' => [['name' => 'title']]]],
        ]));

        $page = $this->translationPages()->createPage('qa_ssp_plugin', true);
        $section = $this->translationPages()->createSection('qa_ssp_plugin_section', 'qa-ssp-style');
        $this->translationPages()->linkSectionToPage($page, $section, 10);
        $world = ['page' => $page, 'pageId' => (int) $page->getId(), 'sectionId' => (int) $section->getId()];

        $values = [
            SectionSettings::CONDITION => '{"==":[1,1]}',
            SectionSettings::DATA_CONFIG => '[]',
            SectionSettings::CSS => 'px-2',
            SectionSettings::CSS_MOBILE => 'flex-col',
            SectionSettings::DEBUG => '1',
        ];
        foreach ($values as $name => $value) {
            $this->save($world, $name, $value);
        }

        $stored = $this->service(PropertyStore::class)->ofSections([$world['sectionId']], SectionSettings::NAMES)[$world['sectionId']] ?? [];
        ksort($stored);
        $expected = $values;
        ksort($expected);
        self::assertSame($expected, $stored, 'A section of a plugin style saves the five settings the manifest never listed.');
    }

    // -- helpers ----------------------------------------------------------------------------------------------------

    /**
     * @return array{page: Page, pageId: int, sectionId: int}
     */
    private function world(string $keyword): array
    {
        $page = $this->translationPages()->createPage($keyword, true);
        $sectionId = $this->section($page, $keyword . '_text', 10);

        return ['page' => $page, 'pageId' => (int) $page->getId(), 'sectionId' => $sectionId];
    }

    private function section(Page $page, string $name, int $position): int
    {
        $section = $this->translationPages()->createSection($name, 'text');
        $this->translationPages()->linkSectionToPage($page, $section, $position);

        return (int) $section->getId();
    }

    /**
     * Saves one setting the way the editor does: a property field of the section save.
     *
     * @param array{pageId: int, sectionId: int}|array<string, mixed> $world
     */
    private function save(array $world, string $name, string $value): void
    {
        $this->service(AdminSectionService::class)->updateSection(
            self::integer($world['pageId'] ?? null),
            self::integer($world['sectionId'] ?? null),
            null,
            [],
            [['fieldId' => $this->fieldId($name), 'value' => $value]],
        );
    }

    private function fieldId(string $name): int
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Field::class, $field);

        return (int) $field->getId();
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        $names = [];
        foreach ($this->connection->fetchFirstColumn('SHOW COLUMNS FROM ' . $table) as $name) {
            $names[] = is_string($name) ? $name : '';
        }

        return $names;
    }

    /** @return list<array{id_sections: int, id_fields: int, value: string}> */
    private function propertyRows(int $sectionId, string $name): array
    {
        $rows = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT sp.id_sections, sp.id_fields, sp.content FROM section_properties sp JOIN fields f ON f.id = sp.id_fields '
            . 'WHERE sp.id_sections = :section AND f.name = :name',
            ['section' => $sectionId, 'name' => $name],
        ) as $row) {
            $rows[] = [
                'id_sections' => self::integer($row['id_sections']),
                'id_fields' => self::integer($row['id_fields']),
                'value' => is_string($row['content']) ? $row['content'] : '',
            ];
        }

        return $rows;
    }

    private function textRows(int $sectionId, string $key): int
    {
        return self::integer($this->connection->fetchOne(
            "SELECT COUNT(*) FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = :id AND text_key = :key",
            ['id' => $sectionId, 'key' => $key],
        ));
    }

    /** @return array<string, mixed> the draft of the page the way a visitor's client gets it, in one language */
    private function render(Page $page, int $languageId): array
    {
        $cache = $this->service(CacheService::class);
        foreach ([CacheService::CATEGORY_PAGES, CacheService::CATEGORY_SECTIONS] as $category) {
            $cache->withCategory($category)->invalidateCategory();
        }
        $payload = $this->service(PagePayloadBuilder::class)->serveDraftVersion((int) $page->getId(), $languageId, $page);
        return self::asArray(json_decode(json_encode($payload, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function nodeOf(array $payload, int $sectionId): array
    {
        $node = self::find(self::asArray($payload['page'] ?? null)['sections'] ?? [], $sectionId);
        self::assertIsArray($node, 'The payload has the section ' . $sectionId);

        return $node;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<int> the ids of every section of the payload
     */
    private function idsOf(array $payload): array
    {
        $ids = [];
        $walk = static function (mixed $nodes) use (&$walk, &$ids): void {
            if (!is_array($nodes)) {
                return;
            }
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                if (is_numeric($node['id'] ?? null)) {
                    $ids[] = (int) $node['id'];
                }
                $walk($node['children'] ?? []);
            }
        };
        $walk(self::asArray($payload['page'] ?? null)['sections'] ?? []);

        return $ids;
    }

    /** @return array<string, mixed>|null */
    private static function find(mixed $nodes, int $sectionId): ?array
    {
        if (!is_array($nodes)) {
            return null;
        }
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (self::coerceInt($node['id'] ?? 0) === $sectionId) {
                return self::asArray($node);
            }
            $inner = self::find($node['children'] ?? [], $sectionId);
            if ($inner !== null) {
                return $inner;
            }
        }

        return null;
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}

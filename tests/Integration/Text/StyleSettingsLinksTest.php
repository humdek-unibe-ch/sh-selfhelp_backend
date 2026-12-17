<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Text;

use App\Entity\Plugin\Plugin;
use App\Plugin\Lifecycle\PluginCatalogueSynchronizer;
use App\Plugin\Manifest\PluginManifest;
use App\Service\CMS\Common\SectionSettings;
use App\Service\Core\LookupService;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * Rule 5.2a: every style carries the six settings of a section (`condition`, `data_config`, `css`, `css_mobile`,
 * `debug`, `track_clicks`), so the editor can set them on any section.
 *
 * The migration that adds a style links them in the same migration; the plugin catalogue sync links them to each style
 * of its manifest and, at its end, to every style that still misses one (a plugin migration that inserts its style
 * itself does not know them); no sync removes them, whatever the manifest lists.
 *
 * This is the guard: the first test fails, naming the style and the setting, for the next style added without them.
 */
#[Group('text-store')]
final class StyleSettingsLinksTest extends QaKernelTestCase
{
    private const PLUGIN_ID = 'qa-settings-plugin';

    private Connection $connection;
    private PluginCatalogueSynchronizer $synchronizer;
    private Plugin $plugin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->service(Connection::class);
        $this->synchronizer = $this->service(PluginCatalogueSynchronizer::class);
        $this->plugin = new Plugin(self::PLUGIN_ID, 'QA settings plugin', '1.0.0', '0.1.0', new \DateTimeImmutable('now'));
        $this->em->persist($this->plugin);
        $this->em->flush();
    }

    public function testEveryStyleHasExactlyOneLinkToEachOfTheFiveSettings(): void
    {
        self::assertSame([], $this->stylesMissingASetting(), self::guardMessage());

        $this->assertTheFiveSettingsAreFieldsThatAreNotTranslatable();
    }

    public function testAStyleInsertedStraightIntoStylesGetsTheFiveAfterTheNextCatalogueSync(): void
    {
        // What a plugin migration does: it inserts the row itself, the manifest does not list the style
        $this->connection->insert('styles', [
            'name' => 'qa-unlisted-style',
            'description' => 'QA style inserted outside any manifest',
            'can_have_children' => 0,
            'id_style_groups' => $this->anyStyleGroupId(),
            'id_render_target' => $this->bothRenderTargetId(),
            'id_plugins' => $this->plugin->getId(),
        ]);
        $styleId = $this->styleId('qa-unlisted-style');

        self::assertSame(
            self::missingLines('qa-unlisted-style', SectionSettings::NAMES),
            $this->stylesMissingASetting(),
            'Before the sync the style has none of them, and the guard names it with every setting it misses.',
        );

        $this->synchronizer->sync($this->plugin, new PluginManifest(['id' => self::PLUGIN_ID]));

        self::assertSame($this->linkNames($styleId), $this->sortedSettings());
        self::assertSame([], $this->stylesMissingASetting(), self::guardMessage());
        foreach (SectionSettings::NAMES as $name) {
            self::assertSame(
                $this->helpOf($this->styleId('text'), $name),
                $this->helpOf($styleId, $name),
                'The link has the help text the links of the core styles have: ' . $name,
            );
        }
    }

    public function testAStyleOfAManifestGetsTheSixWhetherItListsThemOrNot(): void
    {
        $data = $this->manifestData();
        $data['styles'][] = [
            'name' => 'qa-settings-listing-style',
            'group' => 'qa-settings-group',
            'fields' => [
                ['name' => 'title'],
                ['name' => 'css', 'default' => 'qa-default'],
            ],
        ];
        $this->synchronizer->sync($this->plugin, new PluginManifest($data));

        $silent = $this->styleId('qa-settings-silent-style');
        $listing = $this->styleId('qa-settings-listing-style');
        self::assertSame($this->sortedSettings(), $this->linkNames($silent), 'The manifest lists none of the six: the style has them.');
        self::assertSame(
            $this->sortedWith(['title']),
            $this->linkNames($listing),
            'The manifest lists one of them: the style has all six, and the listed field once.',
        );
        self::assertSame('qa-default', $this->connection->fetchOne(
            'SELECT default_value FROM rel_fields_styles WHERE id_styles = :style AND id_fields = (SELECT id FROM fields WHERE name = :name)',
            ['style' => $listing, 'name' => SectionSettings::CSS],
        ), 'What the manifest wrote for a setting is not replaced by the generic link.');
        self::assertSame([], $this->stylesMissingASetting(), self::guardMessage());
    }

    public function testAReSyncWhoseManifestListsNoneOfTheSixKeepsThem(): void
    {
        $first = $this->manifestData();
        $first['styles'][0]['fields'] = [['name' => 'title'], ['name' => 'subtitle']];
        $this->synchronizer->sync($this->plugin, new PluginManifest($first));
        $styleId = $this->styleId('qa-settings-silent-style');
        self::assertSame($this->sortedWith(['subtitle', 'title']), $this->linkNames($styleId));

        // The next release lists one field only, and none of the six
        $second = $this->manifestData();
        $second['styles'][0]['fields'] = [['name' => 'title']];
        $this->synchronizer->sync($this->plugin, new PluginManifest($second));
        self::assertSame(
            $this->sortedWith(['title']),
            $this->linkNames($styleId),
            'The field the manifest dropped is removed; the six stay.',
        );

        // And one that lists no field at all
        $third = $this->manifestData();
        $third['styles'][0]['fields'] = [];
        $this->synchronizer->sync($this->plugin, new PluginManifest($third));
        self::assertSame($this->sortedSettings(), $this->linkNames($styleId), 'Nothing but the six stay.');
        self::assertSame([], $this->stylesMissingASetting(), self::guardMessage());
    }

    // -- helpers ----------------------------------------------------------------------------------------------------

    /**
     * @return array{id: string, styleGroups: list<array<string, mixed>>, styles: list<array<string, mixed>>} a plugin with one style that lists nothing of its own
     */
    private function manifestData(): array
    {
        return [
            'id' => self::PLUGIN_ID,
            'styleGroups' => [['name' => 'qa-settings-group', 'description' => 'QA group', 'position' => 991]],
            'styles' => [[
                'name' => 'qa-settings-silent-style',
                'group' => 'qa-settings-group',
                'fields' => [],
            ]],
        ];
    }

    /**
     * Every pair of a style and a setting that does not have exactly one link, as a readable line.
     *
     * @return list<string>
     */
    private function stylesMissingASetting(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.name AS style, f.name AS field, COUNT(r.id_styles) AS links FROM styles s '
            . 'CROSS JOIN fields f LEFT JOIN rel_fields_styles r ON r.id_styles = s.id AND r.id_fields = f.id '
            . 'WHERE f.name IN (:settings) GROUP BY s.id, f.id HAVING links <> 1 ORDER BY s.name, f.name',
            ['settings' => SectionSettings::NAMES],
            ['settings' => ArrayParameterType::STRING],
        );

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = sprintf('style "%s" has %d links to the setting "%s"', self::text($row['style']), self::integer($row['links']), self::text($row['field']));
        }

        return $lines;
    }

    private static function guardMessage(): string
    {
        return 'Every style carries the six section settings (rule 5.2a). A migration that adds a style links them in the same migration; '
            . 'a plugin gets them from the catalogue sync.';
    }

    /**
     * @param list<string> $settings
     *
     * @return list<string>
     */
    private static function missingLines(string $style, array $settings): array
    {
        $names = $settings;
        sort($names);

        return array_map(
            static fn (string $name): string => sprintf('style "%s" has 0 links to the setting "%s"', $style, $name),
            $names,
        );
    }

    private function assertTheFiveSettingsAreFieldsThatAreNotTranslatable(): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT name, translatable FROM fields WHERE name IN (:settings) ORDER BY name',
            ['settings' => SectionSettings::NAMES],
            ['settings' => ArrayParameterType::STRING],
        );
        self::assertSame($this->sortedSettings(), array_map(static fn (array $row): string => self::text($row['name']), $rows), 'Each setting is one field.');
        foreach ($rows as $row) {
            self::assertSame(0, self::integer($row['translatable']), self::text($row['name']) . ' is a property: it has one value, not one per language.');
        }
    }

    /** @return list<string> */
    private function sortedSettings(): array
    {
        return $this->sortedWith([]);
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sortedWith(array $names): array
    {
        $all = array_merge($names, SectionSettings::NAMES);
        sort($all);

        return $all;
    }

    /** @return list<string> the fields a style is linked to, sorted by name */
    private function linkNames(int $styleId): array
    {
        $names = [];
        foreach ($this->connection->fetchFirstColumn(
            'SELECT f.name FROM rel_fields_styles r JOIN fields f ON f.id = r.id_fields WHERE r.id_styles = :style',
            ['style' => $styleId],
        ) as $name) {
            $names[] = self::text($name);
        }
        sort($names);

        return $names;
    }

    private function helpOf(int $styleId, string $field): ?string
    {
        $help = $this->connection->fetchOne(
            'SELECT r.help FROM rel_fields_styles r JOIN fields f ON f.id = r.id_fields WHERE r.id_styles = :style AND f.name = :field',
            ['style' => $styleId, 'field' => $field],
        );

        return is_string($help) ? $help : null;
    }

    private function styleId(string $name): int
    {
        $id = $this->connection->fetchOne('SELECT id FROM styles WHERE name = :name', ['name' => $name]);
        self::assertIsNumeric($id, 'The style ' . $name . ' exists.');

        return (int) $id;
    }

    private function anyStyleGroupId(): int
    {
        $id = $this->connection->fetchOne('SELECT MIN(id) FROM style_groups');
        self::assertIsNumeric($id);

        return (int) $id;
    }

    private function bothRenderTargetId(): int
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM lookups WHERE type_code = :type AND lookup_code = :code',
            ['type' => LookupService::STYLE_RENDER_TARGETS, 'code' => LookupService::STYLE_RENDER_TARGETS_BOTH],
        );
        self::assertIsNumeric($id, 'The styleRenderTargets lookup is seeded.');

        return (int) $id;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Frontend;

use App\Repository\FieldRepository;
use App\Repository\SectionPropertyRepository;
use App\Repository\TextRepository;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\CMS\Frontend\OptionLabelHydrator;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Text\PropertyStore;
use App\Service\Text\StructureTexts;
use App\Service\Text\TextStore;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The label of an option is the text of the item in the text store (`options.<value>`), along the translation chain; an
 * option with no text shows its code. The catalogue, the name and the multiple flag are properties.
 */
final class OptionLabelHydratorTest extends TestCase
{
    /** The effective default language of these tests (German); English is language 2. */
    private const GERMAN = 1;
    private const ENGLISH = 2;

    public function testEveryOptionStyleUsesLanguageFallbackAndStyleMultiplicity(): void
    {
        $connection = $this->connection([10 => 'select', 11 => 'select', 12 => 'radio', 13 => 'combobox', 14 => 'segmented-control']);
        $connection->expects(self::once())->method('fetchAllAssociative');

        $hydrator = $this->hydrator($connection, [
            10 => ['name' => 'category', 'options' => '[{"value":"release"}]'],
            11 => ['name' => 'tags', 'options' => '[{"value":"release"},{"value":"notice"}]', 'is_multiple' => '1'],
            12 => ['name' => 'channel', 'radio_options' => '[{"value":"notice"}]'],
            13 => ['name' => 'topics', 'combobox_options' => '[{"value":"feature"},{"value":"notice"}]', 'web_combobox_multi_select' => 'true'],
            14 => ['name' => 'view', 'segmented_control_data' => '[{"value":"feature"}]'],
        ], [
            [10, 'options.release', self::ENGLISH, 'Release'],
            [11, 'options.release', self::GERMAN, 'Freigabe'],
            [11, 'options.notice', self::GERMAN, 'Hinweis'],
            [12, 'radio_options.notice', self::ENGLISH, 'Channel notice'],
            [13, 'combobox_options.feature', self::ENGLISH, 'Feature'],
            [13, 'combobox_options.notice', self::ENGLISH, 'Notice'],
            [14, 'segmented_control_data.feature', self::GERMAN, 'Funktion'],
        ]);

        self::assertSame([[
            'category' => 'release',
            'tags' => 'release,notice',
            'channel' => 'notice',
            'topics' => 'feature,notice',
            'view' => 'feature',
            '_category_label' => 'Release',
            '_tags_labels' => 'Freigabe, Hinweis',
            '_channel_label' => 'Channel notice',
            '_topics_labels' => 'Feature, Notice',
            '_view_label' => 'Funktion',
        ]], $hydrator->hydrate([[
            'category' => 'release',
            'tags' => 'release,notice',
            'channel' => 'notice',
            'topics' => 'feature,notice',
            'view' => 'feature',
        ]], '42', self::ENGLISH));
    }

    public function testExistingRuntimeKeyCollisionFailsLoudly(): void
    {
        $connection = $this->connection([10 => 'select']);
        $connection->expects(self::once())->method('fetchAllAssociative');
        $hydrator = $this->hydrator($connection, [
            10 => ['name' => 'category', 'options' => '[{"value":"release"}]'],
        ], []);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('collides with reserved runtime option label');

        $hydrator->hydrate([[
            'category' => 'release',
            '_category_label' => 'User value',
        ]], '42', self::ENGLISH);
    }

    public function testTheLabelFollowsTheTranslationChainAndAnEmptyLabelFallsThrough(): void
    {
        $connection = $this->connection([10 => 'select']);
        $connection->expects(self::once())->method('fetchAllAssociative');
        $hydrator = $this->hydrator($connection, [
            10 => [
                'name' => 'category',
                'options' => '[{"value":"empty_requested"},{"value":"html_requested"},{"value":"default_only"},{"value":"code_only"}]',
            ],
        ], [
            [10, 'options.empty_requested', self::ENGLISH, ''],
            [10, 'options.html_requested', self::ENGLISH, '<p></p>'],
            [10, 'options.empty_requested', self::GERMAN, 'Default A'],
            [10, 'options.html_requested', self::GERMAN, 'Default B'],
            [10, 'options.default_only', self::GERMAN, 'Default C'],
        ]);

        $maps = $hydrator->resolveFieldLabelMaps('42', self::ENGLISH);

        self::assertSame([
            'empty_requested' => 'Default A',
            'html_requested' => 'Default B',
            'default_only' => 'Default C',
            'code_only' => 'code_only',
        ], $maps['category'], 'Chain first (an empty label counts as missing), then the code.');
    }

    public function testTheRequestedLanguageWinsWhenItHasALabel(): void
    {
        $connection = $this->connection([10 => 'select']);
        $connection->expects(self::atLeastOnce())->method('fetchAllAssociative');
        $hydrator = $this->hydrator($connection, [
            10 => ['name' => 'category', 'options' => '[{"value":"release"}]'],
        ], [
            [10, 'options.release', self::ENGLISH, 'Release'],
            [10, 'options.release', self::GERMAN, 'Freigabe'],
        ]);

        self::assertSame(['release' => 'Release'], $hydrator->resolveFieldLabelMaps('42', self::ENGLISH)['category']);
        self::assertSame(['release' => 'Freigabe'], $hydrator->resolveFieldLabelMaps('42', self::GERMAN)['category']);
        self::assertSame(
            ['release' => 'Freigabe'],
            $hydrator->resolveFieldLabelMaps('42', 0)['category'],
            'A read without a language starts at the effective default.',
        );
    }

    /**
     * The sections of the form the hydrator finds, by style.
     *
     * @param array<int, string> $styleBySection section id => style name
     * @return Connection&MockObject
     */
    private function connection(array $styleBySection): Connection
    {
        $rows = [];
        foreach ($styleBySection as $sectionId => $styleName) {
            $rows[] = ['section_id' => $sectionId, 'style_name' => $styleName];
        }
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($rows);

        return $connection;
    }

    /**
     * @param array<int, array<string, string>> $properties section id => field name => stored content
     * @param list<array{0: int, 1: string, 2: int, 3: string}> $texts [section id, text key, language id, content]
     */
    private function hydrator(Connection $connection, array $properties, array $texts): OptionLabelHydrator
    {
        $sectionProperties = $this->createStub(SectionPropertyRepository::class);
        $sectionProperties->method('fetchForSections')->willReturnCallback(static function () use ($properties): array {
            $byOwner = [];
            foreach ($properties as $sectionId => $fields) {
                foreach ($fields as $name => $content) {
                    $byOwner[$sectionId][$name] = ['field_id' => 0, 'content' => $content];
                }
            }

            return $byOwner;
        });

        $stored = $this->createStub(TextRepository::class);
        $stored->method('fetch')->willReturnCallback(static function (string $kind, array $ownerIds, ?array $languageIds) use ($texts): array {
            $rows = [];
            foreach ($texts as [$sectionId, $key, $languageId, $content]) {
                if ($languageIds === null || in_array($languageId, $languageIds, true)) {
                    $rows[] = ['owner_id' => $sectionId, 'text_key' => $key, 'language_id' => $languageId, 'content' => $content];
                }
            }

            return $rows;
        });

        $fields = $this->createStub(FieldRepository::class);
        $fields->method('fetchTextKeyDeclarations')->willReturn([
            'options' => [['items' => '[*]', 'id' => 'value', 'texts' => ['label']]],
            'radio_options' => [['items' => '[*]', 'id' => 'value', 'texts' => ['label']]],
            'combobox_options' => [['items' => '[*]', 'id' => 'value', 'texts' => ['label']]],
            'segmented_control_data' => [['items' => '[*]', 'id' => 'value', 'texts' => ['label']]],
        ]);

        $fieldKeys = $this->createStub(FormFieldKeyResolver::class);
        $fieldKeys->method('getNameToFieldKey')->willReturn([]);

        return new OptionLabelHydrator(
            $connection,
            $this->resolver(self::GERMAN),
            $fieldKeys,
            new PropertyStore($sectionProperties, $this->createStub(\App\Repository\PagePropertyRepository::class)),
            new TextStore($stored, new \Symfony\Component\Clock\NativeClock()),
            new StructureTexts($fields),
        );
    }

    private function resolver(int $effectiveDefault): TranslationResolver
    {
        $preferences = $this->createStub(CmsPreferenceService::class);
        $preferences->method('getEffectiveDefaultLanguageId')->willReturn($effectiveDefault);
        $preferences->method('liveLanguageIds')->willReturn(range(1, 20));

        return new TranslationResolver(
            $preferences,
            new \App\Service\CMS\LiveLanguages($preferences),
        );
    }
}
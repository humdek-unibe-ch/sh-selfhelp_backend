<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Frontend;

use App\Entity\Language;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\CMS\Frontend\OptionLabelHydrator;
use App\Service\CMS\Translation\TranslationResolver;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class OptionLabelHydratorTest extends TestCase
{
    public function testEveryOptionStyleUsesLanguageFallbackAndStyleMultiplicity(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchAllAssociative')
            ->willReturn([
                ...$this->sectionFields(10, 'select', [
                    'name' => [1 => 'category'],
                    'options' => [1 => '[{"value":"release"}]'],
                    'option_labels' => [3 => '{"release":"Release"}'],
                ]),
                ...$this->sectionFields(11, 'select', [
                    'name' => [1 => 'tags'],
                    'options' => [1 => '[{"value":"release"},{"value":"notice"}]'],
                    'option_labels' => [2 => '{"release":"Freigabe","notice":"Hinweis"}'],
                    'is_multiple' => [1 => '1'],
                ]),
                ...$this->sectionFields(12, 'radio', [
                    'name' => [1 => 'channel'],
                    'radio_options' => [1 => '[{"value":"notice","text":"Legacy notice"}]'],
                ]),
                ...$this->sectionFields(13, 'combobox', [
                    'name' => [1 => 'topics'],
                    'combobox_options' => [1 => '[{"value":"feature"},{"value":"notice"}]'],
                    'option_labels' => [3 => '{"feature":"Feature","notice":"Notice"}'],
                    'web_combobox_multi_select' => [1 => 'true'],
                ]),
                ...$this->sectionFields(14, 'segmented-control', [
                    'name' => [1 => 'view'],
                    'segmented_control_data' => [1 => '[{"value":"feature"}]'],
                    'option_labels' => [2 => '{"feature":"Funktion"}'],
                ]),
            ]);

        $fieldKeys = $this->createStub(FormFieldKeyResolver::class);
        $fieldKeys->method('getNameToFieldKey')->willReturn([]);
        $hydrator = new OptionLabelHydrator($connection, $this->resolver(2), $fieldKeys);

        self::assertSame([[
            'category' => 'release',
            'tags' => 'release,notice',
            'channel' => 'notice',
            'topics' => 'feature,notice',
            'view' => 'feature',
            '_category_label' => 'Release',
            '_tags_labels' => 'Freigabe, Hinweis',
            '_channel_label' => 'Legacy notice',
            '_topics_labels' => 'Feature, Notice',
            '_view_label' => 'Funktion',
        ]], $hydrator->hydrate([[
            'category' => 'release',
            'tags' => 'release,notice',
            'channel' => 'notice',
            'topics' => 'feature,notice',
            'view' => 'feature',
        ]], '42', 3));
    }

    public function testExistingRuntimeKeyCollisionFailsLoudly(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($this->sectionFields(10, 'select', [
            'name' => [1 => 'category'],
            'options' => [1 => '[{"value":"release"}]'],
        ]));
        $fieldKeys = $this->createStub(FormFieldKeyResolver::class);
        $fieldKeys->method('getNameToFieldKey')->willReturn([]);
        $hydrator = new OptionLabelHydrator($connection, $this->resolver(2), $fieldKeys);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('collides with reserved runtime option label');

        $hydrator->hydrate([[
            'category' => 'release',
            '_category_label' => 'User value',
        ]], '42', 3);
    }

    public function testTheLabelFollowsTheTranslationChainAndAnEmptyLabelFallsThrough(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchAllAssociative')
            ->willReturn($this->sectionFields(10, 'select', [
                'name' => [Language::INDEPENDENT_ID => 'category'],
                'options' => [Language::INDEPENDENT_ID => '[{"value":"empty_requested"},{"value":"html_requested"},{"value":"default_only"},{"value":"independent_only","label":"Legacy"},{"value":"legacy_only","label":"Legacy label"},{"value":"code_only"}]'],
                'option_labels' => [
                    3 => '{"empty_requested":"","html_requested":"<p></p>"}',
                    2 => '{"empty_requested":"Default A","html_requested":"Default B","default_only":"Default C"}',
                    Language::INDEPENDENT_ID => '{"independent_only":"All languages"}',
                ],
            ]));
        $fieldKeys = $this->createStub(FormFieldKeyResolver::class);
        $fieldKeys->method('getNameToFieldKey')->willReturn([]);
        $hydrator = new OptionLabelHydrator($connection, $this->resolver(2), $fieldKeys);

        $maps = $hydrator->resolveFieldLabelMaps('42', 3);

        self::assertSame([
            'empty_requested' => 'Default A',
            'html_requested' => 'Default B',
            'default_only' => 'Default C',
            'independent_only' => 'All languages',
            'legacy_only' => 'Legacy label',
            'code_only' => 'code_only',
        ], $maps['category'], 'Chain first (an empty label counts as missing), then the language-independent labels, the catalog\'s own label, the code.');
    }

    public function testTheRequestedLanguageWinsWhenItHasALabel(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($this->sectionFields(10, 'select', [
            'name' => [Language::INDEPENDENT_ID => 'category'],
            'options' => [Language::INDEPENDENT_ID => '[{"value":"release"}]'],
            'option_labels' => [3 => '{"release":"Release"}', 2 => '{"release":"Freigabe"}'],
        ]));
        $fieldKeys = $this->createStub(FormFieldKeyResolver::class);
        $fieldKeys->method('getNameToFieldKey')->willReturn([]);
        $hydrator = new OptionLabelHydrator($connection, $this->resolver(2), $fieldKeys);

        self::assertSame(['release' => 'Release'], $hydrator->resolveFieldLabelMaps('42', 3)['category']);
        self::assertSame(['release' => 'Freigabe'], $hydrator->resolveFieldLabelMaps('42', 2)['category']);
        self::assertSame(
            ['release' => 'Freigabe'],
            $hydrator->resolveFieldLabelMaps('42', Language::INDEPENDENT_ID)['category'],
            'A read without a language starts at the effective default.',
        );
    }

    private function resolver(int $effectiveDefault): TranslationResolver
    {
        $preferences = $this->createStub(CmsPreferenceService::class);
        $preferences->method('getEffectiveDefaultLanguageId')->willReturn($effectiveDefault);

        return new TranslationResolver($preferences);
    }

    /**
     * @param array<string, array<int, string>> $fields
     * @return list<array{section_id: int, style_name: string, field_name: string, language_id: int, content: string}>
     */
    private function sectionFields(int $sectionId, string $styleName, array $fields): array
    {
        $rows = [];
        foreach ($fields as $fieldName => $translations) {
            foreach ($translations as $languageId => $content) {
                $rows[] = [
                    'section_id' => $sectionId,
                    'style_name' => $styleName,
                    'field_name' => $fieldName,
                    'language_id' => $languageId,
                    'content' => $content,
                ];
            }
        }

        return $rows;
    }
}

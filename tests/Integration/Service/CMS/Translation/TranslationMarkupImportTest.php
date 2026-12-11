<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Repository\LookupCodeSql;
use App\Service\CMS\Translation\Exchange\CsvTranslationWriter;
use App\Service\CMS\Translation\Exchange\TranslationExchangeLine;
use App\Service\CMS\Translation\Exchange\TranslationExportService;
use App\Service\CMS\Translation\Exchange\TranslationImportService;
use App\Service\CMS\Translation\Exchange\XliffTranslationReader;
use App\Service\CMS\Translation\Exchange\XliffTranslationWriter;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * K2 import: tag-safe round trip, moved pairs, and tags_mismatch / variables_mismatch refusals.
 */
#[Group('security')]
final class TranslationMarkupImportTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useGermanAsSource();
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    private function upload(string $contents, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'qa_tf_mk_');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    public function testInlineMarkupRoundTripAndRefusals(): void
    {
        $html = '<p>Hi <strong>{{user.name}}</strong></p>';
        $exporter = $this->service(TranslationExportService::class);
        $importer = $this->service(TranslationImportService::class);

        foreach ([
            TranslationExportService::FORMAT_XLIFF => 'markup.xlf',
            TranslationExportService::FORMAT_CSV => 'markup.csv',
        ] as $format => $filename) {
            $page = $this->pageWorld('qa_tf_mk_' . $format, 'Title markup ' . $format, $html);

            $export = $exporter->export(self::TARGET, $format, TranslationKind::SECTION, TranslationReader::STATUS_ALL);
            $preview = $importer->preview($this->upload($export['content'], $filename));
            self::assertSame(0, $preview['counts']['changed'], $format . ' unedited changed');
            self::assertSame(0, $preview['counts']['new'], $format . ' unedited new');
            self::assertGreaterThan(0, $preview['counts']['unchanged'], $format . ' unedited unchanged');

            $meta = null;
            foreach ($this->service(TranslationReader::class)->readableUnits(TranslationKind::SECTION) as $unit) {
                if ($unit->unitId === $page['text']) {
                    $entry = $this->service(TranslationReader::class)->entryOf($unit, self::SOURCE, self::TARGET);
                    $meta = $entry;
                    break;
                }
            }
            self::assertIsArray($meta);

            $lineFor = static function (string $targetHtml) use ($meta, $html): TranslationExchangeLine {
                return new TranslationExchangeLine(
                    $meta['unit_id'],
                    $meta['kind'],
                    $meta['item_label'],
                    $meta['context'],
                    $meta['format'],
                    $html,
                    $targetHtml,
                    $meta['source_hash'],
                    $meta['target_hash'],
                    $meta['field_type'],
                );
            };
            $write = static function (TranslationExchangeLine ...$lines) use ($format, $export): string {
                $localeSource = 'de-CH';
                $localeTarget = 'en-GB';
                $list = array_values($lines);
                if ($format === TranslationExportService::FORMAT_XLIFF) {
                    $parsed = (new XliffTranslationReader())->read($export['content']);
                    $localeSource = $parsed['source_locale'];
                    $localeTarget = $parsed['target_locale'];

                    return (new XliffTranslationWriter())->write($localeSource, $localeTarget, $list);
                }

                return (new CsvTranslationWriter())->write($localeSource, $localeTarget, $list);
            };

            $changedContent = $write($lineFor('<p>Hello <strong>{{user.name}}</strong></p>'));
            $changedPreview = $importer->preview($this->upload($changedContent, 'chg-' . $filename));
            self::assertSame(1, $changedPreview['counts']['new'] + $changedPreview['counts']['changed'], $format . ' changed text');
            $applyChanged = $importer->apply($this->upload($changedContent, 'chg-' . $filename), [], null);
            self::assertSame(1, $applyChanged['saved'], $format . ' apply changed');
            self::assertSame(
                '<p>Hello <strong>{{user.name}}</strong></p>',
                $this->targetText($page['sectionId']),
                $format . ' tags are the source bytes',
            );

            $pageMoved = $this->pageWorld('qa_tf_mk_mov_' . $format, 'Title moved ' . $format, $html);
            $metaMoved = null;
            foreach ($this->service(TranslationReader::class)->readableUnits(TranslationKind::SECTION) as $unit) {
                if ($unit->unitId === $pageMoved['text']) {
                    $metaMoved = $this->service(TranslationReader::class)->entryOf($unit, self::SOURCE, self::TARGET);
                    break;
                }
            }
            self::assertIsArray($metaMoved);
            $lineMoved = static function (string $targetHtml) use ($metaMoved, $html): TranslationExchangeLine {
                return new TranslationExchangeLine(
                    $metaMoved['unit_id'],
                    $metaMoved['kind'],
                    $metaMoved['item_label'],
                    $metaMoved['context'],
                    $metaMoved['format'],
                    $html,
                    $targetHtml,
                    $metaMoved['source_hash'],
                    $metaMoved['target_hash'],
                    $metaMoved['field_type'],
                );
            };

            $moved = $importer->preview($this->upload($write($lineMoved('<strong><p>Hi {{user.name}}</p></strong>')), 'mov-' . $filename));
            self::assertSame(1, $moved['counts']['new'] + $moved['counts']['changed'], $format . ' moved pair accepted');

            $missing = $importer->preview($this->upload($write($lineFor('<p>Hi {{user.name}}</p>')), 'miss-' . $filename));
            self::assertSame(1, $missing['counts']['refused'], $format . ' missing tag');
            self::assertSame('tags_mismatch', $missing['lines'][0]['reason'] ?? null);

            $vars = $importer->preview($this->upload($write($lineFor('<p>Hi <strong>x</strong></p>')), 'var-' . $filename));
            self::assertSame(1, $vars['counts']['refused'], $format . ' variables');
            self::assertSame('variables_mismatch', $vars['lines'][0]['reason'] ?? null);

            $applyRefused = $importer->apply($this->upload($write($lineFor('<p>Hi {{user.name}}</p>')), 'ref-' . $filename), [], null);
            self::assertSame(0, $applyRefused['saved'], $format . ' refused apply writes nothing');
            self::assertSame(1, $applyRefused['refused']);
        }

        $page = $this->pageWorld('qa_tf_mk_unk', 'Title unk', $html);
        $export = $exporter->export(self::TARGET, TranslationExportService::FORMAT_XLIFF, TranslationKind::SECTION, TranslationReader::STATUS_ALL);
        $parsed = (new XliffTranslationReader())->read($export['content']);
        $hand = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:sh="urn:selfhelp:xliff:1">'
            . '<file original="selfhelp" source-language="' . $parsed['source_locale'] . '" target-language="' . $parsed['target_locale'] . '" datatype="plaintext">'
            . '<body><trans-unit id="' . $page['text'] . '" sh:format="text" sh:field-type="textarea" sh:source-hash="'
            . hash('sha256', $html) . '" sh:target-hash="">'
            . '<source><g id="1">Hi <g id="2"><ph id="v1">{{user.name}}</ph></g></g></source>'
            . '<target><g id="1">Hi <g id="2"><ph id="v1">{{user.name}}</ph></g><x id="9"/></g></target>'
            . '</trans-unit></body></file></xliff>';
        $unknownPreview = $importer->preview($this->upload($hand, 'unk9.xlf'));
        self::assertSame(1, $unknownPreview['counts']['refused']);
        self::assertSame('tags_mismatch', $unknownPreview['lines'][0]['reason'] ?? null);
    }

    public function testHtmlImportEscapesTextAndPlainUnitsStayByteTransparent(): void
    {
        $exporter = $this->service(TranslationExportService::class);
        $importer = $this->service(TranslationImportService::class);

        $htmlPage = $this->pageWorld('qa_tf_mk_esc', 'Title esc', '<p>A&amp;B&nbsp;C</p>');
        foreach ([
            TranslationExportService::FORMAT_XLIFF => 'esc.xlf',
            TranslationExportService::FORMAT_CSV => 'esc.csv',
        ] as $format => $filename) {
            $export = $exporter->export(self::TARGET, $format, TranslationKind::SECTION, TranslationReader::STATUS_ALL);
            if ($format === TranslationExportService::FORMAT_CSV) {
                self::assertStringContainsString('{1}A&B' . "\u{a0}" . 'C{/1}', $export['content']);
            }
            $preview = $importer->preview($this->upload($export['content'], $filename));
            self::assertSame(0, $preview['counts']['changed'], $format . ' HTML unedited');
            self::assertSame(0, $preview['counts']['new'], $format . ' HTML unedited new');
        }

        // Menu label (format text): literal &amp; in plain text is not entity-decoded on export.
        $menu = $this->menuWorld('Q&A');
        $this->em->getConnection()->executeStatement(
            "UPDATE texts SET content = :v WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'navigation_item'") . " AND text_key = 'label' AND owner_id = :i AND id_languages = :l",
            ['v' => 'Q&amp;A literal', 'i' => $menu['itemId'], 'l' => self::SOURCE],
            ['v' => ParameterType::STRING, 'i' => ParameterType::INTEGER, 'l' => ParameterType::INTEGER],
        );
        $csv = $exporter->export(self::TARGET, TranslationExportService::FORMAT_CSV, 'navigation_item', TranslationReader::STATUS_ALL);
        self::assertStringContainsString('Q&amp;A literal', $csv['content']);
        self::assertStringNotContainsString('Q&A literal', $csv['content']);
        $menuPreview = $importer->preview($this->upload($csv['content'], 'menu.csv'));
        self::assertSame(0, $menuPreview['counts']['changed']);
        self::assertSame(0, $menuPreview['counts']['new']);

        unset($htmlPage);
    }

    public function testEntityOnlyEditsAreSavedForNonHtmlUnits(): void
    {
        $reader = $this->service(TranslationReader::class);
        $importer = $this->service(TranslationImportService::class);

        foreach ([
            TranslationExportService::FORMAT_XLIFF => 'entities.xlf',
            TranslationExportService::FORMAT_CSV => 'entities.csv',
        ] as $format => $filename) {
            $page = $this->pageWorld('qa_tf_mk_entities_' . $format, 'Entities', '<p>A&nbsp;B</p>');
            $menu = $this->menuWorld('Q&A');
            $pages = $this->translationPages();
            $code = $pages->createSection('qa_tf_mk_code_' . $format, 'html-tag');
            $markdown = $pages->createSection('qa_tf_mk_md_' . $format, 'no-access');
            $pages->linkSectionToPage($page['page'], $code, 20);
            $pages->linkSectionToPage($page['page'], $markdown, 30);
            $pages->setSectionField($code, 'html_tag_content', 'a &lt; b', self::SOURCE);
            $pages->setSectionField($markdown, 'message', '**Q&A**', self::SOURCE);
            $values = [
                TranslationUnitId::text(TranslationKind::SECTION, (int) $code->getId(), 'html_tag_content') => ['text', 'code', 'a &lt; b', 'a < b'],
                $menu['label'] => ['text', 'text', 'Q&A', 'Q&amp;A'],
                TranslationUnitId::text(TranslationKind::SECTION, (int) $markdown->getId(), 'message') => ['markdown', 'markdown', '**Q&A**', '**Q&amp;A**'],
                $page['text'] => ['html', 'textarea', '<p>A&nbsp;B</p>', "<p>A\u{a0}B</p>"],
            ];
            $file = function (bool $edited) use ($format, $filename, $reader, $values): UploadedFile {
                $lines = [];
                foreach ($reader->readableUnits() as $unit) {
                    if (!isset($values[$unit->unitId])) {
                        continue;
                    }
                    [$expectedFormat, $fieldType, $original, $replacement] = $values[$unit->unitId];
                    self::assertSame($expectedFormat, $unit->format);
                    self::assertSame($fieldType, $unit->fieldType);
                    $entry = $reader->entryOf($unit, self::SOURCE, self::TARGET);
                    $lines[] = new TranslationExchangeLine(
                        $entry['unit_id'],
                        $entry['kind'],
                        $entry['item_label'],
                        $entry['context'],
                        $entry['format'],
                        $entry['source'],
                        $edited ? $replacement : ($entry['target'] ?? $original),
                        $entry['source_hash'],
                        $entry['target_hash'],
                        $entry['field_type'],
                    );
                }
                self::assertCount(4, $lines);
                $writer = $format === TranslationExportService::FORMAT_XLIFF ? new XliffTranslationWriter() : new CsvTranslationWriter();

                return $this->upload($writer->write('de-CH', 'en-GB', $lines), $filename);
            };

            self::assertSame(4, $importer->apply($file(false), [], null)['saved'], $format . ' seed');
            self::assertSame(4, $importer->preview($file(false))['counts']['unchanged'], $format . ' unedited seed');
            $edited = $file(true);
            $preview = $importer->preview($edited);
            self::assertSame(3, $preview['counts']['changed'], $format);
            self::assertSame(1, $preview['counts']['unchanged'], $format);
            self::assertSame(3, $importer->apply($edited, [], null)['saved'], $format);
            self::assertSame(4, $importer->apply($file(false), [], null)['unchanged'], $format . ' unedited re-import');
            foreach ($reader->readableUnits() as $unit) {
                if (isset($values[$unit->unitId])) {
                    [$storageFormat, , $original, $replacement] = $values[$unit->unitId];
                    self::assertSame($storageFormat === 'html' ? $original : $replacement, $unit->shownIn(self::TARGET), $unit->unitId);
                }
            }
        }
    }

    private function targetText(int $sectionId): ?string
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT content FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId("'section'") . ' AND owner_id = :s AND text_key = \'text\' AND id_languages = :l',
            ['s' => $sectionId, 'l' => self::TARGET],
            ['s' => ParameterType::INTEGER, 'l' => ParameterType::INTEGER],
        );

        return is_string($value) ? $value : null;
    }
}

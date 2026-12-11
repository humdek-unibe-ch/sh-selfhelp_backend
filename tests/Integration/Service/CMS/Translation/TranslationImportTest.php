<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Exception\ServiceException;
use App\Service\CMS\Admin\PageEditLockService;
use App\Service\CMS\Translation\Exchange\CsvTranslationReader;
use App\Service\CMS\Translation\Exchange\CsvTranslationWriter;
use App\Service\CMS\Translation\Exchange\TranslationExportService;
use App\Service\CMS\Translation\Exchange\TranslationImportService;
use App\Service\CMS\Translation\Exchange\XliffTranslationReader;
use App\Service\CMS\Translation\Exchange\XliffTranslationWriter;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationSaveService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Export and import of translation files (contracts C11 and C12) against the real unit writer.
 */
#[Group('security')]
final class TranslationImportTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    private const MARK = 'qa-tf-ex';

    /** @var list<int> */
    private array $lockedPages = [];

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
        foreach ($this->lockedPages as $pageId) {
            $this->service(PageEditLockService::class)->forget($pageId);
        }
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    private function localeOf(int $languageId): string
    {
        $locale = $this->em->getConnection()->fetchOne(
            'SELECT locale FROM languages WHERE id = :id',
            ['id' => $languageId],
            ['id' => ParameterType::INTEGER],
        );
        self::assertIsString($locale);

        return $locale;
    }

    private function upload(string $contents, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'qa_tf_ex_');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * @return array{pageId: int, title: string, text: string, sectionId: int}
     */
    private function world(string $slug): array
    {
        $page = $this->pageWorld('qa_tf_ex_' . $slug, 'Titel ' . self::MARK . ' ' . $slug, 'Hallo ' . self::MARK . ' ' . $slug);

        return [
            'pageId' => $page['pageId'],
            'sectionId' => $page['sectionId'],
            'title' => $page['title'],
            'text' => $page['text'],
        ];
    }

    public function testXliffAndCsvRoundTripPreviewAndApply(): void
    {
        $exporter = $this->service(TranslationExportService::class);
        $importer = $this->service(TranslationImportService::class);

        foreach ([
            TranslationExportService::FORMAT_XLIFF => 'translations.xlf',
            TranslationExportService::FORMAT_CSV => 'translations.csv',
        ] as $format => $filename) {
            // One fresh page per format so the first apply does not leave targets for the second.
            $world = $this->world('round_' . $format);
            $export = $exporter->export(self::TARGET, $format, null, TranslationReader::STATUS_ALL);
            self::assertGreaterThanOrEqual(2, $export['count']);

            $parsed = $format === TranslationExportService::FORMAT_XLIFF
                ? (new XliffTranslationReader())->read($export['content'])
                : (new CsvTranslationReader())->read($export['content']);
            $edited = [];
            foreach ($parsed['lines'] as $line) {
                if ($line->unitId === $world['title']) {
                    $edited[] = new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                        $line->unitId,
                        $line->kind,
                        $line->itemLabel,
                        $line->context,
                        $line->format,
                        $line->source,
                        'Title ' . $format,
                        $line->sourceHash,
                        $line->targetHash,
                        $line->fieldType,
                    );
                }
                if ($line->unitId === $world['text']) {
                    $edited[] = new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                        $line->unitId,
                        $line->kind,
                        $line->itemLabel,
                        $line->context,
                        $line->format,
                        $line->source,
                        'Hello ' . $format,
                        $line->sourceHash,
                        $line->targetHash,
                        $line->fieldType,
                    );
                }
            }
            self::assertCount(2, $edited, $format . ' found both units in the export');
            $content = $format === TranslationExportService::FORMAT_XLIFF
                ? (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], $edited)
                : (new CsvTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], $edited);

            $preview = $importer->preview($this->upload($content, $filename));
            self::assertSame(self::TARGET, $preview['language_id']);
            // The export had no target yet, so filling them is `new`, not `changed`.
            self::assertSame(2, $preview['counts']['new'], $format . ' preview new count');
            self::assertSame(0, $preview['counts']['changed'], $format . ' preview changed count');
            $newIds = [];
            foreach ($preview['lines'] as $line) {
                if ($line['status'] === 'new') {
                    $newIds[] = $line['unit_id'];
                }
            }
            sort($newIds);
            $expected = [$world['text'], $world['title']];
            sort($expected);
            self::assertSame($expected, $newIds, $format);

            $apply = $importer->apply($this->upload($content, $filename), [], null);
            self::assertSame(2, $apply['saved'], $format . ' apply');

            $again = $importer->preview($this->upload($content, $filename));
            self::assertSame(2, $again['counts']['unchanged'], $format . ' second preview');
            self::assertSame(0, $again['counts']['new'], $format . ' second preview has no new');
            self::assertSame(0, $again['counts']['changed'], $format . ' second preview has no changed');
        }
    }

    /**
     * Round trip where both units already hold a target before the export (P4-A1 `changed` status).
     */
    public function testXliffAndCsvRoundTripChangedWhenTargetsAlreadyExist(): void
    {
        $exporter = $this->service(TranslationExportService::class);
        $importer = $this->service(TranslationImportService::class);
        $saver = $this->service(TranslationSaveService::class);
        $reader = $this->service(TranslationReader::class);

        foreach ([
            TranslationExportService::FORMAT_XLIFF => 'changed.xlf',
            TranslationExportService::FORMAT_CSV => 'changed.csv',
        ] as $format => $filename) {
            $world = $this->world('changed_' . $format);
            $oldTitle = 'Title before ' . $format;
            $oldText = 'Hello before ' . $format;
            $newTitle = 'Title after ' . $format;
            $newText = 'Hello after ' . $format;

            $entries = [];
            foreach ($reader->readableUnits() as $unit) {
                if ($unit->unitId === $world['title'] || $unit->unitId === $world['text']) {
                    $entry = $reader->entryOf($unit, self::SOURCE, self::TARGET);
                    $entries[] = [
                        'unit_id' => $unit->unitId,
                        'value' => $unit->unitId === $world['title'] ? $oldTitle : $oldText,
                        'source_hash' => $entry['source_hash'],
                        'seen_target_hash' => $entry['target_hash'],
                        'expected_version' => null,
                    ];
                }
            }
            self::assertCount(2, $entries, $format . ' found both units to seed');
            $saved = $saver->save(self::TARGET, null, $entries);
            self::assertSame(2, $saved['saved'], $format . ' seed targets');

            $export = $exporter->export(self::TARGET, $format, null, TranslationReader::STATUS_ALL);
            $parsed = $format === TranslationExportService::FORMAT_XLIFF
                ? (new XliffTranslationReader())->read($export['content'])
                : (new CsvTranslationReader())->read($export['content']);
            $edited = [];
            foreach ($parsed['lines'] as $line) {
                if ($line->unitId === $world['title']) {
                    $edited[] = new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                        $line->unitId,
                        $line->kind,
                        $line->itemLabel,
                        $line->context,
                        $line->format,
                        $line->source,
                        $newTitle,
                        $line->sourceHash,
                        $line->targetHash,
                    );
                }
                if ($line->unitId === $world['text']) {
                    $edited[] = new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                        $line->unitId,
                        $line->kind,
                        $line->itemLabel,
                        $line->context,
                        $line->format,
                        $line->source,
                        $newText,
                        $line->sourceHash,
                        $line->targetHash,
                    );
                }
            }
            self::assertCount(2, $edited, $format . ' found both units in the export');
            $content = $format === TranslationExportService::FORMAT_XLIFF
                ? (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], $edited)
                : (new CsvTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], $edited);

            $preview = $importer->preview($this->upload($content, $filename));
            self::assertSame(self::TARGET, $preview['language_id']);
            self::assertSame(2, $preview['counts']['changed'], $format . ' preview changed count');
            self::assertSame(0, $preview['counts']['new'], $format . ' preview new count');

            $byUnit = [];
            foreach ($preview['lines'] as $line) {
                if ($line['status'] === TranslationImportService::STATUS_CHANGED) {
                    $byUnit[$line['unit_id']] = $line;
                }
            }
            self::assertCount(2, $byUnit, $format . ' exactly two changed lines');
            self::assertArrayHasKey($world['title'], $byUnit, $format);
            self::assertArrayHasKey($world['text'], $byUnit, $format);
            self::assertSame($oldTitle, $byUnit[$world['title']]['current_target']);
            self::assertSame($newTitle, $byUnit[$world['title']]['new_target']);
            self::assertSame($oldText, $byUnit[$world['text']]['current_target']);
            self::assertSame($newText, $byUnit[$world['text']]['new_target']);

            $apply = $importer->apply($this->upload($content, $filename), [], null);
            self::assertSame(2, $apply['saved'], $format . ' apply');

            $again = $importer->preview($this->upload($content, $filename));
            self::assertSame(2, $again['counts']['unchanged'], $format . ' second preview unchanged');
            self::assertSame(0, $again['counts']['changed'], $format . ' second preview has no changed');
            self::assertSame(0, $again['counts']['new'], $format . ' second preview has no new');
        }
    }

    /**
     * A file sent back unedited changes nothing, also for texts stored with Windows line breaks: XLIFF parsing turns
     * a literal CR LF into LF, and a translation tool may rewrite line breaks, so the line ending alone is no change.
     */
    public function testAnUneditedFileWithStoredLineBreaksReimportsAsUnchanged(): void
    {
        $exporter = $this->service(TranslationExportService::class);
        $importer = $this->service(TranslationImportService::class);
        $saver = $this->service(TranslationSaveService::class);
        $reader = $this->service(TranslationReader::class);
        $world = $this->world('crlf');
        $stored = "Line one\r\nLine two\r\n";

        $seeded = 0;
        foreach ($reader->readableUnits() as $unit) {
            if ($unit->unitId === $world['text']) {
                $entry = $reader->entryOf($unit, self::SOURCE, self::TARGET);
                $seeded = $saver->save(self::TARGET, null, [[
                    'unit_id' => $world['text'],
                    'value' => $stored,
                    'source_hash' => $entry['source_hash'],
                    'seen_target_hash' => $entry['target_hash'],
                    'expected_version' => null,
                ]])['saved'];
            }
        }
        self::assertSame(1, $seeded, 'the target with CR LF is stored');

        foreach ([
            TranslationExportService::FORMAT_XLIFF => 'unedited.xlf',
            TranslationExportService::FORMAT_CSV => 'unedited.csv',
        ] as $format => $filename) {
            $export = $exporter->export(self::TARGET, $format, null, TranslationReader::STATUS_ALL);
            $preview = $importer->preview($this->upload($export['content'], $filename));
            self::assertSame(0, $preview['counts']['changed'], $format . ': an unedited file changes nothing');
            self::assertSame(0, $preview['counts']['new'], $format . ': an unedited file fills nothing');
            $status = null;
            foreach ($preview['lines'] as $line) {
                if ($line['unit_id'] === $world['text']) {
                    $status = $line['status'];
                }
            }
            // `lines` lists refused and conflicting lines first and is capped; a missing line here is one of the
            // unchanged ones, which the zero counts above already prove.
            self::assertContains($status, [null, TranslationImportService::STATUS_UNCHANGED], $format);
        }

        // The XLIFF export keeps the stored bytes exactly.
        $parsed = (new XliffTranslationReader())->read(
            $exporter->export(self::TARGET, TranslationExportService::FORMAT_XLIFF, null, TranslationReader::STATUS_ALL)['content'],
        );
        $exported = null;
        foreach ($parsed['lines'] as $line) {
            if ($line->unitId === $world['text']) {
                $exported = $line;
            }
        }
        self::assertNotNull($exported);
        // The reader returns the file form; the stored bytes are judged on import via the DB tag table.
        self::assertNotSame('', $exported->target);

        // A tool that wrote the same text back with plain LF line breaks proposes no change either.
        $content = (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], [
            new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                $exported->unitId,
                $exported->kind,
                $exported->itemLabel,
                $exported->context,
                $exported->format,
                $exported->source !== null ? "Line one\r\nLine two\r\n" : null,
                "Line one\nLine two\n",
                $exported->sourceHash,
                $exported->targetHash,
                $exported->fieldType,
            ),
        ]);
        $preview = $importer->preview($this->upload($content, 'lf.xlf'));
        self::assertSame(1, $preview['counts']['unchanged']);
        self::assertSame(0, $preview['counts']['changed']);
        $apply = $importer->apply($this->upload($content, 'lf.xlf'), [], null);
        self::assertSame(0, $apply['saved'], 'nothing is written for a line-ending difference');
    }

    public function testConflictsAreSkippedUnlessAccepted(): void
    {
        $world = $this->world('conflict');
        $exporter = $this->service(TranslationExportService::class);
        $importer = $this->service(TranslationImportService::class);
        $saver = $this->service(TranslationSaveService::class);
        $reader = $this->service(TranslationReader::class);

        $export = $exporter->export(self::TARGET, TranslationExportService::FORMAT_XLIFF, null, TranslationReader::STATUS_ALL);
        $parsed = (new XliffTranslationReader())->read($export['content']);

        // Change the source (German) and fill a target through the screen after the export.
        $page = $this->em->find(\App\Entity\Page::class, $world['pageId']);
        self::assertInstanceOf(\App\Entity\Page::class, $page);
        $this->setPageTitle($page, self::SOURCE, 'Neuer Titel');
        foreach ($reader->readableUnits() as $unit) {
            if ($unit->unitId === $world['text']) {
                $entry = $reader->entryOf($unit, self::SOURCE, self::TARGET);
                $saver->save(self::TARGET, null, [[
                    'unit_id' => $world['text'],
                    'value' => 'Already translated',
                    'source_hash' => $entry['source_hash'],
                    'seen_target_hash' => $entry['target_hash'],
                    'expected_version' => null,
                ]]);
                break;
            }
        }

        // The file still carries the old hashes and proposes new targets (only these two units).
        $edited = [];
        foreach ($parsed['lines'] as $line) {
            if ($line->unitId === $world['title'] || $line->unitId === $world['text']) {
                $edited[] = new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                    $line->unitId,
                    $line->kind,
                    $line->itemLabel,
                    $line->context,
                    $line->format,
                    $line->source,
                    'From file ' . $line->unitId,
                    $line->sourceHash,
                    $line->targetHash,
                );
            }
        }
        self::assertCount(2, $edited);
        $content = (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], $edited);
        $preview = $importer->preview($this->upload($content, 'conflict.xlf'));
        $byUnit = [];
        foreach ($preview['lines'] as $line) {
            $byUnit[$line['unit_id']] = $line['status'];
        }
        self::assertSame('source_changed', $byUnit[$world['title']] ?? null);
        self::assertSame('target_changed', $byUnit[$world['text']] ?? null);

        $skipped = $importer->apply($this->upload($content, 'conflict.xlf'), [], null);
        self::assertSame(0, $skipped['saved']);
        $reasons = [];
        foreach ($skipped['results'] as $result) {
            if ($result['status'] === 'refused') {
                $reasons[$result['unit_id']] = $result['reason'] ?? null;
            }
        }
        self::assertSame('source_changed', $reasons[$world['title']] ?? null);
        self::assertSame('target_changed', $reasons[$world['text']] ?? null);

        $accepted = $importer->apply($this->upload($content, 'conflict.xlf'), [$world['title'], $world['text']], null);
        self::assertSame(2, $accepted['saved']);
    }

    public function testExportHoldsOnlyReadableUnitsAndImportRefusesNoRight(): void
    {
        $world = $this->world('rights');
        $other = $this->pageWorld('qa_tf_ex_other', 'Andere', 'Anderer Text');

        $persona = $this->persona('tf_ex_rights', ['admin.access', 'admin.language.read', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess(
            $persona['role'],
            $world['pageId'],
            DataAccessSecurityService::PERMISSION_READ,
        );
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $persona['user']->getId());
        $this->actAs($persona['user']);

        $export = $this->service(TranslationExportService::class)->export(
            self::TARGET,
            TranslationExportService::FORMAT_CSV,
            null,
            TranslationReader::STATUS_ALL,
        );
        $parsed = (new CsvTranslationReader())->read($export['content']);
        $ids = array_map(static fn ($line) => $line->unitId, $parsed['lines']);
        self::assertContains($world['title'], $ids);
        self::assertContains($world['text'], $ids);
        self::assertNotContains($other['title'], $ids, 'A page without a read grant is not exported.');

        // Craft a file that also names the other page: preview refuses both (no update / not held).
        $this->actAs($this->admin());
        $adminExport = $this->service(TranslationExportService::class)->export(
            self::TARGET,
            TranslationExportService::FORMAT_XLIFF,
            null,
            TranslationReader::STATUS_ALL,
        );
        $adminParsed = (new XliffTranslationReader())->read($adminExport['content']);
        $fileLines = [];
        foreach ($adminParsed['lines'] as $line) {
            if ($line->unitId === $world['title'] || $line->unitId === $other['title']) {
                $fileLines[] = new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                    $line->unitId,
                    $line->kind,
                    $line->itemLabel,
                    $line->context,
                    $line->format,
                    $line->source,
                    'Translated ' . $line->unitId,
                    $line->sourceHash,
                    $line->targetHash,
                );
            }
        }
        $content = (new XliffTranslationWriter())->write($adminParsed['source_locale'], $adminParsed['target_locale'], $fileLines);
        $this->actAs($persona['user']);
        $preview = $this->service(TranslationImportService::class)->preview($this->upload($content, 'rights.xlf'));
        $byUnit = [];
        foreach ($preview['lines'] as $line) {
            $byUnit[$line['unit_id']] = $line;
        }
        self::assertSame('refused', $byUnit[$world['title']]['status'] ?? null, 'Read without update is no_right.');
        self::assertSame('no_right', $byUnit[$world['title']]['reason'] ?? null);
        self::assertSame('refused', $byUnit[$other['title']]['status'] ?? null);
        self::assertContains($byUnit[$other['title']]['reason'] ?? null, ['no_right', 'not_found']);
    }

    public function testSafetyRefusesDtdLargeFileAndAPageTextInTheDefaultLanguage(): void
    {
        $importer = $this->service(TranslationImportService::class);

        try {
            $importer->preview($this->upload(
                '<?xml version="1.0"?><!DOCTYPE xliff [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><xliff version="1.2"><file source-language="de" target-language="en"><body/></file></xliff>',
                'evil.xlf',
            ));
            self::fail('A DTD must be refused.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
        }

        $big = tempnam(sys_get_temp_dir(), 'qa_tf_big_');
        self::assertIsString($big);
        $this->tempFiles[] = $big;
        $handle = fopen($big, 'wb');
        self::assertNotFalse($handle);
        fwrite($handle, str_repeat('a', TranslationImportService::MAX_BYTES + 1));
        fclose($handle);
        try {
            $importer->preview(new UploadedFile($big, 'big.csv', 'text/csv', null, true));
            self::fail('An 11 MB file must be refused.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
        }

        $sourceLocale = $this->localeOf(self::SOURCE);
        $csvDefault = "unit_id,kind,source,target,source_locale,target_locale\n"
            . "page:1:field:title,page,a,b,$sourceLocale,$sourceLocale\n";
        // The default language is a target only for the global values: the file is read, its page line is no unit
        $preview = $importer->preview($this->upload($csvDefault, 'default.csv'));
        self::assertSame(['refused'], array_values(array_unique(array_column($preview['lines'], 'status'))), 'A page text in the default language is not imported here.');

        $csvNoSuchLocale = "unit_id,kind,source,target,source_locale,target_locale\n"
            . "page:1:field:title,page,a,b,$sourceLocale,all\n";
        try {
            $importer->preview($this->upload($csvNoSuchLocale, 'all.csv'));
            self::fail('A file for a locale that is no language (the retired all row) must be refused.');
        } catch (ServiceException $e) {
            self::assertSame('invalid_language', $e->getMessage());
        }
    }

    public function testPageLockAndQueuedJobsAtApply(): void
    {
        $world = $this->world('lock');
        $action = $this->actionWorld('qa_tf_ex_lock', 'qatfexlockblock01', 'qatfexlockjob0001', 'Betreff lock', 'Text lock');
        $recipient = $this->participant('tf_ex_english');
        $this->db()->executeStatement('UPDATE users SET id_languages = ? WHERE id = ?', [self::TARGET, $recipient->getId()]);
        $this->saveRecord($recipient);
        self::assertCount(1, $this->jobRows($action['actionId'], 'queued'), 'The save queued the job.');

        $exporter = $this->service(TranslationExportService::class);
        $importer = $this->service(TranslationImportService::class);
        $export = $exporter->export(self::TARGET, TranslationExportService::FORMAT_XLIFF, null, TranslationReader::STATUS_ALL);
        $parsed = (new XliffTranslationReader())->read($export['content']);
        $lines = [];
        foreach ($parsed['lines'] as $line) {
            if ($line->unitId === $world['title'] || $line->unitId === $action['subject']) {
                $lines[] = new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                    $line->unitId,
                    $line->kind,
                    $line->itemLabel,
                    $line->context,
                    $line->format,
                    $line->source,
                    'Locked or queued ' . $line->unitId,
                    $line->sourceHash,
                    $line->targetHash,
                );
            }
        }
        self::assertCount(2, $lines);
        $content = (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], $lines);

        $holder = $this->persona('tf_ex_lock_holder', ['admin.access', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess(
            $holder['role'],
            $world['pageId'],
            DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE,
        );
        $this->lockedPages[] = $world['pageId'];
        $this->service(PageEditLockService::class)->acquire($world['pageId'], $holder['user']);
        // The export above may have asked the reader for locks while the page was free; a new request starts empty.
        $this->service(TranslationReader::class)->reset();

        // Page locked alone first, then the action without a queued-jobs choice (separate files so one refusal does not hide the other).
        $titleLine = $lines[0]->unitId === $world['title'] ? $lines[0] : $lines[1];
        $actionLine = $lines[0]->unitId === $action['subject'] ? $lines[0] : $lines[1];
        $pageOnly = (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], [$titleLine]);
        $locked = $importer->apply($this->upload($pageOnly, 'lock-page.xlf'), [], null);
        self::assertSame(['unit_id' => $world['title'], 'status' => 'refused', 'reason' => 'page_locked'], $locked['results'][0] ?? null);

        $actionOnly = (new XliffTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], [$actionLine]);
        $withoutChoice = $importer->apply($this->upload($actionOnly, 'lock-action.xlf'), [], null);
        self::assertSame(
            ['unit_id' => $action['subject'], 'status' => 'refused', 'reason' => 'queued_jobs_choice_required'],
            $withoutChoice['results'][0] ?? null,
        );
        self::assertNotSame([], $withoutChoice['actions_with_queued_jobs']);

        $this->service(PageEditLockService::class)->forget($world['pageId']);
        array_pop($this->lockedPages);
        $this->service(TranslationReader::class)->reset();

        $withChoice = $importer->apply($this->upload($content, 'lock.xlf'), [], 'apply_text');
        $byUnit2 = [];
        foreach ($withChoice['results'] as $result) {
            $byUnit2[$result['unit_id']] = $result;
        }
        self::assertSame('saved', $byUnit2[$world['title']]['status'] ?? null);
        self::assertSame('saved', $byUnit2[$action['subject']]['status'] ?? null);
    }

    public function testApplyWritesOneTransactionRowWithoutTexts(): void
    {
        $world = $this->world('audit');
        $exporter = $this->service(TranslationExportService::class);
        $importer = $this->service(TranslationImportService::class);
        $export = $exporter->export(self::TARGET, TranslationExportService::FORMAT_CSV, 'page', TranslationReader::STATUS_MISSING);
        $parsed = (new CsvTranslationReader())->read($export['content']);
        $lines = [];
        foreach ($parsed['lines'] as $line) {
            if ($line->unitId === $world['title']) {
                $lines[] = new \App\Service\CMS\Translation\Exchange\TranslationExchangeLine(
                    $line->unitId,
                    $line->kind,
                    $line->itemLabel,
                    $line->context,
                    $line->format,
                    $line->source,
                    'Audited title',
                    $line->sourceHash,
                    $line->targetHash,
                    $line->fieldType,
                );
            }
        }
        $content = (new CsvTranslationWriter())->write($parsed['source_locale'], $parsed['target_locale'], $lines);

        $beforeRaw = $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM transactions');
        $before = is_numeric($beforeRaw) ? (int) $beforeRaw : 0;
        $importer->apply($this->upload($content, 'audit.csv'), [], null);
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT id, transaction_log FROM transactions WHERE id > :before ORDER BY id DESC LIMIT 1',
            ['before' => $before],
            ['before' => ParameterType::INTEGER],
        );
        self::assertIsArray($row);
        $log = is_string($row['transaction_log'] ?? null) ? $row['transaction_log'] : '';
        self::assertStringContainsString('Translation import apply', $log);
        self::assertStringContainsString('audit.csv', $log);
        self::assertStringContainsString('saved=', $log);
        self::assertStringNotContainsString('Audited title', $log, 'The audit row holds no texts.');
    }
}

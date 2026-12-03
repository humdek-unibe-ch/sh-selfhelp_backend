<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Service\CMS\Translation;

use App\Service\CMS\Translation\Exchange\TranslationExportService;
use App\Service\CMS\Translation\Exchange\XliffTranslationReader;
use App\Service\CMS\Translation\TranslationReader;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaKernelTestCase;

final class XliffExportWellFormedTest extends QaKernelTestCase
{
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useGermanAsSource();
        $this->actAs($this->admin());
    }

    protected function tearDown(): void
    {
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    public function testFullExportIsWellFormedXml(): void
    {
        $this->pageWorld('qa_tf_wf_page', 'Titel wf', 'Hallo wf');
        $export = $this->service(TranslationExportService::class)->export(
            self::TARGET,
            TranslationExportService::FORMAT_XLIFF,
            'page',
            TranslationReader::STATUS_ALL,
        );
        $xml = $export['content'];
        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $ok = @$doc->loadXML($xml);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($ok !== true) {
            $msg = '';
            foreach ($errors as $err) {
                $msg .= "line {$err->line} col {$err->column}: {$err->message}";
            }
            $lines = explode("\n", $xml);
            foreach ($errors as $err) {
                $i = $err->line - 1;
                if (isset($lines[$i])) {
                    $msg .= "CONTEXT: " . $lines[$i] . "\n";
                }
            }
            self::fail($msg);
        }
        $parsed = (new XliffTranslationReader())->read($xml);
        self::assertNotSame('', $parsed['source_locale']);
    }
}

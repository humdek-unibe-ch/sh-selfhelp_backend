<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Translation\Exchange;

use App\Service\CMS\Translation\Exchange\InlineMarkup;
use App\Service\CMS\Translation\Exchange\TranslationExchangeLine;
use App\Service\CMS\Translation\Exchange\XliffTranslationReader;
use App\Service\CMS\Translation\Exchange\XliffTranslationWriter;
use PHPUnit\Framework\TestCase;

final class XliffDebugTest extends TestCase
{
    public function testVariousHtmlSourcesProduceWellFormedXliff(): void
    {
        $samples = [
            'plain' => 'Hallo',
            'nbsp' => '<p>A&nbsp;B &amp; C</p>',
            'var' => '<p>Hi <strong>{{user.name}}</strong></p>',
            'link' => '<p><a href="https://example.test?a=1&amp;b=2" target="_blank">Go</a></p>',
            'crlf' => "Line one\r\nLine two\r\n",
            'context' => 'page › section › Text',
            'style' => '<p><span style="color: #111111; font-family: Arial;">Hi</span></p>',
            'single' => '<p class="single-line-paragraph">Last Name</p>',
        ];
        foreach ($samples as $name => $html) {
            $line = new TranslationExchangeLine(
                'page:1:section:2:text',
                'page',
                'home',
                $name === 'context' ? $html : 'ctx › x',
                'text',
                $html,
                $html,
                hash('sha256', $html),
                hash('sha256', $html),
                'textarea',
            );
            $xml = (new XliffTranslationWriter())->write('de-CH', 'en-GB', [$line]);
            try {
                (new XliffTranslationReader())->read($xml);
            } catch (\Throwable $e) {
                self::fail($name . ': ' . $e->getMessage() . "\n" . $xml);
            }
            self::assertNotSame('', $xml, $name);
        }
    }
}

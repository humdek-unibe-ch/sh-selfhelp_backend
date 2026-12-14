<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Admin;

use App\Service\CMS\Admin\PageBundleReader;
use App\Service\CMS\Admin\StyleSchemaService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A section of a 3.0 bundle carries its properties as `properties: {field: value}`. The import reads a property the way
 * it will store it: a property that is in the bundle keeps its own value (an empty one included), and a property the
 * bundle leaves out takes the style default, because the export leaves out whatever equals the default.
 */
final class PageExportImportReadBundlePropertyFieldTest extends TestCase
{
    public function testReadsThePropertyOfTheBundle(): void
    {
        $filter = $this->read([
            'properties' => ['filter' => 'AND record_id = {{route.record_id}}'],
        ], 'filter');

        self::assertSame('AND record_id = {{route.record_id}}', $filter);
    }

    public function testAPropertyThatIsInTheBundleKeepsItsEmptyValue(): void
    {
        self::assertSame('', $this->read(['properties' => ['filter' => '']], 'filter'), 'An empty value is not "left out".');
    }

    public function testAPropertyTheBundleLeavesOutTakesTheStyleDefault(): void
    {
        self::assertSame('AND default = 1', $this->read(['properties' => []], 'filter'));
        self::assertSame('AND default = 1', $this->read([], 'filter'));
    }

    public function testAListOrAnObjectIsReadAsTheTextTheStoreKeeps(): void
    {
        $columns = $this->read([
            'properties' => ['filter' => [['field' => 'title']]],
        ], 'filter');

        self::assertSame('[{"field":"title"}]', $columns);
    }

    public function testANumberAndABooleanAreReadAsText(): void
    {
        self::assertSame('7', $this->read(['properties' => ['filter' => 7]], 'filter'));
        self::assertSame('1', $this->read(['properties' => ['filter' => true]], 'filter'));
        self::assertSame('0', $this->read(['properties' => ['filter' => false]], 'filter'));
    }

    public function testAPropertyWithoutADefaultReadsAsEmpty(): void
    {
        self::assertSame('', $this->read([], 'other'));
    }

    /**
     * @param array<string, mixed> $section
     */
    private function read(array $section, string $fieldName): string
    {
        $schema = $this->createStub(StyleSchemaService::class);
        $schema->method('getDefaultValuesByStyleName')->willReturn(['entry-table' => ['filter' => 'AND default = 1']]);
        $reader = new PageBundleReader($this->createStub(EntityManagerInterface::class), $schema);

        return $reader->readBundlePropertyFieldOrDefault($section, 'entry-table', $fieldName);
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\DataQuery;

use App\Service\CMS\DataQuery\DataConfigValidator;
use PHPUnit\Framework\TestCase;

final class DataConfigValidatorTest extends TestCase
{
    private DataConfigValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new DataConfigValidator();
    }

    public function testValidEntryHasNoProblem(): void
    {
        self::assertSame([], $this->validator->problems([$this->validEntry()]));
    }

    public function testStringFilterIsRefused(): void
    {
        $entry = $this->validEntry();
        $entry['filter'] = "AND status = 'draft'";
        self::assertSame(
            [['code' => DataConfigValidator::CODE_FILTER_TEXT, 'path' => '[0].filter']],
            $this->validator->problems([$entry]),
        );
    }

    public function testMissingLimitForAllIsRefused(): void
    {
        $entry = $this->validEntry();
        unset($entry['limit']);
        self::assertSame(
            [['code' => DataConfigValidator::CODE_LIMIT_REQUIRED, 'path' => '[0].limit']],
            $this->validator->problems([$entry]),
        );
    }

    public function testMissingSortForAllIsRefused(): void
    {
        $entry = $this->validEntry();
        unset($entry['sort']);
        self::assertSame(
            [['code' => DataConfigValidator::CODE_SORT_REQUIRED, 'path' => '[0].sort']],
            $this->validator->problems([$entry]),
        );
    }

    public function testJsonWithLimitZeroIsRefused(): void
    {
        $entry = $this->validEntry();
        $entry['retrieve'] = 'JSON';
        $entry['limit'] = 0;
        self::assertSame(
            [['code' => DataConfigValidator::CODE_LIMIT, 'path' => '[0].limit']],
            $this->validator->problems([$entry]),
        );
    }

    public function testLimitAbove1000IsRefused(): void
    {
        $entry = $this->validEntry();
        $entry['limit'] = 1001;
        self::assertSame(
            [['code' => DataConfigValidator::CODE_LIMIT, 'path' => '[0].limit']],
            $this->validator->problems([$entry]),
        );
    }

    public function testUnknownKeyIsRefused(): void
    {
        $entry = $this->validEntry();
        $entry['order'] = 'desc';
        self::assertSame(
            [['code' => DataConfigValidator::CODE_UNKNOWN_KEY, 'path' => '[0].order']],
            $this->validator->problems([$entry]),
        );
    }

    public function testFourSortItemsAreRefused(): void
    {
        $entry = $this->validEntry();
        $entry['sort'] = [
            ['column' => 'event_date', 'direction' => 'desc'],
            ['column' => 'status', 'direction' => 'asc'],
            ['column' => 'entry_date', 'direction' => 'desc'],
            ['column' => 'record_id', 'direction' => 'asc'],
        ];
        self::assertSame(
            [['code' => DataConfigValidator::CODE_SORT_INVALID, 'path' => '[0].sort']],
            $this->validator->problems([$entry]),
        );
    }

    public function testUnknownTimeRangeIsRefused(): void
    {
        $entry = $this->validEntry();
        $entry['time_range'] = 'last_decade';
        self::assertSame(
            [['code' => DataConfigValidator::CODE_TIME_RANGE, 'path' => '[0].time_range']],
            $this->validator->problems([$entry]),
        );
    }

    public function testFilterOfSixteenNodesIsRefused(): void
    {
        $children = [];
        for ($i = 0; $i < 16; ++$i) {
            $children[] = ['column' => 'status', 'operator' => 'eq', 'value' => 'n' . $i];
        }
        $entry = $this->validEntry();
        $entry['filter'] = ['mode' => 'and', 'children' => $children];
        self::assertSame(
            [['code' => DataConfigValidator::CODE_FILTER_INVALID, 'path' => '[0].filter']],
            $this->validator->problems([$entry]),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validEntry(): array
    {
        return [
            'scope' => 'news',
            'table' => 31,
            'retrieve' => 'all',
            'current_user' => false,
            'filter' => [
                'mode' => 'and',
                'children' => [
                    ['column' => 'status', 'operator' => 'eq', 'value' => 'published'],
                    ['column' => 'event_date', 'operator' => 'gte', 'value' => '{{route.from}}', 'type' => 'date'],
                ],
            ],
            'time_range' => 'last_week',
            'sort' => [['column' => 'event_date', 'direction' => 'desc']],
            'limit' => 20,
            'all_fields' => false,
            'fields' => [['field_name' => 'title', 'field_holder' => 'news_title', 'not_found_text' => '']],
            'map_fields' => [],
        ];
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Action;

use App\Entity\DataRow;
use App\Entity\DataTable;
use App\Repository\UserRepository;
use App\Service\Action\ActionContextBuilderService;
use PHPUnit\Framework\TestCase;

/**
 * Unit test for the trigger-context normalizer.
 */
final class ActionContextBuilderServiceTest extends TestCase
{
    private const RECORD_PUBLIC = '22222222-2222-4222-8222-222222222222';
    private const USER_PUBLIC = '11111111-1111-4111-8111-111111111111';

    public function testBuildInjectsRecordIdUserIdAndTriggerTypeIntoSubmittedValues(): void
    {
        $dataRow = $this->createStub(DataRow::class);
        $dataRow->method('getPublicId')->willReturn(self::RECORD_PUBLIC);
        $dataTable = $this->createStub(DataTable::class);

        $context = $this->builder()->build(
            $dataTable,
            $dataRow,
            ['qa_answer' => 'value'],
            'finished',
            42,
            'by_user',
        );

        self::assertSame('value', $context->submittedValues['qa_answer']);
        self::assertSame(self::RECORD_PUBLIC, $context->submittedValues['record_id']);
        self::assertSame(self::USER_PUBLIC, $context->submittedValues['id_users']);
        self::assertSame('finished', $context->submittedValues['trigger_type']);
        self::assertSame('finished', $context->triggerType);
        self::assertSame(42, $context->userId);
        self::assertSame('by_user', $context->transactionBy);
        self::assertNull($context->recordRef);
    }

    public function testBuildPassesRecordRefThrough(): void
    {
        $dataRow = $this->createStub(DataRow::class);
        $dataRow->method('getPublicId')->willReturn(self::RECORD_PUBLIC);

        $context = $this->builder()->build(
            $this->createStub(DataTable::class),
            $dataRow,
            [],
            'finished',
            1,
            'by_user',
            'record:9@v2',
        );

        self::assertSame('record:9@v2', $context->recordRef);
    }

    public function testBuildKeepsNullUserIdInNormalizedValues(): void
    {
        $dataRow = $this->createStub(DataRow::class);
        $dataRow->method('getPublicId')->willReturn(self::RECORD_PUBLIC);

        $context = $this->builder()->build(
            $this->createStub(DataTable::class),
            $dataRow,
            [],
            'deleted',
            null,
            'by_system',
        );

        self::assertArrayHasKey('id_users', $context->submittedValues);
        self::assertNull($context->submittedValues['id_users']);
        self::assertSame(self::RECORD_PUBLIC, $context->submittedValues['record_id']);
    }

    private function builder(): ActionContextBuilderService
    {
        $users = $this->createStub(UserRepository::class);
        $users->method('findPublicIdById')->willReturn(self::USER_PUBLIC);

        return new ActionContextBuilderService($users);
    }
}

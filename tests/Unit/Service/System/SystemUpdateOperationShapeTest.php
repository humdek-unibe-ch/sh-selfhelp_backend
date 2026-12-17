<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\System;

use App\Entity\System\SystemUpdateOperation;
use PHPUnit\Framework\TestCase;

/**
 * The stored shape of an update operation has one reading: it names its kind when it is created (nothing infers
 * `core`), and its lifecycle has the statuses the CMS and the manager write, no others (`approved` and `running` are
 * not among them).
 */
final class SystemUpdateOperationShapeTest extends TestCase
{
    public function testAnOperationKeepsTheKindItWasCreatedWith(): void
    {
        foreach (SystemUpdateOperation::KINDS as $kind) {
            self::assertSame($kind, (new SystemUpdateOperation('inst-1', 'op-1', '0.2.0', $kind, new \DateTimeImmutable('now')))->getKind());
        }
    }

    public function testAnOperationWithoutAKnownKindIsRefusedNotTurnedIntoCore(): void
    {
        foreach (['', 'full', 'Core', 'mobile_preview'] as $kind) {
            try {
                new SystemUpdateOperation('inst-1', 'op-1', '0.2.0', $kind, new \DateTimeImmutable('now'));
                self::fail(sprintf('The kind "%s" must be refused.', $kind));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('needs a kind', $e->getMessage());
            }
        }
    }

    public function testTheLifecycleHasNoApprovedOrRunningStatus(): void
    {
        $statuses = [];
        foreach ((new \ReflectionClass(SystemUpdateOperation::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'STATUS_') && is_string($value)) {
                $statuses[] = $value;
            }
        }
        sort($statuses);

        $expected = [
            'accepted', 'backup_running', 'failed', 'health_check_running', 'migration_running', 'preflight_failed',
            'preflight_running', 'rejected', 'requested', 'rollback_failed', 'rollback_running', 'rolled_back',
            'succeeded', 'update_running',
        ];
        self::assertSame($expected, $statuses);
    }

    public function testTheStatusResponseSchemaListsTheStatusesOfTheEntityAndIdle(): void
    {
        $schema = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/config/schemas/api/v1/responses/admin/update_status.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);
        $properties = $schema['properties'] ?? null;
        self::assertIsArray($properties);
        $data = $properties['data'] ?? null;
        self::assertIsArray($data);
        $dataProperties = $data['properties'] ?? null;
        self::assertIsArray($dataProperties);
        $status = $dataProperties['status'] ?? null;
        self::assertIsArray($status);
        $listed = $status['enum'] ?? null;
        self::assertIsArray($listed);
        sort($listed);

        $expected = [];
        foreach ((new \ReflectionClass(SystemUpdateOperation::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'STATUS_') && is_string($value)) {
                $expected[] = $value;
            }
        }
        $expected[] = 'idle';
        sort($expected);

        self::assertSame($expected, $listed, 'The response schema and the entity name the same statuses.');
    }
}

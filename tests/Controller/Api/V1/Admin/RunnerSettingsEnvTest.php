<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Tests\Support\QaWebTestCase;

/**
 * Scheduler timings are env only (D316, P4-A2).
 */
final class RunnerSettingsEnvTest extends QaWebTestCase
{
    private const BASE = '/cms-api/v1/admin/scheduled-jobs/runner';

    public function testIntervalIsRefused(): void
    {
        $envelope = $this->jsonRequest(
            'PUT',
            self::BASE . '/settings',
            ['interval_seconds' => 120],
            $this->loginAsQaAdmin(),
        );
        $this->assertEnvelope400($envelope);
        self::assertSame('request_invalid', $envelope['error'] ?? null);
    }

    public function testStatusShowsEnvTimings(): void
    {
        $data = $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', self::BASE . '/status', null, $this->loginAsQaAdmin()),
        );
        self::assertIsArray($data['settings']);
        self::assertSame(60, $data['settings']['tick_seconds']);
        self::assertSame(4, $data['settings']['concurrency']);
        self::assertSame(50, $data['settings']['limit_per_run']);
    }
}

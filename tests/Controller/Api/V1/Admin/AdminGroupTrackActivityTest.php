<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\Revision\Kind\GroupRevisionAdapter;
use App\Service\Revision\RevisionChangeRow;
use App\Service\Revision\RevisionJournal;
use App\Tests\Support\QaWebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * A group saved with `track_activity` returns it and its history shows the part (P7-A7).
 */
final class AdminGroupTrackActivityTest extends QaWebTestCase
{
    public function testFlagRoundTripAndHistory(): void
    {
        $admin = $this->loginAsQaAdmin();
        $created = $this->assertEnvelopeSuccess(
            $this->jsonRequest('POST', '/cms-api/v1/admin/groups', [
                'name' => 'qa_activity_track_group',
                'description' => 'QA track activity',
            ], $admin),
            Response::HTTP_CREATED,
        );
        $groupId = self::coerceInt($created['id'] ?? null);

        $updated = $this->assertEnvelopeSuccess(
            $this->jsonRequest('PUT', '/cms-api/v1/admin/groups/' . $groupId, [
                'track_activity' => true,
            ], $admin),
        );
        self::assertTrue($updated['track_activity'] ?? null);

        $got = $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', '/cms-api/v1/admin/groups/' . $groupId, null, $admin),
        );
        self::assertTrue($got['track_activity'] ?? null);

        $history = $this->assertEnvelopeSuccess(
            $this->jsonRequest('GET', '/cms-api/v1/admin/groups/' . $groupId . '/history', null, $admin),
        );
        $version = self::coerceInt($history['current_version'] ?? 0);
        $paths = array_map(
            static fn (RevisionChangeRow $row): string => $row->path,
            $this->service(RevisionJournal::class)->changes(GroupRevisionAdapter::KIND, $groupId, $version),
        );
        self::assertContains('track_activity', $paths);
    }
}

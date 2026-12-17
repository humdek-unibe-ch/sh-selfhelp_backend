<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Auth;

use App\Service\Mercure\MercureTopicResolver;
use App\Tests\Support\QaWebTestCase;

/**
 * `GET /auth/events` lists every granted topic with the event names it carries (P6-A6, D318).
 */
final class AuthEventsTopicsTest extends QaWebTestCase
{
    private const URI = '/cms-api/v1/auth/events';

    public function testPluginAdminTopics(): void
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::URI, null, $this->loginAsQaAdmin()));

        $stateTopic = $this->service(MercureTopicResolver::class)->pluginAdminStateTopic();
        $topics = $data['topics'] ?? [];
        self::assertIsArray($topics);
        $entry = null;
        foreach ($topics as $row) {
            if (is_array($row) && ($row['topic'] ?? null) === $stateTopic) {
                $entry = $row;
                break;
            }
        }

        self::assertIsArray($entry, 'A plugin admin is granted the plugin state topic.');
        self::assertSame(['plugin-state', 'plugin-operation-progress'], $entry['events'] ?? null);
    }
}

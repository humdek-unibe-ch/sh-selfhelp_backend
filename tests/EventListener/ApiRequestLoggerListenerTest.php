<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Service\CMS\Frontend\PageService;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;

/**
 * An API call that throws is logged once (P4-A5).
 */
final class ApiRequestLoggerListenerTest extends QaWebTestCase
{
    public function testAnExceptionIsLoggedOnce(): void
    {
        $path = '/cms-api/v1/pages/by-keyword/qa-log-once';
        $token = $this->loginAsQaUser();
        $this->client->disableReboot();

        $double = $this->getMockBuilder(PageService::class)->disableOriginalConstructor()->onlyMethods(['getPageByKeyword'])->getMock();
        $double->expects(self::once())->method('getPageByKeyword')->willThrowException(new \RuntimeException('qa_log_once'));
        self::getContainer()->set(PageService::class, $double);

        $this->jsonRequest('GET', $path, null, $token);

        /** @var Connection $db */
        $db = self::getContainer()->get(Connection::class);
        $count = self::coerceInt($db->fetchOne('SELECT COUNT(*) FROM api_request_logs WHERE path = :path', ['path' => $path]));
        self::assertSame(1, $count);
    }
}

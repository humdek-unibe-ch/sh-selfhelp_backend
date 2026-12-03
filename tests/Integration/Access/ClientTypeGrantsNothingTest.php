<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Access;

use App\Service\CMS\Admin\PageVersionService;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

#[Group('security')]
final class ClientTypeGrantsNothingTest extends QaWebTestCase
{
    public function testClientPlatformGrantsNoPageAccess(): void
    {
        $keyword = 'qa_client_type_acl';
        $admin = $this->loginAsQaAdmin();
        $created = $this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => $keyword,
            'pageAccessTypeCode' => LookupService::PAGE_ACCESS_TYPES_MOBILE_AND_WEB,
            'openAccess' => false,
            'url' => '/qa-client-type-acl',
            'surface' => 'public',
        ], $admin);
        $page = $this->assertEnvelopeSuccess($created, Response::HTTP_CREATED);
        $pageId = $page['id'] ?? null;
        self::assertIsInt($pageId);

        $this->service(PageVersionService::class)->publishAsSystem($pageId, 'qa_client_type_acl');
        $path = '/cms-api/v1/pages/resolve?path=/qa-client-type-acl';
        $denied = $this->loginAsQaGuest();

        foreach (['web', 'mobile'] as $type) {
            $headers = ['HTTP_X_CLIENT_TYPE' => $type, 'HTTP_X_CLIENT_VERSION' => '0.2.0'];
            $this->assertEnvelope404($this->jsonRequest('GET', $path, extraHeaders: $headers));
            $this->assertEnvelope404($this->jsonRequest('GET', $path, token: $denied, extraHeaders: $headers));
            $this->assertEnvelopeSuccess($this->jsonRequest('GET', $path, token: $admin, extraHeaders: $headers));
        }
    }
}

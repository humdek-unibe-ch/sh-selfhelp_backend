<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Service\Core\ApiResponseFormatter;
use App\Tests\Support\AssetFixtures;
use App\Tests\Support\QaWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * F256: a PHP array query/body shape such as `role_ids[]=23` must be 400
 * `request_invalid`, not a 500 from Symfony's InputBag.
 */
final class AdminAssetRoleIdsShapeTest extends QaWebTestCase
{
    public function testRoleIdsAsAnArrayIs400(): void
    {
        $token = $this->loginAsQaAdmin();
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_asset');
        file_put_contents($path, AssetFixtures::png('qa-shape'));

        $this->client->request(
            'POST',
            '/cms-api/v1/admin/assets',
            ['role_ids' => ['23']],
            ['file' => new UploadedFile($path, 'qa-role-ids-shape.png', null, null, true)],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        );

        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        $envelope = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        self::assertSame(ApiResponseFormatter::ERROR_REQUEST_INVALID, $envelope['error'] ?? null);
    }
}

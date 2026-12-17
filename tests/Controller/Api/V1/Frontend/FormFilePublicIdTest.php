<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Section;
use App\Service\Core\PublicId;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Form file routes address a record by its public id (D313).
 */
#[PhpUnitGroup('form-list')]
#[PhpUnitGroup('security')]
final class FormFilePublicIdTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    private const BODY = "public file bytes\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testFileByPublicId(): void
    {
        $w = $this->fileRecord('qa_fpid_ok');
        $this->client->request(
            'GET',
            sprintf('/cms-api/v1/forms/files/%s/%s',  $w['publicId'], $w['field']),
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $w['token']],
        );
        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::BODY, (string) $this->client->getInternalResponse()->getContent());
    }

    public function testFileByIntegerIs404(): void
    {
        $w = $this->fileRecord('qa_fpid_int');
        $this->client->request(
            'GET',
            sprintf('/cms-api/v1/forms/files/%s/%s',  $w['internalId'], $w['field']),
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $w['token']],
        );
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString(trim(self::BODY), (string) $this->client->getInternalResponse()->getContent());
    }

    /**
     * @return array{token: string, publicId: string, internalId: int, field: string}
     */
    private function fileRecord(string $prefix): array
    {
        [$page, $list, , $form, $keys] = $this->declaredList(
            $prefix,
            [
                'title' => ['style' => 'text-input'],
                'doc' => ['style' => 'file-input'],
            ],
            [],
            false,
        );
        $docInput = $this->em->getRepository(Section::class)->findOneBy(['name' => $prefix . '_in_doc']);
        self::assertInstanceOf(Section::class, $docInput);
        $this->pages->setSectionField($docInput, 'files_public', '1');
        $this->uploadsOf((int) $form->getId());

        $token = $this->loginAsQaUser();
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_fpid_');
        file_put_contents($path, self::BODY);
        $this->client->request(
            'POST',
            '/cms-api/v1/forms/submit',
            ['page_id' => (string) $page->getId(), 'section_id' => (string) $form->getId(), 'title' => 'Photo'],
            ['doc' => new UploadedFile($path, 'shot.txt', 'text/plain', null, true)],
            ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_Authorization' => 'Bearer ' . $token],
        );
        $created = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        $publicId = $created['record_id'] ?? null;
        self::assertIsString($publicId);
        self::assertTrue(PublicId::isValid($publicId));
        $internalId = self::coerceInt($this->db->fetchOne('SELECT id FROM data_rows WHERE public_id = :p', ['p' => $publicId]));

        unset($list, $page);
        return [
            'token' => $token,
            'publicId' => $publicId,
            'internalId' => $internalId,
            'field' => $keys['doc'],
        ];
    }
}

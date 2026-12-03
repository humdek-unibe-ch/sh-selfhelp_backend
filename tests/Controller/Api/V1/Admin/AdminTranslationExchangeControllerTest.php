<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Service\CMS\Translation\Exchange\TranslationExportService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The export and import routes of the Translations screen (contracts C11 and C12): permissions, schema and a small
 * round trip through the HTTP layer.
 */
#[Group('security')]
final class AdminTranslationExchangeControllerTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithActionPlanning;
    use InteractsWithTranslations;
    use PermissionMatrixProvider;

    private const BASE = '/cms-api/v1/admin/translations';
    private const MARK = 'qa-tf-http-ex';

    protected EntityManagerInterface $em;

    /** @var list<string> */
    private array $tempFiles = [];

    protected int $jobsAtStart = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->jobsAtStart = self::coerceInt($this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM scheduled_jobs'));
        $this->useGermanAsSource();
        $this->actAs($this->admin());
        $this->translationPages();
        $this->participant('tf_http_ex_warm');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    private function upload(string $contents, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'qa_tf_http_ex_');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    public function testTheMatrixOfTheThreeRoutesIsAdminOnlyAndAnonymousIsRefused(): void
    {
        $this->pageWorld('qa_tf_http_ex_matrix', 'Titel ' . self::MARK, 'Hallo ' . self::MARK);

        // Export answers a file, not the JSON envelope: check the status code, then the negative matrix.
        $this->client->request(
            'GET',
            self::BASE . '/export?language_id=' . self::TARGET . '&format=csv&status=all',
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $this->loginAsQaAdmin()],
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertForbiddenForNonAdmins('GET', self::BASE . '/export?language_id=' . self::TARGET . '&format=csv&status=all');
        $anonymous = $this->jsonRequest('GET', self::BASE . '/export?language_id=' . self::TARGET . '&format=csv&status=all', null, null);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $anonymous['status'] ?? null);

        // Preview and apply without a file are 400 for an admin (the file is required); non-admins stay 403.
        $this->assertAdminOnlyMatrix('POST', self::BASE . '/import/preview', null, Response::HTTP_BAD_REQUEST);
        $this->assertAdminOnlyMatrix('POST', self::BASE . '/import/apply', null, Response::HTTP_BAD_REQUEST);
    }

    public function testExportDownloadAndImportPreviewApplyThroughHttp(): void
    {
        $world = $this->pageWorld('qa_tf_http_ex_round', 'Titel ' . self::MARK . ' round', 'Hallo ' . self::MARK . ' round');
        $token = $this->loginAsQaAdmin();

        $this->client->request(
            'GET',
            self::BASE . '/export?language_id=' . self::TARGET . '&format=xliff&kind=page&status=all',
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('attachment; filename="translations-', (string) $response->headers->get('Content-Disposition'));
        $xml = (string) $response->getContent();
        self::assertStringContainsString($world['title'], $xml);
        self::assertStringContainsString('xmlns:sh="urn:selfhelp:xliff:1"', $xml);

        // Fixture has no stored targets yet: filling one empty target must be `new` (exactly one).
        $xml = preg_replace(
            '/(<trans-unit id="' . preg_quote($world['text'], '/') . '"[^>]*>.*?<target[^>]*>)(.*?)(<\/target>)/s',
            '${1}Hello HTTP${3}',
            $xml,
            1,
        );
        self::assertIsString($xml);
        self::assertStringContainsString('Hello HTTP', $xml);

        $this->client->request(
            'POST',
            self::BASE . '/import/preview',
            [],
            ['file' => $this->upload($xml, 'round.xlf')],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        $preview = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        $this->assertLastResponseMatchesSchema('responses/admin/translations/import_preview');
        self::assertSame(self::TARGET, $preview['language_id']);
        self::assertSame(TranslationExportService::FORMAT_XLIFF, $preview['format']);
        $counts = self::asArray($preview['counts'] ?? null);
        // Fixture fills one empty target → exactly one `new`. Other `changed` lines can appear from fixture
        // mail HTML whose CRLF becomes LF through XLIFF; they are not this test's edit.
        self::assertSame(1, self::coerceInt($counts['new'] ?? null), 'Fixture fills one empty target → status new');
        $newLines = [];
        foreach (self::asArray($preview['lines'] ?? null) as $rawLine) {
            $line = self::asArray($rawLine);
            if (($line['status'] ?? null) === 'new') {
                $newLines[] = $line;
            }
        }
        self::assertCount(1, $newLines);
        self::assertSame($world['text'], $newLines[0]['unit_id'] ?? null);
        self::assertSame('Hello HTTP', $newLines[0]['new_target'] ?? null);

        $this->client->request(
            'POST',
            self::BASE . '/import/apply',
            ['accept' => '[]'],
            ['file' => $this->upload($xml, 'round.xlf')],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        $apply = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        $this->assertLastResponseMatchesSchema('responses/admin/translations/save_result');
        $savedUnits = [];
        foreach (self::asArray($apply['results'] ?? null) as $rawResult) {
            $result = self::asArray($rawResult);
            if (($result['status'] ?? null) === 'saved') {
                $savedUnits[] = $result['unit_id'] ?? null;
            }
        }
        self::assertContains($world['text'], $savedUnits, 'The fixture unit must be saved');
        self::assertGreaterThanOrEqual(1, self::coerceInt($apply['saved'] ?? null));
    }

    public function testLanguageReadPersonaMayExportAndPreviewButNotApply(): void
    {
        $this->pageWorld('qa_tf_http_ex_lang', 'Titel ' . self::MARK . ' lang', 'Hallo ' . self::MARK . ' lang');
        $token = $this->loginAs(QaBaselineFixture::readPersonaEmail('admin.language.read'));

        $this->client->request(
            'GET',
            self::BASE . '/export?language_id=' . self::TARGET . '&format=csv&status=all',
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), 'admin.language.read may export (an empty or narrow file).');

        $csv = "unit_id,kind,source,target,source_locale,target_locale\npage:1:field:title,page,a,b,de,en\n";
        $this->client->request(
            'POST',
            self::BASE . '/import/preview',
            [],
            ['file' => $this->upload($csv, 'empty.csv')],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        // Preview may 400 on invalid language of the crafted file, but the route itself must not be 403.
        self::assertNotSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertNotSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());

        $this->client->request(
            'POST',
            self::BASE . '/import/apply',
            ['accept' => '[]'],
            ['file' => $this->upload($csv, 'empty.csv')],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), 'admin.language.read alone may not apply.');
    }
}

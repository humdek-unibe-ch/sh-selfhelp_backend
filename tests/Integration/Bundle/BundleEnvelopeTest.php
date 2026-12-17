<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Bundle;

use App\Entity\Field;
use App\Entity\Style;
use App\Service\CMS\Admin\BundleEnvelope;
use App\Tests\Support\AssetFixtures;
use App\Tests\Support\QaWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The envelope of a page bundle, a section bundle, a menu bundle and an asset bundle (F510, P1-A17, P2-A7).
 *
 * An export carries `format` (`tpfwb/page-bundle`, `tpfwb/section-bundle`, `tpfwb/navigation-bundle`,
 * `tpfwb/asset-bundle`) and `version` `3.0`. An import reads that one shape and refuses everything else before it
 * writes: a bundle of another version (`400 bundle_version`), a bundle of another kind and a bare list of sections
 * (`400 bundle_format`), a reference no one can resolve (`400 bundle_reference`). After every refusal the counts of
 * `pages`, `sections`, `texts`, `navigation_menu_items` and `assets` are what they were. The action bundle has its own
 * test ({@see ActionBundleTest}).
 *
 * The data is qa_-prefixed; DAMA rolls every test back.
 */
#[Group('integration')]
final class BundleEnvelopeTest extends QaWebTestCase
{
    private const PAGE = 'qa_bundle_envelope_page';
    private const BASE = '/cms-api/v1/admin/pages';
    private const OPTIONS = ['keywordPrefix' => 'qa_be_import_', 'routePrefix' => '/qa-be-import'];
    private const GERMAN = 1;

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    public function testAnExportOfPagesIsAPageBundleOfVersion3(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);

        $bundle = $this->exportPages($world['page'], $admin);

        self::assertSame('tpfwb/page-bundle', $bundle['format'] ?? null);
        self::assertSame('3.0', $bundle['version'] ?? null);
        self::assertNotSame([], $this->asList($bundle['pages'] ?? null), 'The export carries the page.');
    }

    public function testAnExportOfSectionsIsASectionBundleOfVersion3(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);

        $bundle = $this->exportSections($world['page'], $admin);

        self::assertSame('tpfwb/section-bundle', $bundle['format'] ?? null);
        self::assertSame('3.0', $bundle['version'] ?? null);
        self::assertNotSame([], $this->asList($bundle['sections'] ?? null), 'The export carries the section.');
    }

    public function testTheExportedBundlesAreImportedAsTheyAre(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $pages = $this->exportPages($world['page'], $admin);
        $sections = $this->exportSections($world['page'], $admin);
        $before = $this->counts();

        $imported = $this->jsonRequest('POST', self::BASE . '/import', ['bundle' => $pages, 'options' => self::OPTIONS], $admin);
        self::assertSame(201, $imported['status'] ?? null, (string) json_encode($imported['data'] ?? $imported));
        $afterPages = $this->counts();
        self::assertSame($before['pages'] + 1, $afterPages['pages'], 'The page bundle creates its page.');
        self::assertGreaterThan($before['texts'], $afterPages['texts'], 'The bundle brings its texts.');

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', sprintf('%s/%d/sections/import', self::BASE, $world['page']), $sections, $admin));
        self::assertGreaterThan($afterPages['sections'], $this->counts()['sections'], 'The section bundle creates its sections.');
    }

    #[TestDox('A page bundle of version 2.0 answers 400 bundle_version, on the import and on the validation, and creates nothing')]
    public function testAPageBundleOfVersion2AnswersBundleVersion(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $bundle = ['version' => '2.0'] + $this->exportPages($world['page'], $admin);
        $before = $this->counts();

        foreach (['/import', '/import/validate'] as $route) {
            $answer = $this->jsonRequest('POST', self::BASE . $route, ['bundle' => $bundle, 'options' => self::OPTIONS], $admin);

            $this->assertRefusal($answer, 'bundle_version');
            self::assertSame('3.0', $this->asArray($answer['data'] ?? null)['expected'] ?? null);
            self::assertSame('2.0', $this->asArray($answer['data'] ?? null)['received'] ?? null);
            self::assertSame($before, $this->counts(), 'A refused bundle changes nothing.');
        }
    }

    #[TestDox('A section bundle of version 2.0 answers 400 bundle_version and creates nothing')]
    public function testASectionBundleOfVersion2AnswersBundleVersion(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $bundle = ['version' => '2.0'] + $this->exportSections($world['page'], $admin);
        $before = $this->counts();

        $answer = $this->jsonRequest('POST', sprintf('%s/%d/sections/import', self::BASE, $world['page']), $bundle, $admin);

        $this->assertRefusal($answer, 'bundle_version');
        self::assertSame($before, $this->counts());
    }

    #[TestDox('A section bundle sent to the page import answers 400 bundle_format and creates nothing')]
    public function testASectionBundleSentToThePageImportAnswersBundleFormat(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $sectionBundle = $this->exportSections($world['page'], $admin);
        $before = $this->counts();

        $answer = $this->jsonRequest('POST', self::BASE . '/import', ['bundle' => $sectionBundle, 'options' => self::OPTIONS], $admin);

        $this->assertRefusal($answer, 'bundle_format');
        self::assertSame(BundleEnvelope::FORMAT_PAGE, $this->asArray($answer['data'] ?? null)['expected'] ?? null, 'The answer names the format the import reads.');
        self::assertSame(BundleEnvelope::FORMAT_SECTION, $this->asArray($answer['data'] ?? null)['received'] ?? null);
        self::assertSame($before, $this->counts());
    }

    #[TestDox('A page bundle sent to the section import answers 400 bundle_format and creates nothing')]
    public function testAPageBundleSentToTheSectionImportAnswersBundleFormat(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $pageBundle = $this->exportPages($world['page'], $admin);
        $before = $this->counts();

        $answer = $this->jsonRequest('POST', sprintf('%s/%d/sections/import', self::BASE, $world['page']), $pageBundle, $admin);

        $this->assertRefusal($answer, 'bundle_format');
        self::assertSame($before, $this->counts());
    }

    #[TestDox('A bare array of sections answers 400 bundle_format and creates nothing')]
    public function testABareArrayOfSectionsAnswersBundleFormat(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $bare = $this->asList($this->exportSections($world['page'], $admin)['sections'] ?? null);
        $before = $this->counts();

        // The body is the list itself, which `jsonRequest()` (an object body) cannot send
        $this->client->request(
            'POST',
            sprintf('%s/%d/sections/import', self::BASE, $world['page']),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_Authorization' => 'Bearer ' . $admin],
            json_encode($bare, JSON_THROW_ON_ERROR),
        );
        $answer = $this->decode($this->client->getResponse());

        $this->assertRefusal($answer, 'bundle_format');
        self::assertSame($before, $this->counts(), 'A list of sections is no bundle: nothing is read from it.');
    }

    #[TestDox('A page bundle with an unknown @section: reference answers 400 bundle_reference and creates nothing')]
    public function testAPageBundleWithAnUnknownSectionReferenceAnswersBundleReference(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $bundle = $this->exportPages($world['page'], $admin);
        $bundle['pages'] = [[
            'keyword' => 'qa_bundle_envelope_reference',
            'url' => '/qa-bundle-envelope-reference',
            'sections' => [$this->nodeBoundTo('@section:qa_bundle_envelope_absent')],
        ]];
        $before = $this->counts();

        $answer = $this->jsonRequest('POST', self::BASE . '/import', ['bundle' => $bundle, 'options' => self::OPTIONS], $admin);

        $this->assertRefusal($answer, 'bundle_reference');
        self::assertStringContainsString('qa_bundle_envelope_absent', (string) json_encode($this->asArray($answer['data'] ?? null)['errors'] ?? null), 'The answer says which reference could not be resolved.');
        self::assertSame($before, $this->counts());
    }

    #[TestDox('A section bundle with an unknown @section: reference answers 400 bundle_reference and creates nothing')]
    public function testASectionBundleWithAnUnknownSectionReferenceAnswersBundleReference(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $bundle = $this->exportSections($world['page'], $admin);
        $bundle['sections'] = [$this->nodeBoundTo('@section:qa_bundle_envelope_absent')];
        $before = $this->counts();

        $answer = $this->jsonRequest('POST', sprintf('%s/%d/sections/import', self::BASE, $world['page']), $bundle, $admin);

        $this->assertRefusal($answer, 'bundle_reference');
        self::assertStringContainsString('qa_bundle_envelope_absent', (string) json_encode($this->asArray($answer['data'] ?? null)['errors'] ?? null));
        self::assertSame($before, $this->counts());
    }

    #[TestDox('An export of the menus is a navigation bundle of version 3.0; a bundle of version 2.0 answers 400 bundle_version on the import and on the validation')]
    public function testTheMenuBundleIsOfVersion3AndAVersion2BundleAnswersBundleVersion(): void
    {
        $admin = $this->loginAsQaAdmin();
        $bundle = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/navigation/export', ['options' => ['menu_keys' => ['web_header']]], $admin));

        self::assertSame(BundleEnvelope::FORMAT_NAVIGATION, $bundle['format'] ?? null);
        self::assertSame('3.0', $bundle['version'] ?? null);
        $before = $this->counts();

        foreach (['/import', '/import/validate'] as $route) {
            $answer = $this->jsonRequest('POST', '/cms-api/v1/admin/navigation' . $route, ['bundle' => ['version' => '2.0'] + $bundle], $admin);

            $this->assertRefusal($answer, 'bundle_version');
            self::assertSame('3.0', $this->asArray($answer['data'] ?? null)['expected'] ?? null);
            self::assertSame('2.0', $this->asArray($answer['data'] ?? null)['received'] ?? null);
            self::assertSame($before, $this->counts(), 'A refused bundle changes nothing.');
        }
    }

    #[TestDox('A page bundle sent to the menu import answers 400 bundle_format and creates nothing')]
    public function testAPageBundleSentToTheMenuImportAnswersBundleFormat(): void
    {
        $admin = $this->loginAsQaAdmin();
        $world = $this->world($admin);
        $pageBundle = $this->exportPages($world['page'], $admin);
        $before = $this->counts();

        // The request schema asks for `menus`, the one member of a menu bundle it reads; the format is what refuses
        $answer = $this->jsonRequest('POST', '/cms-api/v1/admin/navigation/import', ['bundle' => ['menus' => (object) []] + $pageBundle], $admin);

        $this->assertRefusal($answer, 'bundle_format');
        self::assertSame(BundleEnvelope::FORMAT_NAVIGATION, $this->asArray($answer['data'] ?? null)['expected'] ?? null);
        self::assertSame(BundleEnvelope::FORMAT_PAGE, $this->asArray($answer['data'] ?? null)['received'] ?? null);
        self::assertSame($before, $this->counts());
    }

    #[TestDox('A menu bundle with one item pointing at an unknown @page: answers 400 bundle_reference and creates no item')]
    public function testAMenuBundleWithAnUnknownPageReferenceAnswersBundleReference(): void
    {
        $admin = $this->loginAsQaAdmin();
        $bundle = [
            'format' => BundleEnvelope::FORMAT_NAVIGATION,
            'version' => BundleEnvelope::VERSION,
            'menus' => [
                'web_header' => ['items' => [
                    ['ref' => 'qa-link', 'parent_ref' => null, 'item_type' => 'external_url', 'external_url' => 'https://example.test/qa-envelope', 'position' => 10, 'is_active' => true],
                    ['ref' => 'qa-absent', 'parent_ref' => null, 'item_type' => 'page', 'position' => 20, 'is_active' => true, 'page' => '@page:qa_bundle_envelope_absent'],
                ]],
            ],
        ];
        $before = $this->counts();

        $answer = $this->jsonRequest('POST', '/cms-api/v1/admin/navigation/import', ['bundle' => $bundle], $admin);

        $this->assertRefusal($answer, 'bundle_reference');
        self::assertStringContainsString('@page:qa_bundle_envelope_absent', (string) json_encode($this->asArray($answer['data'] ?? null)['errors'] ?? null), 'The answer says which reference could not be resolved.');
        self::assertSame($before, $this->counts(), 'No menu item was created, not even the valid one.');
    }

    #[TestDox('An export of assets is an asset bundle of version 3.0; a manifest of version 2.0 or of another format answers 400 and creates nothing')]
    public function testTheAssetBundleIsOfVersion3AndAnotherVersionOrFormatIsRefused(): void
    {
        $admin = $this->loginAsQaAdmin();
        $this->client->request('POST', '/cms-api/v1/admin/assets', [], ['file' => AssetFixtures::upload('qa-bundle-envelope.png', null, 'envelope')], ['HTTP_AUTHORIZATION' => 'Bearer ' . $admin]);
        $asset = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()), 201);
        $this->client->request('POST', '/cms-api/v1/admin/assets/export', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $admin, 'CONTENT_TYPE' => 'application/json'], (string) json_encode(['asset_ids' => [$this->asInt($asset['id'] ?? null)]]));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $archive = $this->temporaryFile((string) $this->client->getInternalResponse()->getContent());

        $manifest = $this->manifestOf($archive);
        self::assertSame(BundleEnvelope::FORMAT_ASSET, $manifest['format'] ?? null);
        self::assertSame('3.0', $manifest['version'] ?? null);
        self::assertIsString($manifest['exported_at'] ?? null);
        self::assertIsString($manifest['core_version'] ?? null);
        $before = $this->counts();

        foreach ([['version', '2.0', 'bundle_version'], ['format', BundleEnvelope::FORMAT_PAGE, 'bundle_format']] as [$member, $value, $code]) {
            $answer = $this->importAssets($this->archiveWith([$member => $value] + $manifest, $archive), $admin);

            $this->assertRefusal($answer, $code);
            self::assertSame($before, $this->counts(), 'A refused bundle changes nothing.');
        }
    }

    /**
     * A page with one text section that holds a German text.
     *
     * @return array{page: int, section: int}
     */
    private function world(string $token): array
    {
        $page = $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::BASE, [
            'keyword' => self::PAGE,
            'pageAccessTypeCode' => 'web',
            'url' => '/qa-bundle-envelope-page',
        ], $token), 201);
        $pageId = $this->asInt($page['id'] ?? null);
        $section = $this->assertEnvelopeSuccess($this->jsonRequest('POST', sprintf('%s/%d/sections/create', self::BASE, $pageId), [
            'styleId' => $this->id(Style::class, 'text'),
            'position' => 10,
            'name' => 'qa_bundle_envelope_text',
        ], $token), 201);
        $sectionId = $this->asInt($section['id'] ?? null);
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', sprintf('%s/%d/sections/%d', self::BASE, $pageId, $sectionId), [
            'contentFields' => [['fieldId' => $this->id(Field::class, 'text'), 'languageId' => self::GERMAN, 'value' => 'Hallo Bundle']],
            'propertyFields' => [],
        ], $token));

        return ['page' => $pageId, 'section' => $sectionId];
    }

    /** @return array<string, mixed> the page bundle of a page */
    private function exportPages(int $pageId, string $token): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest('POST', self::BASE . '/export', ['pageIds' => [$pageId]], $token));
    }

    /** @return array<string, mixed> the section bundle of every section of a page */
    private function exportSections(int $pageId, string $token): array
    {
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', sprintf('%s/%d/sections/export', self::BASE, $pageId), null, $token));

        return $this->asArray($data['sectionsData'] ?? null);
    }

    /**
     * A text section whose data config reads the table of a section that is not in the bundle.
     *
     * @return array<string, mixed>
     */
    private function nodeBoundTo(string $reference): array
    {
        return [
            'section_name' => 'qa_bundle_envelope_bound',
            'style_name' => 'text',
            'properties' => ['data_config' => [['scope' => 'rows', 'table' => $reference, 'retrieve' => 'all', 'limit' => 10, 'sort' => [['column' => 'record_id', 'direction' => 'asc']]]]],
        ];
    }

    /** @return array{pages: int, sections: int, texts: int, menu_items: int, assets: int} */
    private function counts(): array
    {
        $db = $this->service(EntityManagerInterface::class)->getConnection();
        self::assertInstanceOf(Connection::class, $db);

        return [
            'pages' => $this->rowsOf($db, 'pages'),
            'sections' => $this->rowsOf($db, 'sections'),
            'texts' => $this->rowsOf($db, 'texts'),
            'menu_items' => $this->rowsOf($db, 'navigation_menu_items'),
            'assets' => $this->rowsOf($db, 'assets'),
        ];
    }

    /**
     * A file that is removed when the test ends.
     */
    private function temporaryFile(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_envelope');
        file_put_contents($path, $bytes);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    /**
     * @return array<string, mixed> the manifest of an asset bundle
     */
    private function manifestOf(string $archive): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archive, \ZipArchive::RDONLY));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $zip->close();

        return $this->asArray($manifest);
    }

    /**
     * A copy of an asset bundle with another manifest.
     *
     * @param array<string, mixed> $manifest
     */
    private function archiveWith(array $manifest, string $archive): string
    {
        $copy = $this->temporaryFile((string) file_get_contents($archive));
        // On Windows a scanner may hold the new file for a moment and the library cannot rename its temporary file over
        // it ("Permission denied"): the manifest is replaced again a few times before the test fails.
        for ($attempt = 1; ; $attempt++) {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($copy));
            $zip->addFromString('manifest.json', (string) json_encode($manifest));
            if ($zip->close()) {
                return $copy;
            }
            self::assertLessThan(5, $attempt, 'ZipArchive::close() failed: ' . $zip->getStatusString() . ' (' . $copy . ')');
            usleep(100_000 * $attempt);
        }
    }

    /**
     * @return array<string, mixed> the answer
     */
    private function importAssets(string $archive, string $token): array
    {
        $this->client->request('POST', '/cms-api/v1/admin/assets/import', [], ['file' => new UploadedFile($archive, 'qa-bundle.zip', 'application/zip', null, true)], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        return $this->decode($this->client->getResponse());
    }

    private function rowsOf(Connection $db, string $table): int
    {
        return $this->asInt($db->fetchOne('SELECT COUNT(*) FROM `' . $table . '`'));
    }

    /**
     * @param class-string $class
     */
    private function id(string $class, string $name): int
    {
        $entity = $this->service(EntityManagerInterface::class)->getRepository($class)->findOneBy(['name' => $name]);
        self::assertIsObject($entity, $class . ' ' . $name);

        return $this->asInt(method_exists($entity, 'getId') ? $entity->getId() : null);
    }

    /**
     * The answer is `400` with the code as its error, and the code again in `data.code`.
     *
     * @param array<string, mixed> $answer
     */
    private function assertRefusal(array $answer, string $code): void
    {
        self::assertSame(400, $answer['status'] ?? null, json_encode($answer['error'] ?? $answer, JSON_THROW_ON_ERROR));
        self::assertSame($code, $answer['error'] ?? null);
        self::assertSame($code, $this->asArray($answer['data'] ?? null)['code'] ?? null);
    }
}

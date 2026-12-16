<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\Entity\Group;
use App\Entity\Page;
use App\Entity\Section;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * CSV export of a list: the columns and rows the visitor sees, formula-safe
 * cells, the list boundary, batches, option labels and file names.
 */
#[PhpUnitGroup('form-list')]
final class FormListExportTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    private const BOM = "\xEF\xBB\xBF";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testTheFileHoldsWhatTheVisitorSees(): void
    {
        [$page, $list, $tableId] = $this->formList('qa_lex_seen', [
            'own_entries_only' => '0',
            'allow_export' => '1',
            'list_columns' => json_encode([
                ['field' => 'title', 'label' => 'Title', 'sortable' => true, 'searchable' => true],
                ['field' => 'status', 'label' => 'Status', 'sortable' => true],
            ], JSON_THROW_ON_ERROR),
            'list_controls' => json_encode([
                ['id' => 'status', 'type' => 'select', 'field' => 'status', 'label' => 'Status', 'options_from' => 'data'],
            ], JSON_THROW_ON_ERROR),
        ], true);
        $this->grid->column($tableId, 'secret');
        $user = $this->userId('qa.user@tpfwb.test');
        $this->grid->row($tableId, $user, ['title' => 'Alpha', 'status' => 'open', 'secret' => 'hidden-a']);
        $this->grid->row($tableId, $user, ['title' => 'Beta', 'status' => 'done', 'secret' => 'hidden-b']);
        $this->grid->row($tableId, $user, ['title' => 'Gamma', 'status' => 'open', 'secret' => 'hidden-c']);

        [$response, $body] = $this->export($page, $list, 'list.f.status=open');

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $body);
        self::assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment; filename="qa_lex_seen.csv"', (string) $response->headers->get('Content-Disposition'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $lines = $this->csvLines($body);
        self::assertCount(3, $lines, 'Header plus the two open rows.');
        self::assertSame(['Title', 'Status'], $lines[0]);
        self::assertEqualsCanonicalizing(
            [['Alpha', 'open'], ['Gamma', 'open']],
            array_slice($lines, 1),
        );
        self::assertStringNotContainsString('hidden-', $body);
        self::assertStringNotContainsString('Beta', $body);
    }

    public function testAColumnWithoutAHeaderTextIsNamedAfterItsInput(): void
    {
        [$page, $list] = $this->formList('qa_lex_names', [
            'own_entries_only' => '0',
            'allow_export' => '1',
            'list_columns' => '[{"field":"title"},{"field":"entry_date","format":"date"}]',
        ], true);

        [$response, $body] = $this->export($page, $list);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $body);
        self::assertSame(['title', 'Entry date'], $this->csvLines($body)[0]);
    }

    public function testAFormulaIsWrittenAsText(): void
    {
        [$page, $list, $tableId] = $this->formList('qa_lex_formula', [
            'own_entries_only' => '0',
            'allow_export' => '1',
            'list_columns' => json_encode([
                ['field' => 'title', 'label' => 'Title'],
                ['field' => 'status', 'label' => 'Status'],
            ], JSON_THROW_ON_ERROR),
        ], true);
        $user = $this->userId('qa.user@tpfwb.test');
        $this->grid->row($tableId, $user, ['title' => '=1+1', 'status' => '-5']);
        $this->grid->row($tableId, $user, ['title' => '@x', 'status' => 'ok']);

        [$response, $body] = $this->export($page, $list);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $body);
        $lines = $this->csvLines($body);
        self::assertContains(["'=1+1", '-5'], $lines);
        self::assertContains(["'@x", 'ok'], $lines);
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: string}>
     */
    public static function refusalCases(): iterable
    {
        yield 'guest on closed page' => ['guest_closed', 401, 'authentication_required'];
        yield 'signed in without access' => ['no_access', 404, 'page_not_found'];
        yield 'guest on own entries' => ['guest_own', 401, 'sign_in_required'];
        yield 'export off' => ['export_off', 403, 'export_disabled'];
    }

    #[DataProvider('refusalCases')]
    public function testRefusals(string $case, int $status, string $error): void
    {
        $open = $case === 'guest_own' || $case === 'export_off';
        $fields = [
            'own_entries_only' => $case === 'guest_own' ? '1' : '0',
            'allow_export' => $case === 'export_off' ? '0' : '1',
        ];
        [$page, $list] = $this->formList('qa_lex_ref_' . $case, $fields, $open);
        if ($case === 'no_access') {
            $this->db->executeStatement('DELETE FROM page_acl_groups WHERE id_pages = :page', ['page' => $page->getId()]);
            $this->pages->invalidatePageScopedCaches();
        }

        $token = match ($case) {
            'guest_closed', 'guest_own' => null,
            'no_access', 'export_off' => $this->loginAsQaUser(),
            default => null,
        };

        [$response, $body] = $this->export($page, $list, '', $token);
        self::assertSame($status, $response->getStatusCode(), $body);
        $envelope = json_decode($body, true);
        self::assertIsArray($envelope);
        self::assertSame($error, $envelope['error'] ?? null);
        $message = $envelope['message'] ?? null;
        self::assertIsString($message);
        self::assertStringStartsNotWith('server.', $message, 'The visitor reads a text, not its key.');
        if ($case === 'export_off') {
            self::assertSame('This list does not offer an export.', $message);
        }
    }

    public function testOnlyRecordsOfTheBoundaryAreExported(): void
    {
        [$ownPage, $ownList, $ownTable] = $this->formList('qa_lex_own', [
            'allow_export' => '1',
            'own_entries_only' => '1',
            'list_columns' => json_encode([
                ['field' => 'title', 'label' => 'Title'],
                ['field' => 'status', 'label' => 'Status'],
            ], JSON_THROW_ON_ERROR),
        ], true);
        $user = $this->userId('qa.user@tpfwb.test');
        $admin = $this->userId('qa.admin@tpfwb.test');
        $this->grid->row($ownTable, $user, ['title' => 'Mine', 'status' => 'open']);
        $this->grid->row($ownTable, $admin, ['title' => 'Theirs', 'status' => 'open']);

        [$ownResponse, $ownBody] = $this->export($ownPage, $ownList, '', $this->loginAsQaUser());
        self::assertSame(Response::HTTP_OK, $ownResponse->getStatusCode(), $ownBody);
        $ownLines = $this->csvLines($ownBody);
        self::assertCount(2, $ownLines);
        self::assertSame(['Title', 'Status'], $ownLines[0]);
        self::assertSame(['Mine', 'open'], $ownLines[1]);
        self::assertStringNotContainsString('Theirs', $ownBody);

        [$filterPage, $filterList, $filterTable] = $this->formList('qa_lex_fixed', [
            'own_entries_only' => '0',
            'allow_export' => '1',
            'list_columns' => json_encode([
                ['field' => 'title', 'label' => 'Title'],
                ['field' => 'status', 'label' => 'Status'],
            ], JSON_THROW_ON_ERROR),
            'list_fixed_filter' => '{"mode":"and","children":[{"column":"status","operator":"eq","value":"published"}]}',
        ], true);
        $this->grid->row($filterTable, $user, ['title' => 'Live', 'status' => 'published']);
        $this->grid->row($filterTable, $user, ['title' => 'Draft', 'status' => 'draft']);

        [$filterResponse, $filterBody] = $this->export($filterPage, $filterList);
        self::assertSame(Response::HTTP_OK, $filterResponse->getStatusCode(), $filterBody);
        $filterLines = $this->csvLines($filterBody);
        self::assertCount(2, $filterLines);
        self::assertSame(['Live', 'published'], $filterLines[1]);
        self::assertStringNotContainsString('Draft', $filterBody);
    }

    public function testMoreThanOneBatchInTheOrderOfTheList(): void
    {
        [$page, $list, $tableId] = $this->formList('qa_lex_batch', [
            'own_entries_only' => '0',
            'allow_export' => '1',
            'list_sort' => '[{"field":"title","direction":"asc"}]',
            'list_columns' => json_encode([
                ['field' => 'title', 'label' => 'Title'],
            ], JSON_THROW_ON_ERROR),
        ], true);
        $user = $this->userId('qa.user@tpfwb.test');
        $titles = [];
        for ($i = 1; $i <= 501; ++$i) {
            $title = sprintf('Row %03d', $i);
            $titles[] = $title;
            $this->grid->row($tableId, $user, ['title' => $title, 'status' => 'open']);
        }
        sort($titles);

        [$response, $body] = $this->export($page, $list);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), substr($body, 0, 200));
        $lines = $this->csvLines($body);
        self::assertCount(502, $lines);
        self::assertSame(['Title'], $lines[0]);
        $exported = array_map(static fn (array $line): string => $line[0] ?? '', array_slice($lines, 1));
        self::assertSame($titles, $exported);
        self::assertSame(count($exported), count(array_unique($exported)), 'No record twice.');
    }

    public function testLabelsFilesAndTheEmptyTable(): void
    {
        [$cmsPage, $list, , $form, $keys] = $this->declaredList(
            'qa_lex_labels',
            [
                'title' => ['style' => 'text-input'],
                'role' => ['style' => 'select'],
                'doc' => ['style' => 'file-input', 'type' => 'text'],
            ],
            [
                'own_entries_only' => '0',
                'allow_export' => '1',
            ],
            true,
        );
        $roleInput = $this->em->getRepository(Section::class)->findOneBy(['name' => 'qa_lex_labels_in_role']);
        self::assertInstanceOf(Section::class, $roleInput);
        $this->pages->setSectionField(
            $roleInput,
            'options',
            json_encode([
                ['value' => 'lead', 'label' => 'Leitung'],
                ['value' => 'member', 'label' => 'Mitglied'],
            ], JSON_THROW_ON_ERROR),
            1,
        );
        $this->pages->setSectionField(
            $roleInput,
            'options',
            json_encode([
                ['value' => 'lead', 'label' => 'Lead'],
                ['value' => 'member', 'label' => 'Member'],
            ], JSON_THROW_ON_ERROR),
            2,
        );
        $docInput = $this->em->getRepository(Section::class)->findOneBy(['name' => 'qa_lex_labels_in_doc']);
        self::assertInstanceOf(Section::class, $docInput);
        $this->pages->setSectionField($docInput, 'files_public', '1');
        $this->pages->setSectionField($list, 'list_columns', json_encode([
            ['field' => $keys['title'], 'label' => 'Title'],
            ['field' => $keys['role'], 'label' => 'Role'],
            ['field' => $keys['doc'], 'label' => 'Doc', 'format' => 'file'],
        ], JSON_THROW_ON_ERROR));
        $this->freshUploadsOf((int) $form->getId());

        $token = $this->loginAsQaUser();
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_lex_');
        file_put_contents($path, "export-file\n");
        $this->client->request(
            'POST',
            '/cms-api/v1/forms/submit',
            [
                'page_id' => (string) $cmsPage->getId(),
                'section_id' => (string) $form->getId(),
                'title' => 'Ada',
                'role' => 'lead',
            ],
            ['doc' => new UploadedFile($path, 'report.txt', null, null, true)],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));

        [$response, $body] = $this->export($cmsPage, $list, 'language_id=1');
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $body);
        $lines = $this->csvLines($body);
        self::assertCount(2, $lines);
        self::assertSame(['Title', 'Role', 'Doc'], $lines[0]);
        self::assertSame('Ada', $lines[1][0] ?? null);
        self::assertSame('Leitung', $lines[1][1] ?? null, 'German option label.');
        self::assertSame('report.txt', $lines[1][2] ?? null);
        self::assertStringNotContainsString('uploads/', $body);

        // A list whose form was never submitted: columns known, no table yet.
        $emptyPage = $this->pages->createPage('qa_lex_empty', true);
        $emptyList = $this->pages->createSection('qa_lex_empty_list', 'entry-form-list');
        $this->pages->linkSectionToPage($emptyPage, $emptyList, 10);
        $subject = $this->em->getRepository(Group::class)->findOneBy(['name' => 'subject']);
        self::assertInstanceOf(Group::class, $subject);
        $this->pages->grantGroupAcl($emptyPage, $subject);
        foreach ([
            'own_entries_only' => '0',
            'allow_export' => '1',
            'list_columns' => json_encode([
                ['field' => 'title', 'label' => 'Title'],
                ['field' => 'status', 'label' => 'Status'],
            ], JSON_THROW_ON_ERROR),
        ] as $name => $content) {
            $this->pages->setSectionField($emptyList, $name, $content);
        }

        [$emptyResponse, $emptyBody] = $this->export($emptyPage, $emptyList);
        self::assertSame(Response::HTTP_OK, $emptyResponse->getStatusCode(), $emptyBody);
        $emptyLines = $this->csvLines($emptyBody);
        self::assertCount(1, $emptyLines);
        self::assertSame(['Title', 'Status'], $emptyLines[0]);
    }

    /**
     * @return array{0: Response, 1: string}
     */
    private function export(Page $page, Section $list, string $query = '', ?string $token = null): array
    {
        $uri = '/cms-api/v1/lists/' . $list->getId() . '/export?page_id=' . $page->getId()
            . ($query === '' ? '' : '&' . $query);
        $this->client->request(
            'GET',
            $uri,
            [],
            [],
            $token === null ? [] : ['HTTP_Authorization' => 'Bearer ' . $token],
        );

        return [$this->client->getResponse(), (string) $this->client->getInternalResponse()->getContent()];
    }

    /**
     * @return list<list<string>>
     */
    private function csvLines(string $body): array
    {
        if (str_starts_with($body, self::BOM)) {
            $body = substr($body, strlen(self::BOM));
        }
        $body = str_replace("\r\n", "\n", $body);
        $body = rtrim($body, "\n");
        if ($body === '') {
            return [];
        }
        $lines = [];
        foreach (explode("\n", $body) as $line) {
            $parsed = str_getcsv($line, ',', '"', '');
            $row = [];
            foreach ($parsed as $cell) {
                $row[] = (string) $cell;
            }
            $lines[] = $row;
        }

        return $lines;
    }
}

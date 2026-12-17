<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Frontend;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\User;
use App\Service\CMS\Admin\PageVersionService;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * One-record mode of a data view: the record comes from the page address,
 * texts are complete, a missing or out-of-bound record looks empty (200), and
 * list URL parameters do not change what is shown.
 */
#[PhpUnitGroup('form-list')]
final class FormListOneRecordTest extends QaWebTestCase
{
    use InteractsWithFormLists;

    private const BODY_LEN = 20000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFormLists();
    }

    public function testTheRecordOfTheAddressIsShownWithItsCompleteText(): void
    {
        $world = $this->oneRecordWorld('qa_one');
        $body = mb_substr(str_repeat('word ', (int) (self::BODY_LEN / 5) + 1), 0, self::BODY_LEN);
        self::assertSame(self::BODY_LEN, mb_strlen($body));
        $recordId = $this->grid->row($world['tableId'], null, [
            'title' => 'Article',
            'body' => $body,
            'status' => 'published',
        ]);

        $this->publish($world['page']);
        $payload = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/resolve?path=' . rawurlencode('/qa-one/' . $this->recordToken($recordId)),
            null,
            null,
        ));
        $section = $this->sectionOf($payload, (int) $world['view']->getId());
        $state = $this->at($section, 'list_state');

        self::assertSame('record', $this->at($state, 'list')['view_mode']);
        $rows = $this->listOf($state, 'rows');
        self::assertCount(1, $rows);
        self::assertSame($this->recordToken($recordId), $this->publicRecordId($rows[0]['record_id'] ?? null));
        self::assertSame(1, $this->at($state, 'pagination')['total']);

        $text = $this->firstTemplateText($this->listOf($rows[0], 'sections'));
        self::assertSame(self::BODY_LEN, mb_strlen($text), 'A one-record view shows the complete text.');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function missingCases(): iterable
    {
        yield 'draft' => ['draft'];
        yield 'other owner' => ['other_owner'];
        yield 'deleted' => ['deleted'];
        yield 'other table' => ['other_table'];
        yield 'zero' => ['zero'];
    }

    #[DataProvider('missingCases')]
    public function testARecordThePageMayNotShowLooksMissing(string $case): void
    {
        $world = $this->oneRecordWorld('qa_orm_' . $case, ownEntries: $case === 'other_owner');
        $admin = $this->userId('qa.admin@tpfwb.test');
        $user = $this->userId('qa.user@tpfwb.test');

        $this->grid->row($world['tableId'], $user, [
            'title' => 'Ok',
            'body' => 'ok',
            'status' => 'published',
        ]);
        $target = match ($case) {
            'draft' => $this->grid->row($world['tableId'], $user, ['title' => 'Draft', 'body' => 'x', 'status' => 'draft']),
            'other_owner' => $this->grid->row($world['tableId'], $admin, ['title' => 'Other', 'body' => 'x', 'status' => 'published']),
            'deleted' => $this->grid->row($world['tableId'], $user, ['title' => 'Gone', 'body' => 'x', 'status' => 'published']),
            'other_table' => $this->grid->row(
                $this->grid->table('qa_orm_' . $case . '_other', ['title' => 'text', 'body' => 'text', 'status' => 'text']),
                $user,
                ['title' => 'Else', 'body' => 'x', 'status' => 'published'],
            ),
            'zero' => 0,
            default => 0,
        };
        if ($case === 'deleted') {
            $this->db->executeStatement(
                'UPDATE data_rows SET deleted_at = UTC_TIMESTAMP(), id_deleted_by_users = :u WHERE id = :id',
                ['u' => $user, 'id' => $target],
            );
        }

        $this->publish($world['page']);
        $token = $case === 'other_owner' ? $this->loginAsQaUser() : null;
        $pathRecord = $case === 'zero'
            ? \App\Service\Core\PublicId::generate()
            : ($target > 0 ? $this->recordToken($target) : (string) $target);
        $query = $case === 'zero' || $target > 0
            ? 'language_id=2&route%5Brecord_id%5D=' . $pathRecord
            : 'language_id=2';
        if ($case === 'zero') {
            $missing = $this->state($world['page'], $world['view'], $query, $token);
            self::assertSame(404, $missing['status'] ?? null, json_encode($missing, JSON_THROW_ON_ERROR));
            self::assertSame('record_not_found', $missing['error'] ?? null);
        } else {
            $data = $this->assertEnvelopeSuccess($this->state($world['page'], $world['view'], $query, $token));
            self::assertSame([], $this->listOf($data, 'rows'));
            self::assertSame(0, $this->at($data, 'pagination')['total']);
        }

        if ($case === 'zero') {
            $missingPage = $this->assertEnvelopeSuccess($this->jsonRequest(
                'GET',
                '/cms-api/v1/pages/resolve?path=' . rawurlencode('/qa-orm-' . str_replace('_', '-', $case) . '/' . $pathRecord),
                null,
                $token,
            ));
            $section = $this->sectionOf($missingPage, (int) $world['view']->getId());
            self::assertSame(404, $this->at($section, 'list_error')['status'] ?? null);
            self::assertSame('Record not found', $this->at($section, 'list_error')['message'] ?? null);

            return;
        }

        // The page itself still opens (200) and shows no record.
        $payload = $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/resolve?path=' . rawurlencode('/qa-orm-' . str_replace('_', '-', $case) . '/' . $pathRecord),
            null,
            $token,
        ));
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $state = $this->at($this->sectionOf($payload, (int) $world['view']->getId()), 'list_state');
        self::assertSame([], $this->listOf($state, 'rows'));
        self::assertSame(0, $this->at($state, 'pagination')['total']);
    }

    /**
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function fileCases(): iterable
    {
        yield 'published' => ['published', 200];
        yield 'draft' => ['draft', 404];
        yield 'other owner' => ['other_owner', 404];
        yield 'deleted' => ['deleted', 404];
        yield 'other table' => ['other_table', 404];
        yield 'field not a column' => ['no_column', 404];
    }

    #[DataProvider('fileCases')]
    public function testFilesFollowTheRecord(string $case, int $expectedStatus): void
    {
        $world = $this->oneRecordWorldWithFile('qa_orf_' . $case, ownEntries: $case === 'other_owner', docAsColumn: $case !== 'no_column');
        $user = $this->userId('qa.user@tpfwb.test');
        $uploader = $case === 'other_owner' ? $this->loginAsQaAdmin() : $this->loginAsQaUser();
        $status = $case === 'draft' ? 'draft' : 'published';

        $created = $this->assertEnvelopeSuccess($this->save(
            $uploader,
            'POST',
            $world['cmsPage'],
            $world['form'],
            ['title' => 'Photo', 'status' => $status],
            'shot.txt',
            "file body\n",
        ));
        $recordIdPublic = $this->publicRecordId($created['record_id']);
        $recordId = $this->internalRecordId($recordIdPublic);

        if ($case === 'deleted') {
            $this->db->executeStatement(
                'UPDATE data_rows SET deleted_at = UTC_TIMESTAMP(), id_deleted_by_users = :u WHERE id = :id',
                ['u' => $user, 'id' => $recordId],
            );
        }
        if ($case === 'other_table') {
            $recordId = $this->grid->row(
                $this->grid->table('qa_orf_' . $case . '_other', ['title' => 'text']),
                $user,
                ['title' => 'x'],
            );
        }

        $caller = $case === 'other_owner' ? $this->loginAsQaUser() : null;
        [$response] = $this->currentFile($caller, $world['page'], $world['view'], $recordId, $world['docKey']);
        self::assertSame($expectedStatus, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function urlStateRoutes(): iterable
    {
        yield 'state' => ['state'];
        yield 'page' => ['page'];
    }

    #[DataProvider('urlStateRoutes')]
    public function testUrlStateDoesNotChangeTheRecord(string $via): void
    {
        $world = $this->oneRecordWorld('qa_oru_' . $via);
        $first = $this->grid->row($world['tableId'], null, ['title' => 'First', 'body' => 'a', 'status' => 'published']);
        $second = $this->grid->row($world['tableId'], null, ['title' => 'Second', 'body' => 'b', 'status' => 'published']);
        self::assertNotSame($first, $second);

        $noise = 'list.q=x&list.page=0&list.sort=bad&list.f.gone=1&list.record=abc';
        if ($via === 'page') {
            $this->publish($world['page']);
            $data = $this->assertEnvelopeSuccess($this->jsonRequest(
                'GET',
                '/cms-api/v1/pages/resolve?path=' . rawurlencode('/qa-oru-' . $via . '/' . $this->recordToken($first)) . '&' . $noise,
                null,
                null,
            ));
            $state = $this->at($this->sectionOf($data, (int) $world['view']->getId()), 'list_state');
        } else {
            $state = $this->assertEnvelopeSuccess($this->state(
                $world['page'],
                $world['view'],
                'language_id=2&route%5Brecord_id%5D=' . $this->recordToken($first) . '&' . $noise,
            ));
        }

        $rows = $this->listOf($state, 'rows');
        self::assertCount(1, $rows);
        self::assertSame($this->recordToken($first), $this->publicRecordId($rows[0]['record_id'] ?? null));
    }

    /**
     * @return array{page: Page, view: Section, tableId: int}
     */
    private function oneRecordWorld(string $prefix, bool $ownEntries = false): array
    {
        $pathSlug = str_replace('_', '-', $prefix);
        $tableId = $this->grid->table($prefix . '_articles', [
            'title' => 'text',
            'body' => 'text',
            'status' => 'text',
        ]);
        $page = $this->pages->createPage($prefix, true);
        $page->setUrl('/' . $pathSlug);
        $this->em->flush();
        $view = $this->pages->createSection($prefix . '_view', 'data-view');
        $this->pages->linkSectionToPage($page, $view, 10);
        foreach ([
            'data_table' => (string) $tableId,
            'view_mode' => 'record',
            'load_record_from' => 'record_id',
            'own_entries_only' => $ownEntries ? '1' : '0',
            'list_layout' => 'custom',
            'list_row_css' => 'grid gap-4',
            'page_size' => '1',
            'list_columns' => json_encode([
                ['field' => 'title', 'label' => 'Title', 'sortable' => true, 'searchable' => true],
                ['field' => 'body', 'label' => 'Body', 'sortable' => false, 'searchable' => true],
                ['field' => 'status', 'label' => 'Status'],
            ], JSON_THROW_ON_ERROR),
            'list_fixed_filter' => '{"mode":"and","children":[{"column":"status","operator":"eq","value":"published"}]}',
            'list_controls' => '[]',
            'list_sort' => '[]',
        ] as $name => $content) {
            $this->pages->setSectionField($view, $name, $content);
        }
        $this->routeFor($page, '/' . $pathSlug . '/{record_id}', ['record_id' => \App\Service\Core\PublicId::PATTERN]);
        $this->recordTemplate($view, $prefix);
        $text = $this->em->getRepository(Section::class)->findOneBy(['name' => $prefix . '_text']);
        self::assertInstanceOf(Section::class, $text);
        foreach ([1, 2] as $languageId) {
            $this->pages->setSectionField($text, 'text', '{{body}}', $languageId);
        }
        $this->pages->invalidatePageScopedCaches();

        return ['page' => $page, 'view' => $view, 'tableId' => $tableId];
    }

    /**
     * @return array{page: Page, view: Section, tableId: int, form: Section, docKey: string, cmsPage: Page}
     */
    private function oneRecordWorldWithFile(string $prefix, bool $ownEntries, bool $docAsColumn): array
    {
        [$cmsPage, , $tableId, $form, $keys] = $this->declaredList(
            $prefix . '_cms',
            [
                'title' => ['style' => 'text-input'],
                'doc' => ['style' => 'file-input'],
                'status' => ['style' => 'select'],
            ],
            ['own_entries_only' => '0'],
            false,
        );
        $docInput = $this->em->getRepository(Section::class)->findOneBy(['name' => $prefix . '_cms_in_doc']);
        self::assertInstanceOf(Section::class, $docInput);
        $this->pages->setSectionField($docInput, 'files_public', '1');
        $this->uploadsOf((int) $form->getId());

        $pathSlug = str_replace('_', '-', $prefix);
        $page = $this->pages->createPage($prefix, true);
        $page->setUrl('/' . $pathSlug);
        $this->em->flush();
        $view = $this->pages->createSection($prefix . '_view', 'data-view');
        $this->pages->linkSectionToPage($page, $view, 10);
        $columns = [
            ['field' => $keys['title'], 'label' => 'Title'],
            ['field' => $keys['status'], 'label' => 'Status'],
        ];
        if ($docAsColumn) {
            $columns[] = ['field' => $keys['doc'], 'label' => 'Doc', 'format' => 'file'];
        }
        foreach ([
            'data_table' => (string) $tableId,
            'view_mode' => 'record',
            'load_record_from' => 'record_id',
            'own_entries_only' => $ownEntries ? '1' : '0',
            'list_layout' => 'custom',
            'list_columns' => json_encode($columns, JSON_THROW_ON_ERROR),
            'list_fixed_filter' => json_encode([
                'mode' => 'and',
                'children' => [['column' => $keys['status'], 'operator' => 'eq', 'value' => 'published']],
            ], JSON_THROW_ON_ERROR),
            'list_controls' => '[]',
            'list_sort' => '[]',
        ] as $name => $content) {
            $this->pages->setSectionField($view, $name, $content);
        }
        $this->routeFor($page, '/' . $pathSlug . '/{record_id}', ['record_id' => \App\Service\Core\PublicId::PATTERN]);
        $this->pages->invalidatePageScopedCaches();

        return [
            'page' => $page,
            'view' => $view,
            'tableId' => $tableId,
            'form' => $form,
            'docKey' => $keys['doc'],
            'cmsPage' => $cmsPage,
        ];
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function save(string $token, string $method, Page $page, Section $form, array $fields, string $name, string $contents): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_orf_');
        file_put_contents($path, $contents);
        $this->client->request(
            $method,
            $method === 'POST' ? '/cms-api/v1/forms/submit' : '/cms-api/v1/forms/update',
            ['page_id' => (string) $page->getId(), 'section_id' => (string) $form->getId()] + $fields,
            ['doc' => new UploadedFile($path, $name, null, null, true)],
            ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_Authorization' => 'Bearer ' . $token],
        );

        return $this->decode($this->client->getResponse());
    }

    /**
     * @param array<string, mixed> $extraQuery
     * @return array{0: Response, 1: string}
     */
    private function currentFile(?string $token, Page $page, Section $list, int $record, string $field, array $extraQuery = []): array
    {
        $query = ['page_id' => (string) $page->getId(), 'index' => '0'] + $extraQuery;
        $this->client->request(
            'GET',
            sprintf('/cms-api/v1/lists/%d/records/%s/files/%s', $list->getId(), $this->recordToken($record), $field),
            $query,
            [],
            $token === null ? [] : ['HTTP_Authorization' => 'Bearer ' . $token],
        );

        return [$this->client->getResponse(), (string) $this->client->getInternalResponse()->getContent()];
    }

    private function publish(Page $page): void
    {
        $tokens = $this->service(TokenStorageInterface::class);
        $admin = $this->service(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $tokens->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        try {
            $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        } finally {
            $tokens->setToken(null);
        }
        $this->pages->invalidatePageScopedCaches();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sectionOf(array $payload, int $sectionId): array
    {
        $page = $this->at($payload, 'page');
        $found = $this->findSection($page['sections'] ?? [], $sectionId);
        self::assertNotNull($found, 'The data view is on the page.');

        return $found;
    }

    /**
     * @param mixed $sections
     * @return array<string, mixed>|null
     */
    private function findSection(mixed $sections, int $sectionId): ?array
    {
        if (!is_array($sections)) {
            return null;
        }
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            if (is_numeric($section['id'] ?? null) && (int) $section['id'] === $sectionId) {
                $keyed = [];
                foreach ($section as $key => $value) {
                    $keyed[(string) $key] = $value;
                }

                return $keyed;
            }
            $inner = $this->findSection($section['children'] ?? [], $sectionId);
            if ($inner !== null) {
                return $inner;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $sections
     */
    private function firstTemplateText(array $sections): string
    {
        foreach ($sections as $section) {
            if (($section['style_name'] ?? null) === 'container') {
                foreach ($this->listOf($section, 'children') as $child) {
                    if (($child['style_name'] ?? null) === 'text') {
                        $value = $child['text'] ?? null;
                        if (is_array($value)) {
                            $value = $value['content'] ?? '';
                        }

                        return is_string($value) ? $value : '';
                    }
                }
            }
        }

        return '';
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\Repository\LookupCodeSql;
use App\Tests\Support\AssetFixtures;
use App\Service\CMS\GlobalVariableService;
use App\DataFixtures\Test\QaBaselineFixture;
use App\Service\CMS\Admin\PageEditLockService;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNotifier;
use App\Service\Sync\SyncTag;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithPageRightPersonas;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\MercureTestRecorder;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The routes of the Translations screen (contracts C3, C4, C5, C6 and C8): the shape of every answer, the checks on the
 * request, the permissions of each route and the rights of each kind of text.
 *
 * Pinned behaviour: the entries, the summary and the unpublished pages answer in the published schema; a bad parameter is
 * one 400 with a reason; the save answers one result per text and writes through the item's service; a person needs
 * `admin.language.read` to read the screen and any one of four update permissions to save, and whatever the route lets
 * through the rights of the item decide what is listed and written.
 */
#[Group('security')]
final class AdminTranslationControllerTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithActionPlanning;
    use InteractsWithPageRightPersonas;
    use InteractsWithTranslations;
    use PermissionMatrixProvider;

    private const BASE = '/cms-api/v1/admin/translations';
    private const MARK = 'qa-tf-http';

    protected EntityManagerInterface $em;

    /**
     * The newest planning job before this test: {@see InteractsWithActionPlanning::planningJobRows()} reads the jobs after
     * it. A web test case has no such property of its own (a {@see QaKernelTestCase} has).
     */
    protected int $jobsAtStart = 0;

    /** @var list<int> */
    private array $lockedPages = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->em = $this->service(EntityManagerInterface::class);
        $this->jobsAtStart = self::coerceInt($this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(id), 0) FROM scheduled_jobs'));
        $this->useGermanAsSource();
        $this->actAs($this->admin());
        // A request reboots the kernel; the factories must hold the services of the container this test began in (F160),
        // so they are built now and not when the first persona or page is made after a request.
        $this->translationPages();
        $this->participant('tf_http_warm');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        foreach ($this->lockedPages as $pageId) {
            $this->service(PageEditLockService::class)->forget($pageId);
        }
        $this->forgetCmsDefaultLanguageCaches();
        parent::tearDown();
    }

    /**
     * One world per kind, every text marked so a query finds exactly these.
     *
     * @return array{
     *     page: array{page: \App\Entity\Page, section: \App\Entity\Section, pageId: int, sectionId: int, title: string, text: string},
     *     menu: array{itemId: int, label: string},
     *     record: array{tableId: int, tableName: string, rowId: int, sectionId: int, columnKey: string, unit: string},
     *     action: array{actionId: int, subject: string, body: string, block: string, job: string}
     * }
     */
    private function worlds(string $slug): array
    {
        return [
            'page' => $this->pageWorld('qa_tf_http_' . $slug, 'Titel ' . self::MARK . ' ' . $slug, 'Hallo ' . self::MARK . ' ' . $slug),
            'menu' => $this->menuWorld('Menue ' . self::MARK . ' ' . $slug),
            'record' => $this->recordWorld('qa_tf_http_' . $slug, 'Datensatz ' . self::MARK . ' ' . $slug),
            'action' => $this->actionWorld('qa_tf_http_' . $slug, 'qahttpblock' . $slug . '01', 'qahttpjob' . $slug . '0001', 'Betreff ' . self::MARK . ' ' . $slug, 'Text ' . self::MARK . ' ' . $slug),
        ];
    }

    /**
     * @param array<string, string|int> $query
     * @return array<string, mixed>
     */
    private function entries(string $token, array $query): array
    {
        return $this->jsonRequest('GET', self::BASE . '/entries?' . http_build_query($query), null, $token);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, array<string, mixed>> unit id => entry
     */
    private function byUnit(array $data): array
    {
        $byUnit = [];
        foreach (self::asArray($data['entries'] ?? null) as $entry) {
            $entry = self::asArray($entry);
            $byUnit[self::asString($entry['unit_id'] ?? null)] = $entry;
        }

        return $byUnit;
    }

    /**
     * What the screen sends back for a text it showed: the hashes and the version of the entry.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function claim(array $entry, string $value): array
    {
        return [
            'unit_id' => $entry['unit_id'],
            'value' => $value,
            'source_hash' => $entry['source_hash'],
            'seen_target_hash' => $entry['target_hash'],
            'expected_version' => $entry['expected_version'],
        ];
    }

    /**
     * Every tag of every `changed` message the last request sent to the hub (the recorder replaces the hub in the test
     * environment, so nothing is polled).
     *
     * @return list<string>
     */
    private function tagsSentByTheLastRequest(): array
    {
        $recorder = self::getContainer()->get(MercureTestRecorder::class);
        self::assertInstanceOf(MercureTestRecorder::class, $recorder);

        $tags = [];
        foreach ($recorder->getUpdates() as $update) {
            if ($update->getType() !== ChangeNotifier::EVENT_NAME) {
                continue;
            }
            $decoded = json_decode($update->getData(), true);
            foreach (self::asList(self::asArray($decoded)['tags'] ?? null) as $tag) {
                if (is_string($tag)) {
                    $tags[] = $tag;
                }
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * A user with a role of the given route permissions and no grants on any item; the token of the user.
     *
     * @param list<string> $permissions
     * @return array{token: string, role: \App\Entity\Role, user: \App\Entity\User}
     */
    private function personaToken(string $slug, array $permissions): array
    {
        $persona = $this->persona($slug, $permissions);
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $persona['user']->getId());

        return ['token' => $this->loginAs(self::asString($persona['user']->getEmail())), 'role' => $persona['role'], 'user' => $persona['user']];
    }

    /**
     * The entry of the shared unit as a person's screen reads it.
     *
     * @return array<string, mixed>
     */
    private function sharedEntry(string $token, string $unit): array
    {
        $byUnit = $this->byUnit($this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK])));
        self::assertArrayHasKey($unit, $byUnit);

        return $byUnit[$unit];
    }

    /**
     * A save of one text of a shared section through a page, the answer of the route and the result of that text.
     *
     * @param array<string, mixed> $entry
     * @return array{unit_id: string, status: string, reason?: string}
     */
    private function saveThrough(string $token, array $entry, string $value, ?int $contextPageId): array
    {
        $claim = $this->claim($entry, $value);
        if ($contextPageId !== null) {
            $claim['context_page_id'] = $contextPageId;
        }
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => [$claim]], $token));
        $this->assertLastResponseMatchesSchema('responses/admin/translations/save_result');
        $results = self::asList($data['results']);
        self::assertCount(1, $results);
        $result = self::asArray($results[0]);
        $answer = ['unit_id' => self::asString($result['unit_id'] ?? null), 'status' => self::asString($result['status'] ?? null)];
        if (isset($result['reason'])) {
            $answer['reason'] = self::asString($result['reason']);
        }

        return $answer;
    }

    private function storedSectionText(int $sectionId, int $languageId): ?string
    {
        $value = $this->em->getConnection()->fetchOne(
            "SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = ? AND text_key = 'text' AND id_languages = ?",
            [$sectionId, $languageId],
        );

        return $value === false ? null : self::coerceString($value);
    }

    private function draftVersionOf(int $pageId): int
    {
        return self::coerceInt($this->em->getConnection()->fetchOne('SELECT draft_version FROM pages WHERE id = ?', [$pageId]));
    }

    private function upload(string $contents, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'qa_tf_http_');
        self::assertIsString($path);
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    // -- The shape of the answers (A1) -----------------------------------------------------------------------------

    public function testTheEntriesAnswerFollowsThePublishedSchemaAndCarriesEveryField(): void
    {
        $world = $this->worlds('entries');

        $data = $this->assertEnvelopeSuccess($this->entries($this->loginAsQaAdmin(), ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK]));
        $this->assertLastResponseMatchesSchema('responses/admin/translations/entries');

        self::assertSame(self::TARGET, $data['language_id']);
        self::assertSame(self::SOURCE, $data['source_language_id']);
        self::assertSame(6, $data['total']);
        self::assertSame(1, $data['page']);
        self::assertSame(25, $data['per_page'], 'The page size is 25 unless asked otherwise.');
        $entries = $this->byUnit($data);
        self::assertSame(
            ['unit_id', 'kind', 'item_id', 'item_label', 'context', 'format', 'field_type', 'field_name', 'variables', 'source', 'source_hash', 'target', 'target_hash', 'missing', 'can_update', 'page_id', 'context_page_ids', 'locked_by', 'expected_version'],
            array_keys($entries[$world['page']['title']]),
            'The fields of an entry, in the order of the contract.',
        );
        self::assertNotSame('', $entries[$world['page']['title']]['field_type']);
        self::assertSame('title', $entries[$world['page']['title']]['field_name']);
        self::assertSame('text', $entries[$world['page']['title']]['format'], 'K1a: page title is plain text.');
        self::assertSame('textarea', $entries[$world['page']['text']]['field_type']);
        self::assertSame('html', $entries[$world['page']['text']]['format'], 'K1a: section textarea stores HTML.');
        self::assertSame('html', $entries[$world['action']['body']]['format'], 'K1a: action body stores HTML.');
        self::assertSame('html', $entries[$world['action']['subject']]['format'], 'K1a: action subject stores HTML.');
        self::assertSame('text', $entries[$world['menu']['label']]['format']);
        self::assertSame('text', $entries[$world['record']['unit']]['format']);
        $textVariables = $entries[$world['page']['text']]['variables'];
        self::assertIsArray($textVariables);
        self::assertSame('section', $textVariables['context'] ?? null);
        self::assertSame($world['page']['pageId'], $entries[$world['page']['title']]['item_id']);
        self::assertSame(1, $entries[$world['record']['unit']]['expected_version']);
    }

    public function testTheDefaultStatusListsOnlyWhatIsMissingAndTheFiltersNarrowTheList(): void
    {
        $world = $this->worlds('filter');
        $token = $this->loginAsQaAdmin();
        $this->setPageTitle($world['page']['page'], self::TARGET, 'Title');

        $missing = $this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK]));
        $all = $this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK, 'status' => 'all']));
        $pages = $this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK, 'status' => 'all', 'kind' => 'page']));
        $sections = $this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK, 'status' => 'all', 'kind' => 'section']));
        $paged = $this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK, 'status' => 'all', 'per_page' => 2, 'page' => 3]));

        self::assertSame(5, $missing['total'], 'The translated title is no longer missing.');
        self::assertSame(6, $all['total']);
        self::assertSame(1, $pages['total'], 'The title is the one text of the page; the text of its section is a text of the section.');
        self::assertSame(1, $sections['total']);
        self::assertSame(6, $paged['total']);
        self::assertCount(2, self::asArray($paged['entries']));
        self::assertSame(3, $paged['page']);
        self::assertSame(2, $paged['per_page']);
    }

    public function testTheSummaryAnswerFollowsThePublishedSchema(): void
    {
        $this->worlds('summary');

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '/summary', null, $this->loginAsQaAdmin()));
        $this->assertLastResponseMatchesSchema('responses/admin/translations/summary');

        self::assertSame(self::SOURCE, $data['default_language_id']);
        $languages = self::asList($data['languages']);
        self::assertNotSame([], $languages);
        $ids = array_map(static fn (mixed $language): mixed => is_array($language) ? ($language['language_id'] ?? null) : null, $languages);

        self::assertNotContains(self::SOURCE, $ids, 'The default language is the source, not a target.');
        self::assertContains(self::TARGET, $ids);
    }

    public function testTheUnpublishedAnswerFollowsThePublishedSchema(): void
    {
        $world = $this->worlds('unpublished');

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '/unpublished', null, $this->loginAsQaAdmin()));
        $this->assertLastResponseMatchesSchema('responses/admin/translations/unpublished');

        $row = null;
        foreach (self::asList($data['pages']) as $page) {
            $page = self::asArray($page);
            if ($page['page_id'] === $world['page']['pageId']) {
                $row = $page;
            }
        }
        self::assertNotNull($row, 'The page that was never published is listed.');
        self::assertSame(['page_id', 'keyword', 'title', 'languages', 'changed_units', 'can_publish', 'locked_by'], array_keys($row));
        self::assertTrue($row['can_publish']);
    }

    // -- The checks on the request ---------------------------------------------------------------------------------

    public function testABadQueryIsOneRefusalWithItsReason(): void
    {
        $token = $this->loginAsQaAdmin();

        foreach ([
            'no language' => [[], 'invalid_language'],
            'language 0' => [['language_id' => 0], 'invalid_language'],
            'an unknown language' => [['language_id' => 99999], 'invalid_language'],
            'a word as language' => [['language_id' => 'abc'], 'invalid_language'],
        ] as $label => [$query, $reason]) {
            $envelope = $this->entries($token, $query);
            $this->assertEnvelope400($envelope);
            self::assertSame($reason, $envelope['error'] ?? null, $label);
            self::assertSame($reason, self::asArray($envelope['data'] ?? null)['code'] ?? null, $label);
        }

        foreach ([
            'an unknown kind' => ['kind' => 'photo'],
            'an unknown status' => ['status' => 'done'],
            'a query of one character' => ['q' => 'a'],
            'a query of 101 characters' => ['q' => str_repeat('x', 101)],
            'page 0' => ['page' => 0],
            'per page 0' => ['per_page' => 0],
            'per page 101' => ['per_page' => 101],
            'per page a word' => ['per_page' => 'many'],
        ] as $label => $extra) {
            $envelope = $this->entries($token, ['language_id' => self::TARGET] + $extra);
            $this->assertEnvelope400($envelope);
            self::assertIsString($envelope['error'] ?? null, $label . ' is answered with a reason');
            self::assertNotSame('invalid_language', $envelope['error'], $label . ' is not a problem of the language');
        }
    }

    public function testABadSaveRequestIsRefusedBeforeAnythingIsRead(): void
    {
        $token = $this->loginAsQaAdmin();
        $entry = ['unit_id' => TranslationUnitId::text(TranslationKind::PAGE, 1, 'title'), 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null];

        foreach ([
            'no entries' => ['language_id' => self::TARGET, 'entries' => []],
            'no language' => ['entries' => [$entry]],
            'language 0' => ['language_id' => 0, 'entries' => [$entry]],
            'an unknown field' => ['language_id' => self::TARGET, 'entries' => [$entry + ['extra' => 1]]],
            'a hash that is no hash' => ['language_id' => self::TARGET, 'entries' => [['source_hash' => 'XYZ'] + $entry]],
            'a value that is no text' => ['language_id' => self::TARGET, 'entries' => [['value' => 5] + $entry]],
            'an unknown answer about queued jobs' => ['language_id' => self::TARGET, 'queued_jobs' => 'burn', 'entries' => [$entry]],
            '201 texts' => ['language_id' => self::TARGET, 'entries' => array_fill(0, 201, $entry)],
            'a version of 0' => ['language_id' => self::TARGET, 'entries' => [['expected_version' => 0] + $entry]],
        ] as $label => $body) {
            $envelope = $this->jsonRequest('PUT', self::BASE . '/entries', $body, $token);
            $this->assertEnvelope400($envelope);
            self::assertSame('request_invalid', $envelope['error'] ?? null, $label);
            self::assertSame('Request validation failed', $envelope['message'] ?? null, $label);
        }


        // The default language is a target only for the global values: a page text in it is no unit of this screen
        $default = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::SOURCE, 'entries' => [$entry]], $token));
        self::assertSame(0, $default['saved']);
        self::assertSame('not_found', self::asArray(self::asList($default['results'])[0] ?? null)['reason'] ?? null);
    }

    // -- The save ----------------------------------------------------------------------------------------------------

    public function testTheScreenReadsThenSavesEveryKindAndEachTextHasItsOwnResult(): void
    {
        $world = $this->worlds('save');
        $token = $this->loginAsQaAdmin();
        $entries = $this->byUnit($this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK])));
        $units = [$world['page']['title'], $world['action']['subject'], $world['menu']['label'], $world['record']['unit']];
        $values = ['Title', 'Subject', 'Legal', 'Record'];

        $claims = [];
        foreach ($units as $index => $unit) {
            $claims[] = $this->claim($entries[$unit], $values[$index]);
        }
        $claims[] = ['unit_id' => TranslationUnitId::text(TranslationKind::PAGE, 99999999, 'title'), 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null];

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => $claims], $token));
        $this->assertLastResponseMatchesSchema('responses/admin/translations/save_result');

        self::assertSame(4, $data['saved']);
        self::assertSame(0, $data['unchanged']);
        self::assertSame(1, $data['refused']);
        self::assertSame([], $data['actions_with_queued_jobs']);
        $results = self::asList($data['results']);
        self::assertSame(
            array_merge($units, [TranslationUnitId::text(TranslationKind::PAGE, 99999999, 'title')]),
            array_map(static fn (mixed $result): mixed => is_array($result) ? ($result['unit_id'] ?? null) : null, $results),
            'The results come in the order of the request.',
        );
        self::assertSame(['unit_id' => TranslationUnitId::text(TranslationKind::PAGE, 99999999, 'title'), 'status' => 'refused', 'reason' => 'not_found'], $results[4]);
        self::assertSame(['unit_id' => $units[0], 'status' => 'saved'], $results[0]);

        // What the save told the hub (read before the next request, which boots a new container and a new recorder).
        $told = $this->tagsSentByTheLastRequest();
        self::assertContains(SyncTag::pageDraft($world['page']['pageId']), $told, 'The editors of the page hear that its draft changed.');
        self::assertContains(SyncTag::NAVIGATION, $told, 'Everybody hears that the navigation changed.');

        // What the screen reads next is what was saved.
        $after = $this->byUnit($this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK, 'status' => 'all'])));
        foreach ($units as $index => $unit) {
            self::assertSame($values[$index], $after[$unit]['target'], $unit);
            self::assertFalse($after[$unit]['missing']);
        }

        // A repeated request changes nothing and says so.
        $again = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => array_slice($claims, 0, 4)], $token));
        self::assertSame(0, $again['saved']);
        self::assertSame(4, $again['unchanged']);
    }

    public function testThePageThatAnotherPersonEditsAnswersPageLockedAndNamesThem(): void
    {
        $world = $this->worlds('lock');
        $holder = $this->personaToken('tf_http_holder', ['admin.access', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess($holder['role'], $world['page']['pageId'], DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $this->lockedPages[] = $world['page']['pageId'];
        $this->service(PageEditLockService::class)->acquire($world['page']['pageId'], $holder['user']);
        $token = $this->loginAsQaAdmin();

        $entries = $this->byUnit($this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK])));
        $lockedBy = self::asArray($entries[$world['page']['title']]['locked_by'] ?? null);
        self::assertSame((int) $holder['user']->getId(), $lockedBy['user_id'] ?? null, 'The screen shows who edits the page.');
        self::assertNull($entries[$world['menu']['label']]['locked_by'], 'Only the texts of a page have an edit lock.');

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', [
            'language_id' => self::TARGET,
            'entries' => [$this->claim($entries[$world['page']['title']], 'Title'), $this->claim($entries[$world['menu']['label']], 'Legal')],
        ], $token));

        self::assertSame(1, $data['saved'], 'The text of the locked page is refused; the menu text is saved.');
        self::assertSame(['unit_id' => $world['page']['title'], 'status' => 'refused', 'reason' => 'page_locked'], self::asList($data['results'])[0]);
    }

    // -- One unit per stored text, written through a page that shows it (P1-A8) ----------------------------------------

    public function testTheEditorWhoMayUpdateOnlyPageBSeesTheSharedSectionTextAsOneUnitWithPageBAsItsContext(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_http_unit', 'Gemeinsam ' . self::MARK);
        $editor = $this->sharedEditor('unit_r', $world);
        $viewer = $this->sharedEditor('unit_viewer', $world, false);
        $query = ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK];

        $asEditor = $this->byUnit($this->assertEnvelopeSuccess($this->entries($editor['token'], $query)));
        self::assertSame([$world['unit']], array_keys($asEditor), 'Two pages show the text and it is one unit.');
        self::assertTrue($asEditor[$world['unit']]['can_update']);
        self::assertSame($world['pageAId'], $asEditor[$world['unit']]['page_id'], 'It is listed under the first page the person may read.');
        self::assertSame([$world['pageBId']], $asEditor[$world['unit']]['context_page_ids'], 'The person may write it through page B only.');

        $asAdmin = $this->byUnit($this->assertEnvelopeSuccess($this->entries($this->loginAsQaAdmin(), $query)));
        self::assertSame([$world['unit']], array_keys($asAdmin), 'The same unit for a person who may write through both pages.');
        self::assertSame([$world['pageAId'], $world['pageBId']], $asAdmin[$world['unit']]['context_page_ids']);

        $asViewer = $this->byUnit($this->assertEnvelopeSuccess($this->entries($viewer['token'], $query)));
        self::assertSame([$world['unit']], array_keys($asViewer), 'A person who may only read sees the same listing.');
        self::assertFalse($asViewer[$world['unit']]['can_update']);
        self::assertSame([], $asViewer[$world['unit']]['context_page_ids']);
        self::assertSame($asEditor[$world['unit']]['source_hash'], $asViewer[$world['unit']]['source_hash']);
    }

    #[TestDox('A save through page B works; through page A, which the person may only read, it is refused no_right (the 403 of the screen) and nothing changes')]
    public function testASaveThroughPageBWorksAndThroughPageAIsRefusedNoRightAs403(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_http_ctx', 'Gemeinsam ' . self::MARK);
        $editor = $this->sharedEditor('ctx_r', $world);
        $entry = $this->sharedEntry($editor['token'], $world['unit']);
        $versions = [$this->draftVersionOf($world['pageAId']), $this->draftVersionOf($world['pageBId'])];

        self::assertSame(
            ['unit_id' => $world['unit'], 'status' => 'refused', 'reason' => 'no_right'],
            $this->saveThrough($editor['token'], $entry, 'Shared', $world['pageAId']),
            'Page A is no context the person may write through.',
        );
        self::assertNull($this->storedSectionText($world['sectionId'], self::TARGET), 'The refused save wrote nothing.');
        self::assertSame($versions, [$this->draftVersionOf($world['pageAId']), $this->draftVersionOf($world['pageBId'])], 'It raised no draft version.');

        self::assertSame(
            ['unit_id' => $world['unit'], 'status' => 'refused', 'reason' => 'no_right'],
            $this->saveThrough($editor['token'], $entry, 'Shared', 987654321),
            'A page that does not show the section is no context either.',
        );

        self::assertSame(['unit_id' => $world['unit'], 'status' => 'saved'], $this->saveThrough($editor['token'], $entry, 'Shared', $world['pageBId']));
        self::assertSame('Shared', $this->storedSectionText($world['sectionId'], self::TARGET));
        self::assertSame([$versions[0] + 1, $versions[1] + 1], [$this->draftVersionOf($world['pageAId']), $this->draftVersionOf($world['pageBId'])], 'The save through B raised the draft of both pages that show the text.');

        // A save that names no context goes through the first page the person may update
        $again = $this->sharedEntry($editor['token'], $world['unit']);
        self::assertSame(['unit_id' => $world['unit'], 'status' => 'saved'], $this->saveThrough($editor['token'], $again, 'Shared again', null));
        self::assertSame('Shared again', $this->storedSectionText($world['sectionId'], self::TARGET));
    }

    #[TestDox('A save through page B while another editor holds the edit lock of page B answers page_locked; the lock of a page the text is not written through does not count')]
    public function testASaveThroughPageBWhileAnotherEditorHoldsItsLockAnswersPageLocked(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_http_lockb', 'Gemeinsam ' . self::MARK);
        $editor = $this->sharedEditor('lockb_r', $world);
        $holder = $this->personaWithPageRights('lockb_holder', ['admin.access', 'admin.page.read', 'admin.page.update'], [$world['pageBId'] => DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE]);
        $this->lockedPages[] = $world['pageBId'];
        $this->service(PageEditLockService::class)->acquire($world['pageBId'], $holder['user']);

        $entry = $this->sharedEntry($editor['token'], $world['unit']);
        $versionOfB = $this->draftVersionOf($world['pageBId']);

        self::assertSame(
            ['unit_id' => $world['unit'], 'status' => 'refused', 'reason' => 'page_locked'],
            $this->saveThrough($editor['token'], $entry, 'Shared', $world['pageBId']),
        );
        self::assertNull($this->storedSectionText($world['sectionId'], self::TARGET));
        self::assertSame($versionOfB, $this->draftVersionOf($world['pageBId']));

        // Page A shows the same text and is free: a person who writes through A is not stopped by the lock of B
        $admin = $this->loginAsQaAdmin();
        $adminEntry = $this->sharedEntry($admin, $world['unit']);
        self::assertSame(['unit_id' => $world['unit'], 'status' => 'saved'], $this->saveThrough($admin, $adminEntry, 'Shared by admin', $world['pageAId']));
        self::assertSame('Shared by admin', $this->storedSectionText($world['sectionId'], self::TARGET));
    }

    #[TestDox('Of two competing writes of the same text, one through page A and one through page B, the second answers target_changed and the first text stays')]
    public function testOfTwoCompetingWritesThroughPageAAndPageBTheSecondAnswersTargetChanged(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_http_race', 'Gemeinsam ' . self::MARK);
        $editor = $this->sharedEditor('race_r', $world);
        $admin = $this->loginAsQaAdmin();

        // Both saw the text missing in English
        $seenByAdmin = $this->sharedEntry($admin, $world['unit']);
        $seenByEditor = $this->sharedEntry($editor['token'], $world['unit']);
        self::assertSame($seenByAdmin['target_hash'], $seenByEditor['target_hash']);

        self::assertSame(['unit_id' => $world['unit'], 'status' => 'saved'], $this->saveThrough($admin, $seenByAdmin, 'Von A', $world['pageAId']));
        self::assertSame(
            ['unit_id' => $world['unit'], 'status' => 'refused', 'reason' => 'target_changed'],
            $this->saveThrough($editor['token'], $seenByEditor, 'Von B', $world['pageBId']),
            'The second writer saw the text before the first one changed it.',
        );
        self::assertSame('Von A', $this->storedSectionText($world['sectionId'], self::TARGET), 'The first write stays.');

        $current = $this->sharedEntry($editor['token'], $world['unit']);
        self::assertSame('Von A', $current['target'], 'The screen of the second writer now shows the text of the first.');
        self::assertSame(['unit_id' => $world['unit'], 'status' => 'saved'], $this->saveThrough($editor['token'], $current, 'Von B', $world['pageBId']), 'Seeing the new text, the second writer may replace it.');
        self::assertSame('Von B', $this->storedSectionText($world['sectionId'], self::TARGET));
    }

    #[TestDox('A role that may only read sees the same listing and gets 403 on save and on import')]
    public function testAReadOnlyRoleSeesTheSameListingAndGets403OnSaveAndImport(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_http_ro', 'Gemeinsam ' . self::MARK);
        $viewer = $this->sharedEditor('ro_viewer', $world, false);
        $admin = $this->loginAsQaAdmin();

        $asViewer = $this->sharedEntry($viewer['token'], $world['unit']);
        $asAdmin = $this->sharedEntry($admin, $world['unit']);
        self::assertSame($asAdmin['unit_id'], $asViewer['unit_id']);
        self::assertSame($asAdmin['source'], $asViewer['source'], 'The viewer reads the same text.');
        self::assertFalse($asViewer['can_update']);

        $this->assertEnvelope403($this->jsonRequest('PUT', self::BASE . '/entries', [
            'language_id' => self::TARGET,
            'entries' => [$this->claim($asViewer, 'Shared') + ['context_page_id' => $world['pageBId']]],
        ], $viewer['token']));

        $csv = "unit_id,kind,source,target,source_locale,target_locale\n" . $world['unit'] . ",section,a,b,de-CH,en-GB\n";
        $this->client->request(
            'POST',
            self::BASE . '/import/apply',
            ['accept' => '[]', 'context_page_id' => (string) $world['pageBId']],
            ['file' => $this->upload($csv, 'shared.csv')],
            ['HTTP_Authorization' => 'Bearer ' . $viewer['token']],
        );
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), 'The import writes, so it is refused as the save is.');
        self::assertNull($this->storedSectionText($world['sectionId'], self::TARGET), 'Neither wrote anything.');
    }

    // -- The permission matrix (A1) ----------------------------------------------------------------------------------

    public function testTheMatrixOfEveryRouteIsAdminOnlyAndAnonymousIsRefused(): void
    {
        $this->worlds('matrix');
        $body = ['language_id' => self::TARGET, 'entries' => [['unit_id' => TranslationUnitId::text(TranslationKind::PAGE, 99999999, 'title'), 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null]]];

        $this->assertAdminOnlyMatrix('GET', self::BASE . '/entries?language_id=' . self::TARGET);
        $this->assertAdminOnlyMatrix('GET', self::BASE . '/summary');
        $this->assertAdminOnlyMatrix('GET', self::BASE . '/unpublished');
        $this->assertAdminOnlyMatrix('PUT', self::BASE . '/entries', $body);
    }

    public function testToReadTheScreenOnePermissionIsNeededAndItShowsNothingWithoutGrants(): void
    {
        $this->worlds('reads');

        // The seeded read-only persona of the language area (role `qa_read_language`: `admin.access` and `admin.language.read`).
        $seeded = $this->assertEnvelopeSuccess($this->entries(
            $this->loginAs(QaBaselineFixture::readPersonaEmail('admin.language.read')),
            ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK],
        ));
        self::assertSame(0, $seeded['total'], 'qa.read.language is let in and sees no text: it holds no read right on any item.');
        self::assertSame([], $seeded['entries']);

        $reader = $this->personaToken('tf_http_reader', ['admin.access', 'admin.language.read']);

        $entries = $this->assertEnvelopeSuccess($this->entries($reader['token'], ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK]));
        self::assertSame(0, $entries['total'], 'The permission opens the route, the rights of each item decide what is listed.');
        self::assertSame([], $entries['entries']);
        $summary = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '/summary', null, $reader['token']));
        foreach (self::asList($summary['languages']) as $language) {
            self::assertSame([], self::asArray($language)['kinds'] ?? null, 'No kind is listed: nothing is readable.');
        }
        $unpublished = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '/unpublished', null, $reader['token']));
        self::assertSame([], $unpublished['pages']);

        // Any owner's read right opens the screen (decided 2026-12-09); a caller with none of them is refused
        $withoutIt = $this->personaToken('tf_http_no_language', ['admin.access', 'admin.page.read', 'admin.action.read', 'admin.navigation.read', 'admin.data.read']);
        foreach (['/entries?language_id=' . self::TARGET, '/summary', '/unpublished'] as $path) {
            $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . $path, null, $withoutIt['token']));
        }
        $nothing = $this->personaToken('tf_http_no_read', ['admin.access']);
        foreach (['/entries?language_id=' . self::TARGET, '/summary', '/unpublished'] as $path) {
            $this->assertEnvelope403($this->jsonRequest('GET', self::BASE . $path, null, $nothing['token']));
        }
    }

    public function testToSaveAnyOneOfFourPermissionsOpensTheRouteAndTheRightsOfEachTextDecide(): void
    {
        $world = $this->worlds('writes');
        $admin = $this->loginAsQaAdmin();
        $entries = $this->byUnit($this->assertEnvelopeSuccess($this->entries($admin, ['language_id' => self::TARGET, 'q' => self::MARK])));
        $claims = [
            $this->claim($entries[$world['page']['title']], 'Title'),
            $this->claim($entries[$world['action']['subject']], 'Subject'),
            $this->claim($entries[$world['menu']['label']], 'Legal'),
            $this->claim($entries[$world['record']['unit']], 'Record'),
        ];

        foreach (['admin.page.update', 'admin.action.update', 'admin.navigation.update', 'admin.data.read'] as $permission) {
            $persona = $this->personaToken('tf_http_' . str_replace('.', '_', $permission), ['admin.access', $permission]);
            $data = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => $claims], $persona['token']));
            self::assertSame(0, $data['saved'], $permission . ' opens the route, but no text is the caller\'s to write.');
            foreach (self::asList($data['results']) as $result) {
                self::assertSame('no_right', self::asArray($result)['reason'] ?? null, $permission);
            }
        }

        $readsOnly = $this->personaToken('tf_http_read_only', ['admin.access', 'admin.language.read', 'admin.page.read', 'admin.action.read', 'admin.navigation.read']);
        $this->assertEnvelope403($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => $claims], $readsOnly['token']));

        // A person with the right to update one page and nothing else saves that page's text and is refused the rest.
        $writer = $this->personaToken('tf_http_page_writer', ['admin.access', 'admin.language.read', 'admin.page.read', 'admin.page.update']);
        $this->grants()->grantPageAccess($writer['role'], $world['page']['pageId'], DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE);
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $writer['user']->getId());
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => $claims], $writer['token']));
        self::assertSame(1, $data['saved']);
        $statuses = [];
        foreach (self::asList($data['results']) as $result) {
            $result = self::asArray($result);
            $reason = isset($result['reason']) ? self::asString($result['reason']) : '';
            $statuses[self::asString($result['unit_id'] ?? null)] = self::asString($result['status'] ?? null) . ':' . $reason;
        }
        self::assertSame('saved:', $statuses[$world['page']['title']]);
        self::assertSame('refused:no_right', $statuses[$world['action']['subject']]);
        self::assertSame('refused:no_right', $statuses[$world['menu']['label']]);
        self::assertSame('refused:no_right', $statuses[$world['record']['unit']]);
    }

    public function testTheTextsOfOneKindAreListedOnlyToThoseWhoMayReadThatKind(): void
    {
        $world = $this->worlds('kinds');
        $cases = [
            'admin.page.read' => [$world['page']['title'], $world['page']['text']],
            'admin.navigation.read' => [$world['menu']['label']],
        ];

        foreach ($cases as $permission => $expected) {
            $persona = $this->personaToken('tf_http_kind_' . str_replace('.', '_', $permission), ['admin.access', 'admin.language.read', $permission]);
            if ($permission === 'admin.page.read') {
                $this->grants()->grantPageAccess($persona['role'], $world['page']['pageId'], DataAccessSecurityService::PERMISSION_READ);
                $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $persona['user']->getId());
            }
            $data = $this->assertEnvelopeSuccess($this->entries($persona['token'], ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK]));
            $listed = $this->byUnit($data);
            self::assertEqualsCanonicalizing($expected, array_keys($listed), $permission);
            foreach ($listed as $unit => $entry) {
                self::assertFalse($entry['can_update'], $permission . ' lets the person read ' . $unit . ', not save it.');
            }
        }
    }

    public function testAUnitIdOfAnotherKindIsNeverAcceptedAsThisKind(): void
    {
        $world = $this->worlds('ids');
        $token = $this->loginAsQaAdmin();
        // The id of the action with the number of the page: the kind is part of the id.
        $data = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', [
            'language_id' => self::TARGET,
            'entries' => [
                ['unit_id' => TranslationUnitId::menuItem($world['page']['pageId'], 'label'), 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null],
                ['unit_id' => 'record:1:2', 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null],
                ['unit_id' => 'nonsense', 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null],
            ],
        ], $token));

        self::assertSame(0, $data['saved']);
        foreach (self::asList($data['results']) as $result) {
            self::assertSame('not_found', self::asArray($result)['reason'] ?? null);
        }
    }

    // -- P2-A9: the rights of every owner open the screen, one service decides (text store part 2) --------------------

    public function testARoleWithOnlyTheTextReadRightReadsAndExportsOnlyTheGlobalValuesAndMayNotSave(): void
    {
        $this->service(GlobalVariableService::class)->writeEntries([
            ['key' => 'qa_tf_http_site', 'language_id' => self::SOURCE, 'content' => 'Seite ' . self::MARK],
        ]);
        $this->worlds('text_read');
        $reader = $this->personaToken('tf_http_text_read', ['admin.access', 'admin.text.read']);

        $listed = $this->assertEnvelopeSuccess($this->entries($reader['token'], ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK]));
        self::assertNotSame([], $listed['entries']);
        foreach (self::asList($listed['entries']) as $entry) {
            self::assertSame('global', self::asArray($entry)['kind'] ?? null, 'Only the global values are this role\'s units.');
        }
        $this->client->request('GET', self::BASE . '/export?language_id=' . self::TARGET . '&format=csv&status=all', [], [], ['HTTP_Authorization' => 'Bearer ' . $reader['token']]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('text:global:0:qa_tf_http_site', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('text:page:', (string) $this->client->getResponse()->getContent(), 'No page text in the export.');

        $entry = $this->byUnit($listed)['text:global:0:qa_tf_http_site'] ?? null;
        self::assertIsArray($entry);
        $this->assertEnvelope403($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => [$this->claim($entry, 'Site')]], $reader['token']));
        $csv = "unit_id,kind,source,target,source_locale,target_locale\ntext:global:0:qa_tf_http_site,global,a,b,de-CH,en-GB\n";
        $this->client->request('POST', self::BASE . '/import/apply', ['accept' => '[]'], ['file' => $this->upload($csv, 'global.csv')], ['HTTP_Authorization' => 'Bearer ' . $reader['token']]);
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode(), 'The import writes, so it is refused as the save is.');

        $this->service(GlobalVariableService::class)->writeEntries([['key' => 'qa_tf_http_site', 'language_id' => self::SOURCE, 'content' => null]]);
    }

    public function testARoleWithTheTextUpdateRightSavesAGlobalValueInTheDefaultLanguageToo(): void
    {
        $globals = $this->service(GlobalVariableService::class);
        $globals->writeEntries([['key' => 'qa_tf_http_motto', 'language_id' => self::SOURCE, 'content' => 'Motto ' . self::MARK]]);
        $writer = $this->personaToken('tf_http_text_update', ['admin.access', 'admin.text.read', 'admin.text.update']);

        $entry = $this->byUnit($this->assertEnvelopeSuccess($this->entries($writer['token'], ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK])))['text:global:0:qa_tf_http_motto'] ?? null;
        self::assertIsArray($entry);
        $saved = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => [$this->claim($entry, 'Motto EN')]], $writer['token']));
        self::assertSame(1, $saved['saved']);
        self::assertSame('Motto EN', $globals->getGlobalVariableValues(self::TARGET)['qa_tf_http_motto'] ?? null);

        // The default language is a target for the global values: the role edits the German text on this screen too
        $default = $this->byUnit($this->assertEnvelopeSuccess($this->entries($writer['token'], ['language_id' => self::SOURCE, 'status' => 'all', 'q' => self::MARK])))['text:global:0:qa_tf_http_motto'] ?? null;
        self::assertIsArray($default);
        $saved = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::SOURCE, 'entries' => [$this->claim($default, 'Motto DE ' . self::MARK)]], $writer['token']));
        self::assertSame(1, $saved['saved']);
        self::assertSame('Motto DE ' . self::MARK, $globals->getGlobalVariableValues(self::SOURCE)['qa_tf_http_motto'] ?? null);

        $globals->writeEntries([
            ['key' => 'qa_tf_http_motto', 'language_id' => self::SOURCE, 'content' => null],
            ['key' => 'qa_tf_http_motto', 'language_id' => self::TARGET, 'content' => null],
        ]);
    }

    public function testARoleWithTheAssetReadRightListsTheAltOfTheAssetItMayViewAndNotTheOther(): void
    {
        $admin = ['HTTP_Authorization' => 'Bearer ' . $this->loginAsQaAdmin()];
        $ids = [];
        foreach (['seen', 'hidden'] as $name) {
            $this->client->request('POST', '/cms-api/v1/admin/assets', [
                'name' => 'qa-tf-http-' . $name,
                'translations' => (string) json_encode([['language_id' => self::SOURCE, 'alt' => 'Bild ' . $name . ' ' . self::MARK]]),
            ], ['file' => AssetFixtures::upload('qa-tf-http-' . $name . '.png', AssetFixtures::png('qa-tf-http-' . $name))], $admin);
            $ids[$name] = self::coerceInt(self::asArray(self::asArray(json_decode((string) $this->client->getResponse()->getContent(), true))['data'] ?? null)['id'] ?? null);
        }
        $viewer = $this->personaToken('tf_http_asset_read', ['admin.access', 'admin.asset.read']);
        $this->grants()->grantAssetAccess($viewer['role'], $ids['seen'], DataAccessSecurityService::PERMISSION_READ);
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $viewer['user']->getId());

        $units = array_keys($this->byUnit($this->assertEnvelopeSuccess($this->entries($viewer['token'], ['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK]))));
        self::assertSame(['text:asset:' . $ids['seen'] . ':alt'], $units, 'The alt of the asset it may view, not the other one.');

        foreach ($ids as $id) {
            $this->client->request('DELETE', '/cms-api/v1/admin/assets/' . $id, [], [], $admin);
        }
    }
}

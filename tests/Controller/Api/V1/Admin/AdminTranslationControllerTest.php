<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Controller\Api\V1\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Service\CMS\Admin\PageEditLockService;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNotifier;
use App\Service\Sync\SyncTag;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\MercureTestRecorder;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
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
            ['unit_id', 'kind', 'item_id', 'item_label', 'context', 'format', 'field_type', 'field_name', 'variables', 'source', 'source_hash', 'target', 'target_hash', 'missing', 'can_update', 'locked_by', 'expected_version'],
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
        $paged = $this->assertEnvelopeSuccess($this->entries($token, ['language_id' => self::TARGET, 'q' => self::MARK, 'status' => 'all', 'per_page' => 2, 'page' => 3]));

        self::assertSame(5, $missing['total'], 'The translated title is no longer missing.');
        self::assertSame(6, $all['total']);
        self::assertSame(2, $pages['total']);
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
        self::assertNotContains(1, $ids, 'The language-independent row is no language of the screen.');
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
            'language-independent' => [['language_id' => 1], 'invalid_language'],
            'the default language' => [['language_id' => self::SOURCE], 'invalid_language'],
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
        $entry = ['unit_id' => 'page:1:field:title', 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null];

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
            self::assertSame('Request validation failed', $envelope['error'] ?? null, $label);
        }

        $independent = $this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => 1, 'entries' => [$entry]], $token);
        $this->assertEnvelope400($independent);
        self::assertSame('language_independent_not_translatable', $independent['error'] ?? null, 'No text is saved under the language-independent row.');

        $default = $this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::SOURCE, 'entries' => [$entry]], $token);
        $this->assertEnvelope400($default);
        self::assertSame('invalid_language', $default['error'] ?? null);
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
        $claims[] = ['unit_id' => 'page:99999999:field:title', 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null];

        $data = $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => $claims], $token));
        $this->assertLastResponseMatchesSchema('responses/admin/translations/save_result');

        self::assertSame(4, $data['saved']);
        self::assertSame(0, $data['unchanged']);
        self::assertSame(1, $data['refused']);
        self::assertSame([], $data['actions_with_queued_jobs']);
        $results = self::asList($data['results']);
        self::assertSame(
            array_merge($units, ['page:99999999:field:title']),
            array_map(static fn (mixed $result): mixed => is_array($result) ? ($result['unit_id'] ?? null) : null, $results),
            'The results come in the order of the request.',
        );
        self::assertSame(['unit_id' => 'page:99999999:field:title', 'status' => 'refused', 'reason' => 'not_found'], $results[4]);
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

    // -- The permission matrix (A1) ----------------------------------------------------------------------------------

    public function testTheMatrixOfEveryRouteIsAdminOnlyAndAnonymousIsRefused(): void
    {
        $this->worlds('matrix');
        $body = ['language_id' => self::TARGET, 'entries' => [['unit_id' => 'page:99999999:field:title', 'value' => 'x', 'source_hash' => '', 'seen_target_hash' => '', 'expected_version' => null]]];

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

        $withoutIt = $this->personaToken('tf_http_no_language', ['admin.access', 'admin.page.read', 'admin.action.read', 'admin.navigation.read', 'admin.data.read']);
        foreach (['/entries?language_id=' . self::TARGET, '/summary', '/unpublished'] as $path) {
            $this->assertEnvelope403($this->jsonRequest('GET', self::BASE . $path, null, $withoutIt['token']));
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

    public function testTheTextsOfOneKindAreListedOnlyToThosWhoMayReadThatKind(): void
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
}

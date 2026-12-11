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
use App\Service\CMS\Translation\Exchange\TranslationExportService;
use App\Service\Security\DataAccessSecurityService;
use App\Tests\Support\AssertsResponseSchema;
use App\Tests\Support\InteractsWithActionPlanning;
use App\Tests\Support\InteractsWithPageRightPersonas;
use App\Tests\Support\InteractsWithTranslations;
use App\Tests\Support\QaWebTestCase;
use App\Tests\Support\Security\PermissionMatrixProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The export and import routes of the Translations screen (contracts C11 and C12): permissions, schema and a small
 * round trip through the HTTP layer; and the text of a section that two pages show, exported under one page and applied
 * through another (P1-A8): the context is named at apply time, and its page, rights, lock and the text are judged again
 * then, before a row is written.
 */
#[Group('security')]
final class AdminTranslationExchangeControllerTest extends QaWebTestCase
{
    use AssertsResponseSchema;
    use InteractsWithActionPlanning;
    use InteractsWithPageRightPersonas;
    use InteractsWithTranslations;
    use PermissionMatrixProvider;

    private const BASE = '/cms-api/v1/admin/translations';
    private const MARK = 'qa-tf-http-ex';

    protected EntityManagerInterface $em;

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var list<int> */
    private array $lockedPages = [];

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
        foreach ($this->lockedPages as $pageId) {
            $this->service(PageEditLockService::class)->forget($pageId);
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

    /** The XLIFF file of the section texts the person may read, in English. */
    private function sharedExport(string $token): string
    {
        $this->client->request(
            'GET',
            self::BASE . '/export?language_id=' . self::TARGET . '&format=xliff&kind=section&status=all',
            [],
            [],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        $response = $this->client->getResponse();
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return (string) $response->getContent();
    }

    /** The file with the target of one line filled in (the lines of a missing text have an empty target). */
    private function withTarget(string $xml, string $unit, string $target): string
    {
        $filled = preg_replace(
            '/(<trans-unit id="' . preg_quote($unit, '/') . '"[^>]*>.*?<target[^>]*>)(.*?)(<\/target>)/s',
            '${1}' . $target . '${3}',
            $xml,
            1,
        );
        self::assertIsString($filled);
        self::assertStringContainsString($target, $filled);

        return $filled;
    }

    /**
     * Preview or apply a file through a page.
     *
     * @param 'preview'|'apply' $route
     * @param list<string> $accept
     * @return array<string, mixed>
     */
    private function importThrough(string $route, string $token, string $xml, ?int $contextPageId, array $accept = []): array
    {
        $parameters = $route === 'apply' ? ['accept' => json_encode($accept, JSON_THROW_ON_ERROR)] : [];
        if ($contextPageId !== null) {
            $parameters['context_page_id'] = (string) $contextPageId;
        }
        $this->client->request('POST', self::BASE . '/import/' . $route, $parameters, ['file' => $this->upload($xml, 'shared.xlf')], ['HTTP_Authorization' => 'Bearer ' . $token]);

        return $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
    }

    /**
     * The status and reason of one unit in the lines of a preview or the results of an apply.
     *
     * @param array<string, mixed> $data
     * @return array{status: string, reason: string|null}
     */
    private function verdictOf(array $data, string $unit): array
    {
        foreach (self::asList($data['lines'] ?? $data['results'] ?? null) as $line) {
            $line = self::asArray($line);
            if (($line['unit_id'] ?? null) === $unit) {
                return ['status' => self::asString($line['status'] ?? null), 'reason' => isset($line['reason']) ? self::asString($line['reason']) : null];
            }
        }
        self::fail('No line for ' . $unit);
    }

    private function storedSectionText(int $sectionId): ?string
    {
        $value = $this->em->getConnection()->fetchOne(
            "SELECT content FROM texts WHERE id_text_owner_kinds = " . LookupCodeSql::textOwnerKindId("'section'") . " AND owner_id = ? AND text_key = 'text' AND id_languages = ?",
            [$sectionId, self::TARGET],
        );

        return $value === false ? null : self::coerceString($value);
    }

    /** @return list<int> the draft versions of pages A and B */
    private function draftVersions(int $pageAId, int $pageBId): array
    {
        return array_map(
            fn (int $pageId): int => self::coerceInt($this->em->getConnection()->fetchOne('SELECT draft_version FROM pages WHERE id = ?', [$pageId])),
            [$pageAId, $pageBId],
        );
    }

    #[TestDox('A file exported under read-only page A is applied through writable page B and refused through page A; the preview judges it for the context it is given')]
    public function testAFileExportedUnderReadOnlyPageAIsAppliedThroughWritablePageBAndRefusedThroughPageA(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_http_ex_ctx', 'Gemeinsam ' . self::MARK);
        $editor = $this->sharedEditor('ex_ctx_r', $world);

        $xml = $this->sharedExport($editor['token']);
        self::assertSame(1, substr_count($xml, 'trans-unit id="' . $world['unit'] . '"'), 'The file holds the text once, though two pages show it.');
        $file = $this->withTarget($xml, $world['unit'], 'Hello shared');
        $versions = $this->draftVersions($world['pageAId'], $world['pageBId']);

        self::assertSame(['status' => 'refused', 'reason' => 'no_right'], $this->verdictOf($this->importThrough('preview', $editor['token'], $file, $world['pageAId']), $world['unit']), 'Page A is no context the person may write through.');
        self::assertSame(['status' => 'new', 'reason' => null], $this->verdictOf($this->importThrough('preview', $editor['token'], $file, $world['pageBId']), $world['unit']));
        self::assertSame(['status' => 'new', 'reason' => null], $this->verdictOf($this->importThrough('preview', $editor['token'], $file, null), $world['unit']), 'Without a context the page the editor writes through is used.');

        $underA = $this->importThrough('apply', $editor['token'], $file, $world['pageAId']);
        self::assertSame(0, $underA['saved']);
        self::assertSame(['status' => 'refused', 'reason' => 'no_right'], $this->verdictOf($underA, $world['unit']));
        self::assertNull($this->storedSectionText($world['sectionId']), 'Nothing was written through page A.');
        self::assertSame($versions, $this->draftVersions($world['pageAId'], $world['pageBId']), 'No draft version moved.');

        $underB = $this->importThrough('apply', $editor['token'], $file, $world['pageBId']);
        self::assertSame(1, $underB['saved']);
        self::assertSame(['status' => 'saved', 'reason' => null], $this->verdictOf($underB, $world['unit']));
        self::assertSame('Hello shared', $this->storedSectionText($world['sectionId']));
        self::assertSame([$versions[0] + 1, $versions[1] + 1], $this->draftVersions($world['pageAId'], $world['pageBId']), 'The drafts of both pages that show the text moved on.');

        $again = $this->importThrough('apply', $editor['token'], $file, $world['pageBId']);
        self::assertSame(0, $again['saved'], 'The same file again is harmless.');
        self::assertSame(['status' => 'unchanged', 'reason' => null], $this->verdictOf($again, $world['unit']));
        self::assertSame([$versions[0] + 1, $versions[1] + 1], $this->draftVersions($world['pageAId'], $world['pageBId']));
    }

    #[TestDox('A file made before another write changed the text is target_changed and writes nothing, unless the person accepts the conflict')]
    public function testAFileMadeBeforeAnotherWriteChangedTheTextIsStaleAndWritesNothing(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_http_ex_stale', 'Gemeinsam ' . self::MARK);
        $editor = $this->sharedEditor('ex_stale_r', $world);
        $admin = $this->loginAsQaAdmin();
        $file = $this->withTarget($this->sharedExport($editor['token']), $world['unit'], 'From the file');

        // Meanwhile somebody saves the text through page A
        $entries = $this->assertEnvelopeSuccess($this->jsonRequest('GET', self::BASE . '/entries?' . http_build_query(['language_id' => self::TARGET, 'status' => 'all', 'q' => self::MARK]), null, $admin));
        $entry = null;
        foreach (self::asList($entries['entries'] ?? null) as $candidate) {
            if (self::asArray($candidate)['unit_id'] === $world['unit']) {
                $entry = self::asArray($candidate);
            }
        }
        self::assertNotNull($entry);
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', self::BASE . '/entries', ['language_id' => self::TARGET, 'entries' => [[
            'unit_id' => $world['unit'],
            'value' => 'From admin',
            'source_hash' => $entry['source_hash'],
            'seen_target_hash' => $entry['target_hash'],
            'expected_version' => null,
            'context_page_id' => $world['pageAId'],
        ]]], $admin));
        $versions = $this->draftVersions($world['pageAId'], $world['pageBId']);

        self::assertSame(['status' => 'target_changed', 'reason' => null], $this->verdictOf($this->importThrough('preview', $editor['token'], $file, $world['pageBId']), $world['unit']));

        $stale = $this->importThrough('apply', $editor['token'], $file, $world['pageBId']);
        self::assertSame(0, $stale['saved']);
        self::assertSame(['status' => 'refused', 'reason' => 'target_changed'], $this->verdictOf($stale, $world['unit']));
        self::assertSame('From admin', $this->storedSectionText($world['sectionId']), 'The stale line wrote nothing.');
        self::assertSame($versions, $this->draftVersions($world['pageAId'], $world['pageBId']), 'No draft version moved: the line failed before a row was written.');

        $accepted = $this->importThrough('apply', $editor['token'], $file, $world['pageBId'], [$world['unit']]);
        self::assertSame(1, $accepted['saved'], 'A person who accepts the conflict writes over the text.');
        self::assertSame('From the file', $this->storedSectionText($world['sectionId']));
    }

    #[TestDox('The page, the right and the edit lock of the context are judged again when the file is applied, before a row is written')]
    public function testTheContextIsJudgedAgainAtApplyTimeBeforeARowIsWritten(): void
    {
        $world = $this->sharedSectionWorld('qa_tf_http_ex_again', 'Gemeinsam ' . self::MARK);
        $editor = $this->sharedEditor('ex_again_r', $world);
        $holder = $this->personaWithPageRights('ex_again_holder', ['admin.access', 'admin.page.read', 'admin.page.update'], [$world['pageBId'] => DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE]);
        $file = $this->withTarget($this->sharedExport($editor['token']), $world['unit'], 'Hello shared');
        $versions = $this->draftVersions($world['pageAId'], $world['pageBId']);
        self::assertSame('new', $this->verdictOf($this->importThrough('preview', $editor['token'], $file, $world['pageBId']), $world['unit'])['status'], 'The file is good when it is previewed.');

        // The lock: another editor opens page B
        $this->lockedPages[] = $world['pageBId'];
        $this->service(PageEditLockService::class)->acquire($world['pageBId'], $holder['user']);
        $locked = $this->importThrough('apply', $editor['token'], $file, $world['pageBId']);
        self::assertSame(['status' => 'refused', 'reason' => 'page_locked'], $this->verdictOf($locked, $world['unit']));
        $this->service(PageEditLockService::class)->forget($world['pageBId']);

        // The right: the person loses the right to update page B
        $this->em->getConnection()->executeStatement(
            'UPDATE role_data_access SET crud_permissions = ? WHERE id_roles = ? AND resource_id = ?',
            [DataAccessSecurityService::PERMISSION_READ, $editor['role']->getId(), $world['pageBId']],
        );
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $editor['user']->getId());
        $revoked = $this->importThrough('apply', $editor['token'], $file, $world['pageBId']);
        self::assertSame(['status' => 'refused', 'reason' => 'no_right'], $this->verdictOf($revoked, $world['unit']));
        $this->em->getConnection()->executeStatement(
            'UPDATE role_data_access SET crud_permissions = ? WHERE id_roles = ? AND resource_id = ?',
            [DataAccessSecurityService::PERMISSION_READ | DataAccessSecurityService::PERMISSION_UPDATE, $editor['role']->getId(), $world['pageBId']],
        );
        $this->service(DataAccessSecurityService::class)->invalidateUserPermissions((int) $editor['user']->getId());

        // The membership: page B no longer shows the text
        $this->em->getConnection()->executeStatement('DELETE FROM rel_pages_sections WHERE id_pages = ?', [$world['pageBId']]);
        $moved = $this->importThrough('apply', $editor['token'], $file, $world['pageBId']);
        self::assertSame(['status' => 'refused', 'reason' => 'no_right'], $this->verdictOf($moved, $world['unit']));

        self::assertNull($this->storedSectionText($world['sectionId']), 'None of the three applies wrote a row.');
        self::assertSame([$versions[0], $versions[1]], $this->draftVersions($world['pageAId'], $world['pageBId']), 'None raised a draft version.');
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
            self::BASE . '/export?language_id=' . self::TARGET . '&format=xliff&status=all',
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

    /**
     * P2-A4 (text store part 2): a unit of every owner kind of part 2 (menu item, navigation settings, asset, action,
     * global value) is listed and exported; the file sent back unedited changes nothing, and an edited line of each kind
     * is applied through its owner.
     */
    public function testAnXliffRoundTripOfEveryOwnerKindOfPart2ChangesNothingUneditedAndAppliesAnEdit(): void
    {
        $token = $this->loginAsQaAdmin();
        $mark = self::MARK . ' p2';
        $db = $this->service(\Doctrine\DBAL\Connection::class);

        $item = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/navigation/menus/web_footer/items', [
            'item_type' => 'group', 'translations' => [['language_id' => self::SOURCE, 'label' => 'Menue ' . $mark]],
        ], $token), Response::HTTP_CREATED);
        $itemId = self::coerceInt(self::asArray($item['item'] ?? null)['id'] ?? null);
        $this->assertEnvelopeSuccess($this->jsonRequest('PUT', '/cms-api/v1/admin/navigation/settings', [
            'translations' => [['language_id' => self::SOURCE, 'logo_alt' => 'Logo ' . $mark]],
        ], $token));
        $this->client->request('POST', '/cms-api/v1/admin/assets', [
            'name' => 'qa-tf-http-ex-p2',
            'translations' => (string) json_encode([['language_id' => self::SOURCE, 'alt' => 'Bild ' . $mark]]),
        ], ['file' => AssetFixtures::upload('qa-tf-http-ex-p2.png', AssetFixtures::png('qa-tf-http-ex-p2'))], ['HTTP_Authorization' => 'Bearer ' . $token]);
        $assetId = self::coerceInt(self::asArray($this->decode($this->client->getResponse())['data'] ?? null)['id'] ?? null);
        $subjectKey = 'block_qatfexblock0001.job_qatfexjob000001.notification.subject';
        $action = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/actions', [
            'name' => 'qa_tf_http_ex_p2',
            'id_action_trigger_types' => self::coerceInt($db->fetchOne("SELECT id FROM lookups WHERE type_code = 'actionTriggerTypes' AND lookup_code = 'finished'")),
            'id_data_tables' => self::coerceInt($db->fetchOne("SELECT id FROM data_tables WHERE name LIKE 'qa%' ORDER BY id LIMIT 1")),
            'config' => ['blocks' => [['key' => 'qatfexblock0001', 'jobs' => [['key' => 'qatfexjob000001', 'job_name' => 'qa_tf_ex', 'notification' => ['notification_types' => 'email', 'recipient' => '{{recipient.email}}', 'subject' => $subjectKey]]]]]],
            'translations' => [['translation_key' => $subjectKey, 'id_languages' => self::SOURCE, 'content' => 'Betreff ' . $mark]],
        ], $token), Response::HTTP_CREATED);
        $actionId = self::coerceInt($action['id'] ?? null);
        $this->service(GlobalVariableService::class)->writeEntries([['key' => 'qa_tf_ex_p2', 'language_id' => self::SOURCE, 'content' => 'Wert ' . $mark]]);

        $units = [
            'text:navigation_item:' . $itemId . ':label' => 'Menu EN',
            'text:navigation_settings:0:logo_alt' => 'Logo EN',
            'text:asset:' . $assetId . ':alt' => 'Picture EN',
            'text:action:' . $actionId . ':' . $subjectKey => 'Subject EN',
            'text:global:0:qa_tf_ex_p2' => 'Value EN',
        ];
        $this->client->request('GET', self::BASE . '/export?language_id=' . self::TARGET . '&format=xliff&status=all', [], [], ['HTTP_Authorization' => 'Bearer ' . $token]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $xml = (string) $this->client->getResponse()->getContent();
        foreach (array_keys($units) as $unit) {
            self::assertStringContainsString('id="' . $unit . '"', $xml, $unit . ' is exported.');
        }

        // Sent back unedited: nothing to apply for these units
        $unedited = $this->importThrough('preview', $token, $xml, null);
        foreach (array_keys($units) as $unit) {
            self::assertNotSame('new', $this->verdictOf($unedited, $unit)['status'], $unit . ' unedited is no change.');
            self::assertNotSame('changed', $this->verdictOf($unedited, $unit)['status'], $unit . ' unedited is no change.');
        }

        // One edit of each kind is applied through its owner
        $edited = $xml;
        foreach ($units as $unit => $target) {
            $edited = $this->withTarget($edited, $unit, $target);
        }
        $preview = $this->importThrough('preview', $token, $edited, null);
        foreach (array_keys($units) as $unit) {
            self::assertSame('new', $this->verdictOf($preview, $unit)['status'], $unit);
        }
        $applied = $this->importThrough('apply', $token, $edited, null);
        foreach (array_keys($units) as $unit) {
            self::assertSame('saved', $this->verdictOf($applied, $unit)['status'], $unit);
        }
        $stored = static fn (string $kind, int $owner, string $key): mixed => $db->fetchOne(
            'SELECT content FROM texts WHERE id_text_owner_kinds = ' . LookupCodeSql::textOwnerKindId('?') . ' AND owner_id = ? AND text_key = ? AND id_languages = ?',
            [$kind, $owner, $key, self::TARGET],
        );
        self::assertSame('Menu EN', $stored('navigation_item', $itemId, 'label'));
        self::assertSame('Logo EN', $stored('navigation_settings', 0, 'logo_alt'));
        self::assertSame('Picture EN', $stored('asset', $assetId, 'alt'));
        self::assertSame('Subject EN', $stored('action', $actionId, $subjectKey));
        self::assertSame('Value EN', $stored('global', 0, 'qa_tf_ex_p2'));

        $this->jsonRequest('DELETE', '/cms-api/v1/admin/navigation/items/' . $itemId, null, $token);
        $this->jsonRequest('PUT', '/cms-api/v1/admin/navigation/settings', ['translations' => []], $token);
        $this->client->request('DELETE', '/cms-api/v1/admin/assets/' . $assetId, [], [], ['HTTP_Authorization' => 'Bearer ' . $token]);
        $this->jsonRequest('DELETE', '/cms-api/v1/admin/actions/' . $actionId, null, $token);
        $this->service(GlobalVariableService::class)->writeEntries([
            ['key' => 'qa_tf_ex_p2', 'language_id' => self::SOURCE, 'content' => null],
            ['key' => 'qa_tf_ex_p2', 'language_id' => self::TARGET, 'content' => null],
        ]);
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

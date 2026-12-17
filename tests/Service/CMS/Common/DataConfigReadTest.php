<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Service\CMS\Common;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\DataRow;
use App\Entity\Page;
use App\Entity\PageRoute;
use App\Entity\Section;
use App\Entity\User;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\PageVersionService;
use App\Service\CMS\DataService;
use App\Service\Core\LookupService;
use App\Tests\Support\Factories\DataTableFactory;
use App\Tests\Support\Factories\PageSectionFactory;
use App\Tests\Support\Factories\UserFactory;
use App\Tests\Support\InteractsWithFormLists;
use App\Tests\Support\QaWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A page whose text section reads a table through a structured `data_config`.
 */
final class DataConfigReadTest extends QaWebTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithFormLists;

    private const LANGUAGE_ID = 1;

    private EntityManagerInterface $em;
    private PageSectionFactory $pages;
    private DataTableFactory $tables;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->em = $this->service(EntityManagerInterface::class);
        $this->pages = new PageSectionFactory(
            $this->em,
            $this->service(ACLService::class),
            $this->service(LookupService::class),
            $this->service(CacheService::class),
        );
        $this->tables = new DataTableFactory($this->em, $this->service(DataService::class));
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_USER_EMAIL]);
        self::assertInstanceOf(User::class, $user);
        $this->userId = (int) $user->getId();
        $this->setUpFormLists();
    }

    public function testPublicFileVariables(): void
    {
        [$cmsPage, , , $form] = $this->declaredList(
            'qa_dc_file',
            [
                'title' => ['style' => 'text-input'],
                'doc' => ['style' => 'file-input'],
            ],
            ['own_entries_only' => '0'],
            false,
        );
        $docInput = $this->em->getRepository(Section::class)->findOneBy(['name' => 'qa_dc_file_in_doc']);
        self::assertInstanceOf(Section::class, $docInput);
        $this->pages->setSectionField($docInput, 'files_public', '1');
        $this->pages->invalidatePageScopedCaches();
        $this->uploadsOf((int) $form->getId());

        $token = $this->loginAsQaUser();
        $path = (string) tempnam(sys_get_temp_dir(), 'qa_dc_file_');
        file_put_contents($path, "public file\n");
        $this->client->request(
            'POST',
            '/cms-api/v1/forms/submit',
            [
                'page_id' => (string) $cmsPage->getId(),
                'section_id' => (string) $form->getId(),
                'title' => 'Photo',
            ],
            ['doc' => new UploadedFile($path, 'photo.txt', null, null, true)],
            ['HTTP_Authorization' => 'Bearer ' . $token],
        );
        $created = $this->assertEnvelopeSuccess($this->decode($this->client->getResponse()));
        $publicId = is_string($created['record_id'] ?? null) ? $created['record_id'] : '';
        self::assertNotSame('', $publicId);

        $table = (string) $form->getId();
        $shown = $this->pageWithConfig('qa_dc_file_shown', [
            'scope' => 'rows',
            'table' => $table,
            'retrieve' => 'last',
            'current_user' => false,
        ], 'Url: {{rows.doc__url}}');
        self::assertStringContainsString('Url: /cms-api/v1/forms/files/' . $publicId . '/doc', $this->pageText($shown));

        $this->pages->setSectionField($docInput, 'files_public', '0');
        $this->pages->invalidatePageScopedCaches();
        $hidden = $this->pageWithConfig('qa_dc_file_hidden', [
            'scope' => 'rows',
            'table' => $table,
            'retrieve' => 'last',
            'current_user' => false,
        ], 'Url: {{rows.doc__url}}');
        $hiddenText = $this->pageText($hidden);
        self::assertStringNotContainsString('/cms-api/v1/forms/files/', $hiddenText);
        self::assertStringContainsString('"content":"Url: "', $hiddenText);
    }

    public function testLimitAndSort(): void
    {
        $table = $this->tables->createTable('qa_dc_limit_sort');
        $this->tables->addRow('qa_dc_limit_sort', ['status' => 'old', 'event_date' => '2027-01-01'], $this->userId);
        $this->tables->addRow('qa_dc_limit_sort', ['status' => 'mid', 'event_date' => '2027-02-01'], $this->userId);
        $this->tables->addRow('qa_dc_limit_sort', ['status' => 'new', 'event_date' => '2027-03-01'], $this->userId);

        $page = $this->pageWithConfig('qa_dc_limit_sort', [
            'scope' => 'rows',
            'table' => 'qa_dc_limit_sort',
            'retrieve' => 'all',
            'current_user' => false,
            'limit' => 2,
            'sort' => [['column' => 'event_date', 'direction' => 'desc']],
        ], 'Seen: {{rows.status}}');

        self::assertStringContainsString('Seen: new,mid', $this->pageText($page));
        unset($table);
    }

    public function testVariableInAFilterValue(): void
    {
        $this->tables->createTable('qa_dc_filter_var');
        $this->tables->addRow('qa_dc_filter_var', ['status' => 'draft', 'event_date' => '2027-01-01'], $this->userId);
        $this->tables->addRow('qa_dc_filter_var', ['status' => 'published', 'event_date' => '2027-01-02'], $this->userId);

        $page = $this->pageWithConfig('qa_dc_filter_var', [
            'scope' => 'rows',
            'table' => 'qa_dc_filter_var',
            'retrieve' => 'all',
            'current_user' => false,
            'limit' => 10,
            'sort' => [['column' => 'record_id', 'direction' => 'asc']],
            'filter' => [
                'mode' => 'and',
                'children' => [
                    ['column' => 'status', 'operator' => 'eq', 'value' => '{{route.status}}'],
                ],
            ],
        ], 'Seen: {{rows.status}}');
        $this->routeFor($page, '/qa_dc_status/{status}', ['status' => '[a-z]+']);
        $this->publish($page);

        $text = $this->resolvedText('/qa_dc_status/draft');
        self::assertStringContainsString('Seen: draft', $text);
        self::assertStringNotContainsString('published', $text);
    }

    public function testTimeRange(): void
    {
        static::mockTime('2027-03-01 12:00:00');
        $this->tables->createTable('qa_dc_time_range');
        $keep = $this->tables->addRow('qa_dc_time_range', ['status' => 'keep', 'event_date' => '2027-02-28'], $this->userId);
        $drop = $this->tables->addRow('qa_dc_time_range', ['status' => 'drop', 'event_date' => '2027-02-26'], $this->userId);
        $this->stamp($keep, '2027-02-28 12:30:00');
        $this->stamp($drop, '2027-02-27 11:00:00');

        $page = $this->pageWithConfig('qa_dc_time_range', [
            'scope' => 'rows',
            'table' => 'qa_dc_time_range',
            'retrieve' => 'all',
            'current_user' => false,
            'limit' => 10,
            'sort' => [['column' => 'record_id', 'direction' => 'asc']],
            'time_range' => 'last_day',
        ], 'Seen: {{rows.status}}');

        $text = $this->pageText($page);
        self::assertStringContainsString('Seen: keep', $text);
        self::assertStringNotContainsString('drop', $text);
    }

    public function testFirstWithoutSortIsOldest(): void
    {
        $this->tables->createTable('qa_dc_first');
        $this->tables->addRow('qa_dc_first', ['status' => 'oldest', 'event_date' => '2027-01-01'], $this->userId);
        $this->tables->addRow('qa_dc_first', ['status' => 'newest', 'event_date' => '2027-02-01'], $this->userId);

        $page = $this->pageWithConfig('qa_dc_first', [
            'scope' => 'rows',
            'table' => 'qa_dc_first',
            'retrieve' => 'first',
            'current_user' => false,
        ], 'Seen: {{rows.status}}');

        self::assertStringContainsString('Seen: oldest', $this->pageText($page));
    }

    public function testTimeRangeBoundsTheCache(): void
    {
        static::mockTime('2027-03-01 12:00:00');
        $this->tables->createTable('qa_dc_time_cache');
        $row = $this->tables->addRow('qa_dc_time_cache', ['status' => 'keep', 'event_date' => '2027-03-01'], $this->userId);
        $this->stamp($row, '2027-03-01 11:30:00');

        $page = $this->pageWithConfig('qa_dc_time_cache', [
            'scope' => 'rows',
            'table' => 'qa_dc_time_cache',
            'retrieve' => 'all',
            'current_user' => false,
            'limit' => 10,
            'sort' => [['column' => 'record_id', 'direction' => 'asc']],
            'time_range' => 'last_hour',
        ], 'Seen: {{rows.status}}');
        $this->publish($page);

        self::assertSame('2027-03-01T12:30:00Z', $this->validUntil($page, null));
        self::assertStringContainsString('Seen: keep', $this->pageText($page));

        static::mockTime('2027-03-01 12:30:00');
        $this->pages->invalidatePageScopedCaches();
        $data = $this->pageData($page, null);
        $sync = is_array($data['sync'] ?? null) ? $data['sync'] : [];
        self::assertStringNotContainsString('Seen: keep', $this->textsOf($data));
        self::assertNotSame('2027-03-01T12:30:00Z', $sync['valid_until'] ?? null);
    }

    public function testTimeRangeForATestUser(): void
    {
        static::mockTime('2027-03-01 12:00:00');
        $factory = new UserFactory(
            $this->em,
            $this->service(UserPasswordHasherInterface::class),
            $this->service(LookupService::class),
            $this->service(\Psr\Clock\ClockInterface::class),
        );
        $testUser = $factory->createUser('qa.dc.clock.test@tpfwb.test');
        $testUser->setIsTest(true);
        $testUser->setTestClockOffsetSeconds(3600);
        $this->em->flush();
        $token = $this->loginAs('qa.dc.clock.test@tpfwb.test');

        $this->tables->createTable('qa_dc_time_user');
        $row = $this->tables->addRow('qa_dc_time_user', ['status' => 'keep', 'event_date' => '2027-03-01'], $this->userId);
        $this->stamp($row, '2027-03-01 11:30:00');

        $page = $this->pageWithConfig('qa_dc_time_user', [
            'scope' => 'rows',
            'table' => 'qa_dc_time_user',
            'retrieve' => 'all',
            'current_user' => false,
            'limit' => 10,
            'sort' => [['column' => 'record_id', 'direction' => 'asc']],
            'time_range' => 'last_day',
        ], 'Seen: {{rows.status}}');
        $this->publish($page);

        self::assertSame('2027-03-02T10:30:00Z', $this->validUntil($page, $token));
    }

    public function testEqualValuesKeepRecordOrder(): void
    {
        $this->tables->createTable('qa_dc_tie');
        $this->tables->addRow('qa_dc_tie', ['status' => 'one', 'event_date' => '2027-03-01'], $this->userId);
        $this->tables->addRow('qa_dc_tie', ['status' => 'two', 'event_date' => '2027-03-01'], $this->userId);
        $this->tables->addRow('qa_dc_tie', ['status' => 'three', 'event_date' => '2027-03-01'], $this->userId);

        $page = $this->pageWithConfig('qa_dc_tie', [
            'scope' => 'rows',
            'table' => 'qa_dc_tie',
            'retrieve' => 'all',
            'current_user' => false,
            'limit' => 2,
            'sort' => [['column' => 'event_date', 'direction' => 'desc']],
        ], 'Seen: {{rows.status}}');

        self::assertStringContainsString('Seen: one,two', $this->pageText($page));
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function pageWithConfig(string $keyword, array $entry, string $text): Page
    {
        $page = $this->pages->createPage($keyword, openAccess: true);
        $section = $this->pages->createSection($keyword . '_text', 'text');
        $this->pages->linkSectionToPage($page, $section, 10);
        $this->pages->setSectionField($section, 'data_config', (string) json_encode([$entry], JSON_THROW_ON_ERROR));
        $this->pages->setSectionField($section, 'text', $text, self::LANGUAGE_ID);
        $this->em->flush();
        $this->pages->invalidatePageScopedCaches();

        return $page;
    }

    /**
     * @param array<string, string> $requirements
     */
    private function routeFor(Page $page, string $pattern, array $requirements): PageRoute
    {
        $route = new PageRoute(new \DateTimeImmutable('now'));
        $route->setPage($page);
        $route->setPathPattern($pattern);
        $route->setRequirements($requirements);
        $route->setIsCanonical(true);
        $route->setIsActive(true);
        $this->em->persist($route);
        $this->em->flush();
        $this->pages->invalidatePageScopedCaches();

        return $route;
    }

    private function stamp(int $recordId, string $utc): void
    {
        $row = $this->em->find(DataRow::class, $recordId);
        self::assertInstanceOf(DataRow::class, $row);
        $row->setTimestamp(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
        $this->em->flush();
    }

    private function publish(Page $page): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        $this->service(PageVersionService::class)->createAndPublishVersion((int) $page->getId());
        $this->pages->invalidatePageScopedCaches();
    }

    private function pageText(Page $page): string
    {
        return $this->textsOf($this->pageData($page, null));
    }

    private function resolvedText(string $path): string
    {
        return $this->textsOf($this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/resolve?path=' . rawurlencode($path) . '&language_id=' . self::LANGUAGE_ID,
        )));
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(Page $page, ?string $token): array
    {
        return $this->assertEnvelopeSuccess($this->jsonRequest(
            'GET',
            '/cms-api/v1/pages/by-keyword/' . $page->getKeyword() . '?language_id=' . self::LANGUAGE_ID,
            null,
            $token,
        ));
    }

    private function validUntil(Page $page, ?string $token): ?string
    {
        $data = $this->pageData($page, $token);
        $sync = $data['sync'] ?? null;
        self::assertIsArray($sync);

        return is_string($sync['valid_until'] ?? null) ? $sync['valid_until'] : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function textsOf(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES);
    }
}

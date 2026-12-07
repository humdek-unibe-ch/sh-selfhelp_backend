<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\CMS\Admin;

use App\DataFixtures\Test\QaBaselineFixture;
use App\Entity\User;
use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\PageExportImportService;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A page bundle has one shape. A translation entry holds `content` and nothing else: the retired `meta` key of the
 * SelfHelp 1 field is refused like any unknown key. The owner token `@section:<owner>` in the `data_config.table` of a
 * section is what the export writes for a section that is not an entry style; the generic owner check refuses it in
 * any style when the owner is not in the bundle. The round trip of `data_config.table` through a real export and
 * import is in `FormListTemplatePortabilityTest`.
 */
#[Group('integration')]
final class PageBundleShapeTest extends QaKernelTestCase
{
    private const PAGE = 'qa_bundle_shape_page';
    private const FORM = 'qa_bundle_shape_form';

    protected function setUp(): void
    {
        parent::setUp();

        // The import creates pages, so its services check the caller: qa.admin, as the token of a request.
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => QaBaselineFixture::QA_ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin, 'qa.admin must be seeded. Run: composer test:reset-db');
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        $this->service(UserContextService::class)->reset();
    }

    public function testATranslationEntryWithTheRetiredMetaKeyIsRefusedAndNothingIsCreated(): void
    {
        $section = $this->section('qa_bundle_shape_alert', 'alert');
        $section['fields'] = ['content' => ['en-GB' => ['content' => 'Hello', 'meta' => null]]];

        try {
            $this->service(PageExportImportService::class)->importBundle($this->bundle([$section]));
            self::fail('A translation entry that carries a meta key must be refused.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getCode());
            $errors = self::asList(($e->getData() ?? [])['errors'] ?? null);
            self::assertCount(1, $errors);
            self::assertSame('unknown_key', self::asArray($errors[0])['type'] ?? null);
            self::assertStringEndsWith('fields.content.en-GB.meta', self::asString(self::asArray($errors[0])['path'] ?? null));
        }
        self::assertSame(0, self::coerceInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM pages WHERE keyword = :keyword', ['keyword' => self::PAGE])), 'A refused import creates no page.');
    }

    public function testATranslationEntryWithATextAndNothingElseIsImported(): void
    {
        $section = $this->section('qa_bundle_shape_alert', 'alert');
        $section['fields'] = ['content' => ['en-GB' => ['content' => 'Hello']]];

        $this->service(PageExportImportService::class)->importBundle($this->bundle([$section]));

        self::assertSame(1, self::coerceInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM pages WHERE keyword = :keyword', ['keyword' => self::PAGE])));
    }

    public function testAnOwnerTokenOfADataConfigIsValidWhenItsOwnerIsInTheBundle(): void
    {
        $bundle = $this->bundle([
            $this->section(self::FORM, 'form-record'),
            $this->section('qa_bundle_shape_latest', 'text', [['scope' => 'latest', 'table' => '@section:' . self::FORM, 'retrieve' => 'last']]),
        ]);

        $validation = $this->service(PageExportImportService::class)->validateImport($bundle);
        self::assertSame([], $this->missingOwners($validation['issues']));
        self::assertTrue($validation['valid'], json_encode($validation['issues'], JSON_THROW_ON_ERROR));
    }

    #[DataProvider('stylesWithADataConfig')]
    public function testAnOwnerTokenOfADataConfigWhoseOwnerIsNotInTheBundleIsRefused(string $style): void
    {
        $bundle = $this->bundle([
            $this->section('qa_bundle_shape_bound', $style, [['scope' => 'rows', 'table' => '@section:qa_bundle_shape_absent', 'retrieve' => 'all']]),
        ]);

        $import = $this->service(PageExportImportService::class);
        $validation = $import->validateImport($bundle);
        self::assertFalse($validation['valid']);
        $refusals = $this->missingOwners($validation['issues']);
        self::assertCount(1, $refusals);
        self::assertStringContainsString('qa_bundle_shape_absent', $refusals[0]['message']);

        try {
            $import->importBundle($bundle);
            self::fail('A bundle whose data_config names an owner section it does not carry must be refused.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getCode());
        }
        self::assertSame(0, self::coerceInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM pages WHERE keyword = :keyword', ['keyword' => self::PAGE])), 'A refused import creates no page.');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function stylesWithADataConfig(): array
    {
        return [
            'a loop' => ['loop'],
            'a section of any other style' => ['text'],
            'an entry list' => ['entry-list'],
        ];
    }

    /**
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @return list<array{level:string, code:string, message:string, page_keyword:?string}>
     */
    private function missingOwners(array $issues): array
    {
        return array_values(array_filter($issues, static fn (array $issue): bool => $issue['code'] === 'missing_owner_section'));
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @return array<string, mixed>
     */
    private function bundle(array $sections): array
    {
        return [
            'format' => PageExportImportService::BUNDLE_FORMAT,
            'version' => PageExportImportService::BUNDLE_VERSION,
            'pages' => [['keyword' => self::PAGE, 'url' => '/' . self::PAGE, 'sections' => $sections]],
        ];
    }

    /**
     * @param list<array<string, mixed>> $dataConfig
     * @param list<array<string, mixed>> $children
     * @return array<string, mixed>
     */
    private function section(string $name, string $style, array $dataConfig = [], array $children = []): array
    {
        $section = ['section_name' => $name, 'style_name' => $style, 'children' => $children];
        if ($dataConfig !== []) {
            $section['global_fields'] = ['data_config' => json_encode($dataConfig, JSON_THROW_ON_ERROR)];
        }

        return $section;
    }
}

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
use App\Service\CMS\Admin\BundleEnvelope;
use App\Service\CMS\Admin\PageExportImportService;
use App\Tests\Support\QaKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A page bundle has one shape (3.0). A section carries `texts` (key => locale => text) and `properties` (field => value);
 * the retired `fields` of the 2.0 shape is refused like any unknown key, and a text is the text itself, never an object
 * (the retired `meta` key of the SelfHelp 1 field is refused too). The owner token `@section:<owner>` in the `data_config.table` of a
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

    public function testASectionOfTheRetiredFieldsShapeIsRefusedAndNothingIsCreated(): void
    {
        $section = $this->section('qa_bundle_shape_alert', 'alert');
        $section['fields'] = ['content' => ['en-GB' => ['content' => 'Hello']]];

        try {
            $this->service(PageExportImportService::class)->importBundle($this->bundle([$section]));
            self::fail('A section that carries the retired fields key must be refused.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $e->getCode());
            $issues = self::asList(($e->getData() ?? [])['issues'] ?? null);
            $errors = array_values(array_filter($issues, static fn (mixed $issue): bool => self::asArray($issue)['level'] === 'error'));
            self::assertCount(1, $errors);
            self::assertSame('unknown_key', self::asArray($errors[0])['code'] ?? null);
            self::assertStringContainsString('$.sections[0].fields', self::asString(self::asArray($errors[0])['message'] ?? null));
        }
        self::assertSame(0, self::coerceInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM pages WHERE keyword = :keyword', ['keyword' => self::PAGE])), 'A refused import creates no page.');
    }

    public function testATextIsImportedAsTheTextItself(): void
    {
        $section = $this->section('qa_bundle_shape_alert', 'alert');
        $section['texts'] = ['content' => ['en-GB' => 'Hello']];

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
            $this->section('qa_bundle_shape_bound', $style, [['scope' => 'rows', 'table' => '@section:qa_bundle_shape_absent', 'retrieve' => 'all', 'limit' => 10, 'sort' => [['column' => 'record_id', 'direction' => 'asc']]]]),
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
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
            self::assertSame(BundleEnvelope::CODE_REFERENCE, ($e->getData() ?? [])['code'] ?? null);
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
        ];
    }

    /**
     * @param list<array{level:string, code:string, message:string, page_keyword:?string}> $issues
     * @return list<array{level:string, code:string, message:string, page_keyword:?string}>
     */
    private function missingOwners(array $issues): array
    {
        return array_values(array_filter($issues, static fn (array $issue): bool => $issue['code'] === BundleEnvelope::CODE_REFERENCE));
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @return array<string, mixed>
     */
    private function bundle(array $sections): array
    {
        return [
            'format' => BundleEnvelope::FORMAT_PAGE,
            'version' => BundleEnvelope::VERSION,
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
            $section['properties'] = ['data_config' => $dataConfig];
        }

        return $section;
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Repository\DataTableRepository;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\AdminSectionService;
use App\Service\CMS\Admin\DataQueryPreviewService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\Common\SectionAccessibleRouteService;
use App\Service\CMS\DataColumnAdminService;
use App\Service\CMS\DataQuery\DataConfigQueryBuilder;
use App\Service\CMS\DataQuery\DataConfigValidator;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataQuery\DataQueryResult;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Exception\ServiceException;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\Core\InterpolationService;
use App\Service\Core\UserClock;
use App\Tests\Support\NarrowsJson;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class DataQueryPreviewServiceTest extends TestCase
{
    use NarrowsJson;

    public function testPreviewNormalizesFilterWithRouteParams(): void
    {
        $service = $this->previewService();

        $result = $service->preview([
            'table' => 9,
            'filter' => [
                'mode' => 'and',
                'children' => [
                    ['column' => 'record_id', 'operator' => 'eq', 'value' => '{{route.record_id}}'],
                ],
            ],
            'limit' => 10,
            'sort' => [['column' => 'record_id', 'direction' => 'asc']],
            'current_user' => false,
            'route_params' => ['record_id' => '7'],
        ]);

        self::assertStringContainsString('7', self::coerceString($result['prepared_filter'] ?? null));
        self::assertSame([], $result['errors']);
        $storedProcedure = self::asArray($result['stored_procedure'] ?? null);
        self::assertStringContainsString('DataQueryEngine::run', self::coerceString($storedProcedure['call'] ?? null));
        self::assertStringNotContainsString('CALL', self::coerceString($storedProcedure['call'] ?? null), 'The read is not a stored procedure call any more.');
    }

    public function testPreviewReportsAFilterThatHasNoStructuredFormBecauseItReadsNothing(): void
    {
        $service = $this->previewService();

        try {
            $service->preview([
                'table' => 9,
                'filter' => [
                    'mode' => 'and',
                    'children' => [
                        ['column' => 'record_id', 'operator' => 'plus', 'value' => 7],
                    ],
                ],
                'limit' => 10,
                'sort' => [['column' => 'record_id', 'direction' => 'asc']],
                'current_user' => false,
            ]);
            self::fail('A filter the group parser refuses must not produce a preview.');
        } catch (ServiceException $e) {
            self::assertSame('data_config_filter_invalid', $e->getMessage());
            self::assertSame(400, $e->getCode());
        }
    }

    public function testPreviewDelegatesRouteDiscoveryToAccessibleRouteService(): void
    {
        $adminSectionService = $this->createMock(AdminSectionService::class);
        $adminSectionService->expects(self::once())
            ->method('getSection')
            ->willReturn([
                'fields' => [
                    [
                        'name' => 'data_table',
                        'value' => '9',
                    ],
                ],
            ]);

        $routeService = $this->createMock(SectionAccessibleRouteService::class);
        $routeService->expects(self::once())
            ->method('getRoutePlaceholdersForSection')
            ->with(15, 42)
            ->willReturn(['record_id']);
        $routeService->expects(self::once())
            ->method('getRouteRequirementsForSection')
            ->with(15, 42)
            ->willReturn(['record_id' => '\\d+']);
        $routeService->expects(self::once())
            ->method('hasAccessiblePagesForSection')
            ->with(15, 42)
            ->willReturn(true);

        $service = $this->previewService($adminSectionService, $routeService);

        $result = $service->preview(['section_id' => 15]);

        self::assertSame(['record_id' => '1'], $result['route_params']);
        self::assertSame(['record_id' => '\\d+'], $result['route_requirements']);
    }

    private function previewService(
        ?AdminSectionService $adminSectionService = null,
        ?SectionAccessibleRouteService $routeService = null,
    ): DataQueryPreviewService {
        $user = $this->createStub(\App\Entity\User::class);
        $user->method('getId')->willReturn(42);

        $userContext = $this->createStub(UserContextService::class);
        $userContext->method('getCurrentUser')->willReturn($user);

        $dataTable = $this->createStub(DataTable::class);
        $dataTable->method('getId')->willReturn(9);
        $dataTable->method('getName')->willReturn('230');
        $dataTable->method('getDisplayName')->willReturn('Team members');

        $dataService = $this->createStub(DataService::class);
        $dataService->method('getDataTableById')->willReturn($dataTable);

        $dataTableService = $this->createStub(DataTableService::class);
        $dataTableService->method('canAccessDataTable')->willReturn(true);
        $dataColumnAdminService = $this->createStub(DataColumnAdminService::class);
        $dataColumnAdminService->method('getColumns')->willReturn([
            ['id' => null, 'fieldKey' => 'record_id', 'displayName' => 'Record ID', 'locked' => true, 'standard' => true],
        ]);

        $tables = $this->createStub(DataTableRepository::class);
        $tables->method('find')->willReturn($dataTable);
        $keys = $this->createStub(FormFieldKeyResolver::class);
        $keys->method('getNameToFieldKey')->willReturn([]);
        $cms = $this->createStub(CmsPreferenceService::class);
        $cms->method('getDefaultTimezoneCode')->willReturn('UTC');
        $translations = $this->createStub(TranslationResolver::class);
        $translations->method('effectiveDefaultLanguageId')->willReturn(1);
        $engine = $this->createStub(DataQueryEngine::class);
        $engine->method('run')->willReturn(new DataQueryResult([], null));
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(false);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $clock = new UserClock($entityManager, new MockClock('2026-01-01 00:00:00'));

        return new DataQueryPreviewService(
            $adminSectionService ?? $this->createStub(AdminSectionService::class),
            $dataTableService,
            $dataColumnAdminService,
            $dataService,
            $userContext,
            $routeService ?? $this->createStub(SectionAccessibleRouteService::class),
            new DataConfigValidator(),
            new DataConfigQueryBuilder($tables, $keys, $cms),
            new InterpolationService(),
            $clock,
            $cms,
            $translations,
            $engine,
        );
    }
}

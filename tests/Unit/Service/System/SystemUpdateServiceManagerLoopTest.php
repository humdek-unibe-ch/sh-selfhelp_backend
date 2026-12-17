<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\System;

use App\Entity\System\SystemUpdateOperation;
use App\Exception\ServiceException;
use App\Plugin\Registry\Unified\CoreImageRef;
use App\Plugin\Registry\Unified\CoreRelease;
use App\Plugin\Registry\Unified\SignatureBlock;
use App\Repository\Plugin\PluginRepository;
use App\Repository\System\SystemUpdateOperationRepository;
use App\Service\Auth\UserContextService;
use App\Service\System\MaintenanceModeService;
use App\Service\System\SystemInstanceService;
use App\Service\System\SystemRegistryReader;
use App\Service\System\SystemUpdateService;
use App\Tests\Support\Factories\SystemUpdateServiceFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backend half of the CMS <-> Manager update loop (CRITICAL 3) plus the
 * cross-instance guard wiring (LOW 1). These exercise the pure service logic
 * with stubbed persistence (no database), so they prove instance scoping,
 * status validation, and terminal-state protection deterministically.
 */
final class SystemUpdateServiceManagerLoopTest extends TestCase
{
    private const INSTANCE = 'inst-a';

    private function makeService(
        SystemUpdateOperationRepository $operations,
        ?SystemRegistryReader $registry = null,
        ?CacheItemPoolInterface $cache = null,
        string $managerToken = 'qa-manager-token',
        ?\DateTimeImmutable $now = null,
    ): SystemUpdateService {
        $clock = new \Symfony\Component\Clock\NativeClock();
        $projectDir = sys_get_temp_dir() . '/shqa-managerloop-no-maint';
        $maintenance = new MaintenanceModeService($projectDir, $clock);
        $plugins = $this->createStub(\App\Repository\Plugin\PluginRepository::class);
        $writer = new \App\Plugin\Bundle\PluginBundlesFileWriter($plugins, $projectDir, $clock);
        $safeMode = new \App\Plugin\Lifecycle\PluginSafeMode($projectDir, $writer, $clock);
        $instance = new SystemInstanceService(self::INSTANCE, '0.1.0', '0.1.0', '0.1.0', '0.1.0', 'source', $safeMode, $maintenance);

        $plugins = $this->createStub(PluginRepository::class);
        $plugins->method('findAllOrderedByName')->willReturn([]);

        $registryStub = $registry ?? $this->createStub(SystemRegistryReader::class);

        $userContext = $this->createStub(UserContextService::class);
        $userContext->method('getActualUserId')->willReturn(0);

        return SystemUpdateServiceFactory::create(
            $instance,
            $operations,
            $plugins,
            $registryStub,
            $userContext,
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            $cache ?? new ArrayAdapter(),
            $managerToken,
            $now,
        );
    }

    public function testDenyCrossInstanceIgnoresAbsentInstanceValue(): void
    {
        $service = $this->makeService($this->createStub(SystemUpdateOperationRepository::class));
        // No exception means an absent client instance id is correctly in-scope.
        $this->expectNotToPerformAssertions();
        $service->denyCrossInstance(null);
    }

    public function testDenyCrossInstanceRejectsAnyClientSuppliedInstanceId(): void
    {
        $service = $this->makeService($this->createStub(SystemUpdateOperationRepository::class));
        try {
            $service->denyCrossInstance('inst-evil');
            self::fail('Expected a cross-instance ServiceException.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_FORBIDDEN, $e->getCode());
        }
    }

    public function testRecordManagerStatusRejectsAnInvalidStatus(): void
    {
        $service = $this->makeService($this->createStub(SystemUpdateOperationRepository::class));
        try {
            $service->recordManagerStatus('op_1', 'not_a_real_status', 10);
            self::fail('Expected a ServiceException for an invalid status.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_BAD_REQUEST, $e->getCode());
        }
    }

    public function testRecordManagerStatusRejectsUnknownOperation(): void
    {
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findByOperationId')->willReturn(null);

        $service = $this->makeService($operations);
        try {
            $service->recordManagerStatus('op_missing', 'accepted', 5);
            self::fail('Expected a ServiceException for an unknown operation.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_NOT_FOUND, $e->getCode());
        }
    }

    public function testRecordManagerStatusRejectsCrossInstanceOperation(): void
    {
        $foreign = new SystemUpdateOperation('inst-other', 'op_1', '0.1.1', SystemUpdateOperation::KIND_CORE, new \DateTimeImmutable('now'));
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findByOperationId')->willReturn($foreign);

        $service = $this->makeService($operations);
        try {
            $service->recordManagerStatus('op_1', 'accepted', 5);
            self::fail('Expected a 404 for an operation owned by another instance.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_NOT_FOUND, $e->getCode());
        }
    }

    public function testRecordManagerStatusRejectsTerminalOperation(): void
    {
        $done = new SystemUpdateOperation(self::INSTANCE, 'op_1', '0.1.1', SystemUpdateOperation::KIND_CORE, new \DateTimeImmutable('now'));
        $done->setStatus(SystemUpdateOperation::STATUS_SUCCEEDED, new \DateTimeImmutable('now'));
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findByOperationId')->willReturn($done);

        $service = $this->makeService($operations);
        try {
            $service->recordManagerStatus('op_1', 'update_running', 50);
            self::fail('Expected a 409 for a terminal operation.');
        } catch (ServiceException $e) {
            self::assertSame(Response::HTTP_CONFLICT, $e->getCode());
        }
    }

    public function testRecordManagerStatusUpdatesAnInScopeOperation(): void
    {
        $operation = new SystemUpdateOperation(self::INSTANCE, 'op_1', '0.1.1', SystemUpdateOperation::KIND_CORE, new \DateTimeImmutable('now'));
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findByOperationId')->willReturn($operation);

        $service = $this->makeService($operations);
        $result = $service->recordManagerStatus(
            'op_1',
            SystemUpdateOperation::STATUS_MIGRATION_RUNNING,
            70,
            [['name' => 'migrate', 'status' => 'done']],
            'running migrations',
        );

        self::assertSame('migration_running', $result['status']);
        self::assertSame(70, $result['progress_percent']);
        self::assertSame('migration_running', $operation->getStatus());
        self::assertSame('running migrations', $operation->getMessage());
        self::assertSame([['name' => 'migrate', 'status' => 'done']], $operation->getStepsJson());
    }

    public function testClaimPendingReturnsNullWhenNothingIsClaimable(): void
    {
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findLatestClaimableForInstance')->willReturn(null);

        self::assertNull($this->makeService($operations)->claimPendingOperation());
    }

    public function testClaimPendingExposesDestructiveFlagFromRegistry(): void
    {
        $operation = new SystemUpdateOperation(self::INSTANCE, 'op_42', '0.1.1', SystemUpdateOperation::KIND_CORE, new \DateTimeImmutable('now'));
        $operation->setAcceptedMigrationRisk(true)->setPreflightId('pf_42');
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findLatestClaimableForInstance')->willReturn($operation);

        $registry = $this->createStub(SystemRegistryReader::class);
        $registry->method('getCoreRelease')->willReturn($this->coreRelease(destructive: true));

        $dto = $this->makeService($operations, $registry)->claimPendingOperation();

        self::assertNotNull($dto);
        self::assertSame('op_42', $dto['operation_id']);
        self::assertSame(self::INSTANCE, $dto['instance_id']);
        self::assertSame('0.1.1', $dto['target_version']);
        // The operation id doubles as the approval token in this trust model.
        self::assertSame('op_42', $dto['approval_token']);
        self::assertTrue($dto['accepted_migration_risk']);
        self::assertTrue($dto['destructive_migration']);
    }

    public function testManagerLoopInfoReportsUnconfiguredWhenTokenIsEmpty(): void
    {
        $service = $this->makeService(
            $this->createStub(SystemUpdateOperationRepository::class),
            managerToken: '',
        );

        $info = $service->getManagerLoopInfo();

        self::assertFalse($info['configured']);
        self::assertNull($info['last_seen_at']);
    }

    public function testClaimAndStatusWriteBackRecordManagerLastSeen(): void
    {
        $cache = new ArrayAdapter();
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findLatestClaimableForInstance')->willReturn(null);

        $service = $this->makeService($operations, cache: $cache);
        $before = $service->getManagerLoopInfo();
        self::assertNull($before['last_seen_at']);

        $service->claimPendingOperation();

        $after = $service->getManagerLoopInfo();
        self::assertIsString($after['last_seen_at']);
        self::assertNotSame('', $after['last_seen_at']);
        self::assertTrue($after['configured']);
    }

    public function testStatusFlagsAStaleRequestedOperationNobodyClaimed(): void
    {
        // requestedAt = real now (entity constructor); the service clock runs
        // 10 minutes later, far beyond the 2-minute staleness budget.
        $operation = new SystemUpdateOperation(self::INSTANCE, 'op_stale', '0.1.1', SystemUpdateOperation::KIND_CORE, new \DateTimeImmutable('now'));
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findLatestForInstance')->willReturn($operation);

        $service = $this->makeService(
            $operations,
            now: (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+10 minutes'),
        );

        $status = $service->getStatus();

        self::assertSame('requested', $status['status']);
        self::assertIsArray($status['manager']);
        self::assertTrue($status['manager']['requested_stale']);
        self::assertTrue($status['manager']['configured']);
    }

    public function testStatusDoesNotFlagAFreshRequestedOperation(): void
    {
        $operation = new SystemUpdateOperation(self::INSTANCE, 'op_fresh', '0.1.1', SystemUpdateOperation::KIND_CORE, new \DateTimeImmutable('now'));
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findLatestForInstance')->willReturn($operation);

        $status = $this->makeService($operations)->getStatus();

        self::assertIsArray($status['manager']);
        self::assertFalse($status['manager']['requested_stale']);
    }

    public function testIdleStatusCarriesTheManagerBlockForTheUi(): void
    {
        $operations = $this->createStub(SystemUpdateOperationRepository::class);
        $operations->method('findLatestForInstance')->willReturn(null);

        $status = $this->makeService($operations, managerToken: '')->getStatus();

        self::assertSame(SystemUpdateService::STATUS_IDLE, $status['status']);
        self::assertIsArray($status['manager']);
        self::assertFalse($status['manager']['configured']);
        self::assertFalse($status['manager']['requested_stale']);
    }

    /**
     * A signed, signature-verified core release as {@see SystemRegistryReader}
     * would return it (the backend now reads the typed release, not an array).
     */
    private function coreRelease(bool $destructive = false): CoreRelease
    {
        $digest = 'sha256:' . str_repeat('b', 64);

        return new CoreRelease(
            id: 'tpfwb-core',
            version: '0.1.1',
            channel: 'stable',
            minimumDirectUpgradeFrom: '0.1.0',
            pluginApiVersion: '0.1.0',
            backend: new CoreImageRef('ghcr.io/tpfwb/backend', $digest),
            worker: new CoreImageRef('ghcr.io/tpfwb/worker', $digest),
            scheduler: new CoreImageRef('ghcr.io/tpfwb/scheduler', $digest),
            requiredFrontendRange: '>=0.1.0 <0.2.0',
            migrationRange: '>0.1.0 <=0.1.1',
            destructive: $destructive,
            requiresBackup: true,
            manualConfirmationRequired: $destructive,
            security: new SignatureBlock('c2ln', 'tpfwb-dev-fixture'),
            blocked: false,
            raw: [],
        );
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Push;

use App\Entity\FirebaseApp;
use App\Exception\NameTakenException;
use App\Exception\ServiceException;
use App\Plugin\Settings\PluginSettingsCrypto;
use App\Repository\FirebaseAppRepository;
use App\Service\Auth\UserContextService;
use App\Service\Core\DeletedMarker;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\FirebaseAppRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Firebase keys of this instance, one live key per app id (D315, F695).
 * The service-account JSON is encrypted and never returned; a route sees only `key_hint`.
 */
final class FirebaseAppService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FirebaseAppRepository $apps,
        private readonly PluginSettingsCrypto $crypto,
        private readonly DeletedMarker $deletedMarker,
        private readonly UserContextService $userContext,
        private readonly ClockInterface $clock,
        private readonly RevisionRecorder $recorder,
        private readonly FirebaseAppRevisionAdapter $adapter,
        private readonly RevisionHistoryService $history,
        private readonly TransactionService $transactions,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $items = [];
        foreach ($this->apps->findLive() as $app) {
            $items[] = $this->item($app);
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public function create(string $appId, string $label, string $serviceAccountJson): array
    {
        $parsed = $this->parseKey($serviceAccountJson);
        $this->assertLiveAppIdFree($appId, null);

        $this->entityManager->beginTransaction();
        try {
            $app = new FirebaseApp(
                $appId,
                $label,
                $parsed['project_id'],
                $this->crypto->encrypt($serviceAccountJson),
                $parsed['key_hint'],
                $this->now(),
            );
            $this->entityManager->persist($app);
            $this->entityManager->flush();
            $id = (int) $app->getId();

            $this->recorder->around(
                $this->adapter,
                $id,
                new RevisionWrite(operation: LookupService::DATA_REVISION_OPERATIONS_CREATE),
                function () use ($id, $appId): void {
                    $this->transactions->logTransaction(
                        LookupService::TRANSACTION_TYPES_INSERT,
                        LookupService::TRANSACTION_BY_BY_USER,
                        'firebase_apps',
                        $id,
                        false,
                        'Firebase app created: ' . $appId,
                    );
                },
                [],
            );

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }

        $live = $this->apps->findLiveById($id);
        if (!$live instanceof FirebaseApp) {
            throw ServiceException::withText('firebase_app_not_found', 'Firebase app not found', Response::HTTP_NOT_FOUND);
        }

        return $this->item($live);
    }

    /**
     * @return array<string, mixed>
     */
    public function update(int $id, ?string $label, ?string $serviceAccountJson): array
    {
        $app = $this->requireLive($id);
        $parsed = $serviceAccountJson !== null ? $this->parseKey($serviceAccountJson) : null;

        $this->entityManager->beginTransaction();
        try {
            $this->recorder->around($this->adapter, $id, new RevisionWrite(), function () use ($app, $label, $serviceAccountJson, $parsed, $id): void {
                if ($label !== null) {
                    $app->setLabel($label);
                }
                if ($serviceAccountJson !== null && $parsed !== null) {
                    $app->setServiceAccount($this->crypto->encrypt($serviceAccountJson));
                    $app->setKeyHint($parsed['key_hint']);
                    $app->setProjectId($parsed['project_id']);
                }
                $app->touch($this->now());
                $this->entityManager->flush();
                $this->transactions->logTransaction(
                    LookupService::TRANSACTION_TYPES_UPDATE,
                    LookupService::TRANSACTION_BY_BY_USER,
                    'firebase_apps',
                    $id,
                    false,
                    'Firebase app updated: ' . $app->getAppId(),
                );
            });
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }

        return $this->item($this->requireLive($id));
    }

    public function delete(int $id): void
    {
        $app = $this->requireLive($id);
        $callerId = $this->userContext->getCurrentUser()?->getId();

        $this->entityManager->beginTransaction();
        try {
            $this->recorder->around(
                $this->adapter,
                $id,
                new RevisionWrite(operation: LookupService::DATA_REVISION_OPERATIONS_MARK_DELETED, force: true),
                function () use ($id, $callerId, $app): void {
                    $this->deletedMarker->mark('firebase_apps', $id, $callerId);
                    $this->entityManager->refresh($app);
                    $this->transactions->logTransaction(
                        LookupService::TRANSACTION_TYPES_DELETE,
                        LookupService::TRANSACTION_BY_BY_USER,
                        'firebase_apps',
                        $id,
                        false,
                        'Firebase app marked deleted: ' . $app->getAppId(),
                    );
                },
            );
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function restore(int $id): array
    {
        $app = $this->apps->findMarkedById($id);
        if (!$app instanceof FirebaseApp) {
            throw ServiceException::withText('firebase_app_not_found', 'Firebase app not found', Response::HTTP_NOT_FOUND);
        }
        $this->assertLiveAppIdFree($app->getAppId(), $id);

        $this->entityManager->beginTransaction();
        try {
            $this->recorder->around(
                $this->adapter,
                $id,
                new RevisionWrite(operation: LookupService::DATA_REVISION_OPERATIONS_RESTORE, force: true),
                function () use ($id, $app): void {
                    $this->deletedMarker->restore('firebase_apps', $id);
                    $this->entityManager->refresh($app);
                    $this->transactions->logTransaction(
                        LookupService::TRANSACTION_TYPES_UPDATE,
                        LookupService::TRANSACTION_BY_BY_USER,
                        'firebase_apps',
                        $id,
                        false,
                        'Firebase app restored: ' . $app->getAppId(),
                    );
                },
            );
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            throw $e;
        }

        return $this->item($this->requireLive($id));
    }

    /**
     * The decrypted service-account object of the live row of this app id, for the sender only.
     *
     * @return array<string, mixed>|null
     */
    public function credentialsFor(string $appId): ?array
    {
        $app = $this->apps->findLiveByAppId($appId);
        if (!$app instanceof FirebaseApp) {
            return null;
        }
        $plain = $this->crypto->decrypt($app->getServiceAccount());
        if ($plain === null || $plain === '') {
            return null;
        }
        $decoded = json_decode($plain, true);
        if (!is_array($decoded)) {
            return null;
        }

        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int, current_version: int}
     */
    public function history(int $id, int $page, int $pageSize): array
    {
        if (!$this->apps->findById($id) instanceof FirebaseApp) {
            throw ServiceException::withText('firebase_app_not_found', 'Firebase app not found', Response::HTTP_NOT_FOUND);
        }

        return $this->history->page(FirebaseAppRevisionAdapter::KIND, $id, $page, $pageSize);
    }

    /**
     * @return array{project_id: string, key_hint: string}
     */
    private function parseKey(string $serviceAccountJson): array
    {
        $decoded = json_decode($serviceAccountJson);
        if (!is_object($decoded)) {
            throw ServiceException::withText('firebase_key_invalid', 'The Firebase key is not a valid service-account JSON object', Response::HTTP_BAD_REQUEST);
        }
        $projectId = $this->nonEmptyString($decoded, 'project_id');
        $clientEmail = $this->nonEmptyString($decoded, 'client_email');
        $privateKey = $this->nonEmptyString($decoded, 'private_key');
        $privateKeyId = $this->nonEmptyString($decoded, 'private_key_id');
        if ($projectId === null || $clientEmail === null || $privateKey === null || $privateKeyId === null) {
            throw ServiceException::withText('firebase_key_invalid', 'The Firebase key is missing project_id, client_email, private_key or private_key_id', Response::HTTP_BAD_REQUEST);
        }

        return [
            'project_id' => $projectId,
            'key_hint' => mb_substr($privateKeyId, -4),
        ];
    }

    private function nonEmptyString(object $decoded, string $key): ?string
    {
        if (!property_exists($decoded, $key)) {
            return null;
        }
        $value = $decoded->{$key};
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    private function assertLiveAppIdFree(string $appId, ?int $exceptId): void
    {
        $live = $this->apps->findLiveByAppId($appId);
        if ($live instanceof FirebaseApp && $live->getId() !== $exceptId) {
            throw new NameTakenException('firebase_app', $appId);
        }
    }

    private function requireLive(int $id): FirebaseApp
    {
        $app = $this->apps->findLiveById($id);
        if (!$app instanceof FirebaseApp) {
            throw ServiceException::withText('firebase_app_not_found', 'Firebase app not found', Response::HTTP_NOT_FOUND);
        }

        return $app;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(FirebaseApp $app): array
    {
        return [
            'id' => (int) $app->getId(),
            'app_id' => $app->getAppId(),
            'label' => $app->getLabel(),
            'project_id' => $app->getProjectId(),
            'key_hint' => $app->getKeyHint(),
            'created_at' => $app->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updated_at' => $app->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Push;

use App\Entity\Device;
use App\Entity\User;
use App\Repository\DeviceRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Registers and removes native Firebase device tokens (D315). The token is unique:
 * registering a token another user held moves that row to the caller.
 */
final class DeviceService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DeviceRepository $devices,
        private readonly UserRepository $users,
        private readonly ClockInterface $clock,
    ) {
    }

    public function register(
        int $userId,
        string $token,
        string $platform,
        string $appId,
        ?string $deviceName,
        ?string $osVersion,
        ?string $appVersion,
    ): void {
        $user = $this->users->find($userId);
        if (!$user instanceof User) {
            throw new \InvalidArgumentException('The device owner does not exist.');
        }

        $now = $this->now();
        $device = $this->devices->findOneByToken($token);
        if ($device === null) {
            $device = new Device($user, $appId, $platform, $token, $now);
            $this->entityManager->persist($device);
        } else {
            $device->setUser($user);
            $device->setAppId($appId);
            $device->setPlatform($platform);
            $device->setLastSeenAt($now);
        }

        $device->setDeviceName($deviceName);
        $device->setOsVersion($osVersion);
        $device->setAppVersion($appVersion);
        $this->entityManager->flush();
    }

    public function remove(int $userId, string $token): bool
    {
        $device = $this->devices->findOneByToken($token);
        if ($device === null || $device->getUser()->getId() !== $userId) {
            return false;
        }

        $this->entityManager->remove($device);
        $this->entityManager->flush();

        return true;
    }

    public function removeById(Device $device): void
    {
        $this->entityManager->remove($device);
        $this->entityManager->flush();
    }

    public function removeAllFor(int $userId): int
    {
        $removed = 0;
        foreach ($this->devices->findByUserId($userId) as $device) {
            $this->entityManager->remove($device);
            ++$removed;
        }
        if ($removed > 0) {
            $this->entityManager->flush();
        }

        return $removed;
    }

    /**
     * @return list<Device>
     */
    public function devicesOf(int $userId): array
    {
        return $this->devices->findByUserId($userId);
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }
}

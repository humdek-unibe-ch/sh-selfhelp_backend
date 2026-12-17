<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserClock;
use App\Service\Revision\Kind\UserRevisionAdapter;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The time skip of a test participant (contract C11): `POST /admin/users/{id}/test-clock`.
 *
 * A test user's clock runs ahead of the real one by an offset; every decision about them (planning dates, due jobs,
 * execution conditions, inactivity, time triggers, stop dates) reads it through {@see UserClock}. A jump moves the
 * offset forward, a reset puts it back. Jobs that become due run on the next scheduler tick.
 *
 * The route needs `admin.user.update`; this service also needs update on one of the user's groups. The change is an
 * audit row of the user (a `transactions` row), not a membership revision: the clock is not part of who the user is.
 */
final class AdminTestClockService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserClock $clock,
        private readonly AdminUserGuard $userGuard,
        private readonly UserContextService $userContext,
        private readonly TransactionService $transactions,
        private readonly CacheService $cache,
        private readonly RevisionRecorder $recorder,
        private readonly UserRevisionAdapter $userAdapter,
    ) {
    }

    /**
     * @param string|null $advance `1d`, `1w` or `<n>h`; null together with `$reset`
     * @return array{id: int, is_test: bool, test_clock_offset_seconds: int, now: string}
     * @throws ServiceException 401, 403, 404, 400 `not_a_test_user`, 400 `invalid_advance`
     */
    public function set(int $userId, ?string $advance, bool $reset): array
    {
        $callerId = $this->userContext->getCurrentUser()?->getId();
        if ($callerId === null) {
            throw ServiceException::withText('authentication_required', 'Authentication required', Response::HTTP_UNAUTHORIZED);
        }

        $isTest = $this->entityManager->getConnection()->fetchOne('SELECT is_test FROM users WHERE id = :id', ['id' => $userId]);
        if ($isTest === false) {
            throw ServiceException::withText('user_not_found', 'User not found', Response::HTTP_NOT_FOUND);
        }
        if (!$this->userGuard->canAccessUser($callerId, $userId, DataAccessSecurityService::PERMISSION_UPDATE)) {
            throw ServiceException::withText('access_denied', 'Access denied', Response::HTTP_FORBIDDEN);
        }
        if (!is_numeric($isTest) || (int) $isTest !== 1) {
            throw new ServiceException('not_a_test_user', Response::HTTP_BAD_REQUEST, ['code' => 'not_a_test_user']);
        }

        if (!$reset) {
            $seconds = $advance === null ? null : UserClock::secondsOf($advance);
            if ($seconds === null) {
                throw new ServiceException('invalid_advance', Response::HTTP_BAD_REQUEST, ['code' => 'invalid_advance']);
            }
        } else {
            $seconds = null;
        }

        $this->recorder->around($this->userAdapter, $userId, new RevisionWrite(), function () use ($userId, $reset, $advance, $seconds): void {
            if ($reset) {
                $this->clock->reset($userId);
                $log = 'Test clock reset to the real time';
            } else {
                $offset = $this->clock->advance($userId, (int) $seconds);
                $log = sprintf('Test clock advanced by %s (offset now %d seconds)', (string) $advance, $offset);
            }

            $this->transactions->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'users',
                $userId,
                false,
                $log,
            );
        });
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_USER, $userId);

        return [
            'id' => $userId,
            'is_test' => true,
            'test_clock_offset_seconds' => $this->clock->offsetSeconds($userId),
            'now' => $this->clock->now($userId)->format(\DateTimeInterface::ATOM),
        ];
    }
}

<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Exception\ServiceException;
use App\Repository\RoleDataAccessRepository;
use App\Service\Auth\UserContextService;
use App\Service\Core\LookupService;
use App\Service\Security\CallerHoldingsService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Builds the {@see TranslationCaller} of the current request: the one place the Translations code asks who is
 * calling. A request without a person is refused (the routes also need a login). The caller is remembered for the
 * request only: a long-running worker forgets it between requests, so a changed grant is never answered from the past.
 */
final class TranslationAccess implements ResetInterface
{
    private ?TranslationCaller $caller = null;

    public function __construct(
        private readonly UserContextService $userContext,
        private readonly CallerHoldingsService $holdings,
        private readonly RoleDataAccessRepository $grants,
        private readonly LookupService $lookups,
    ) {
    }

    /**
     * @throws ServiceException 401 when nobody is logged in
     */
    public function caller(): TranslationCaller
    {
        $userId = $this->userContext->getCurrentUser()?->getId();
        if ($userId === null || $userId <= 0) {
            throw new ServiceException('Authentication required', Response::HTTP_UNAUTHORIZED);
        }
        if ($this->caller === null || $this->caller->userId !== $userId) {
            $this->caller = new TranslationCaller($userId, $this->holdings, $this->grants, $this->lookups);
        }

        return $this->caller;
    }

    public function reset(): void
    {
        $this->caller = null;
    }
}

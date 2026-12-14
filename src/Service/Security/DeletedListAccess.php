<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Security;

use App\Exception\ServiceException;
use App\Util\DeletedFilter;
use App\Service\Core\UserContextAwareService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may ask a list for the items marked deleted (contract C3, rule 5.6c): `?deleted=only` and `?deleted=include`
 * are answered only to a caller who holds the kind's delete permission; every other caller gets the live items
 * and an explicit refusal when asking for more, never a silently different list.
 */
final class DeletedListAccess
{
    public function __construct(
        private readonly UserContextAwareService $userContext,
        private readonly CallerHoldingsService $holdings,
    ) {
    }

    /**
     * The filter a list request asked for.
     *
     * @param mixed $requestValue the `deleted` query parameter
     * @param string $deletePermission the permission that allows seeing deleted items of the kind (for example `admin.page.delete`)
     * @throws ServiceException 401 without a signed-in user, 403 without the delete permission
     */
    public function filterFor(mixed $requestValue, string $deletePermission): DeletedFilter
    {
        $filter = DeletedFilter::fromRequestValue($requestValue);
        if ($filter === DeletedFilter::Exclude) {
            return $filter;
        }

        $user = $this->userContext->getCurrentUser();
        if ($user === null) {
            throw ServiceException::withText('authentication_required', 'Authentication required', Response::HTTP_UNAUTHORIZED);
        }
        if (!$this->holdings->holdsPermission((int) $user->getId(), $deletePermission)) {
            throw ServiceException::withText('delete_right_required', 'Listing deleted items needs the delete right', Response::HTTP_FORBIDDEN);
        }

        return $filter;
    }
}

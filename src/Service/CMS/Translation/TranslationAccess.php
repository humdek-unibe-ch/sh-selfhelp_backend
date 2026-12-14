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
 * The one place that decides who may read and update the units of the Translations screen and of the exchange files
 * (decided 2026-12-09, "Any owner's right opens it"). Each owner adapter declares as data the route permissions that
 * open its units ({@see Kind\TranslationKindAdapter::readPermissions()}, {@see Kind\TranslationKindAdapter::updatePermissions()});
 * this service turns them into the answers of the {@see TranslationCaller} of the current request
 * ({@see TranslationCaller::readsKind()}, {@see TranslationCaller::updatesKind()}) and into the permission lists of the
 * routes ({@see self::readPermissions()}, {@see self::updatePermissions()}), which `TranslationRouteRightsTest` keeps equal
 * to the route rows. The adapters still check the grant of each item.
 *
 * A request without a person is refused (the routes also need a login). The caller is remembered for the request only:
 * a long-running worker forgets it between requests, so a changed grant is never answered from the past.
 */
final class TranslationAccess implements ResetInterface
{
    private ?TranslationCaller $caller = null;

    public function __construct(
        private readonly UserContextService $userContext,
        private readonly CallerHoldingsService $holdings,
        private readonly RoleDataAccessRepository $grants,
        private readonly LookupService $lookups,
        private readonly TranslationAdapters $adapters,
    ) {
    }

    /** The permission a language admin holds: the read routes keep opening for it, as before. */
    public const LANGUAGE_READ = 'admin.language.read';

    /**
     * The permissions of which any one opens the read routes (list, summary, unpublished, export, import preview): every
     * permission an owner adapter declares for reading, and the language admin's.
     *
     * @return list<string>
     */
    public function readPermissions(): array
    {
        $permissions = [self::LANGUAGE_READ];
        foreach ($this->adapters->all() as $adapter) {
            array_push($permissions, ...$adapter->readPermissions());
        }
        $permissions = array_values(array_unique($permissions));
        sort($permissions);

        return $permissions;
    }

    /**
     * The permissions of which any one opens the write routes (save, import apply): every permission an owner adapter
     * declares for updating.
     *
     * @return list<string>
     */
    public function updatePermissions(): array
    {
        $permissions = [];
        foreach ($this->adapters->all() as $adapter) {
            array_push($permissions, ...$adapter->updatePermissions());
        }
        $permissions = array_values(array_unique($permissions));
        sort($permissions);

        return $permissions;
    }

    /**
     * @throws ServiceException 401 when nobody is logged in
     */
    public function caller(): TranslationCaller
    {
        $userId = $this->userContext->getCurrentUser()?->getId();
        if ($userId === null || $userId <= 0) {
            throw ServiceException::withText('authentication_required', 'Authentication required', Response::HTTP_UNAUTHORIZED);
        }
        if ($this->caller === null || $this->caller->userId !== $userId) {
            $rights = [];
            foreach ($this->adapters->all() as $kind => $adapter) {
                $rights[$kind] = [
                    'read' => $this->holdsAny($userId, $adapter->readPermissions()),
                    'update' => $this->holdsAny($userId, $adapter->updatePermissions()),
                ];
            }
            $this->caller = new TranslationCaller($userId, $this->holdings, $this->grants, $this->lookups, $rights);
        }

        return $this->caller;
    }

    /** @param list<string> $permissions */
    private function holdsAny(int $userId, array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->holdings->holdsPermission($userId, $permission)) {
                return true;
            }
        }

        return false;
    }

    public function reset(): void
    {
        $this->caller = null;
    }
}

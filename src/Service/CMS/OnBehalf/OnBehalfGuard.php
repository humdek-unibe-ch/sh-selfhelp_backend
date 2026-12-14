<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\OnBehalf;

use App\Exception\ServiceException;
use App\Plugin\Users\PluginUserScopeInterface;
use App\Plugin\Users\UserNotManagedException;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Effective\FormWriteScope;
use App\Service\CMS\FormList\FormListGuard;
use App\Service\Core\LookupService;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\DataAccessSecurityService;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decides whether a form write may be made for a participant (contract C6, rule 2.15): the `on_behalf_of_user_id` of
 * a form request is accepted only when
 *
 *  1. the effective form says so (`allow_on_behalf`, read once by {@see \App\Service\CMS\FormValidationService::authorize()});
 *  2. the signed-in person holds the right `form.on_behalf` (the superuser holds everything);
 *  3. the person manages the participant: the update bit on a group the participant belongs to, through any role
 *     ({@see PluginUserScopeInterface::mayManage()}; the superuser manages everyone).
 *
 * Every other answer is the same `403 user_not_managed`, with the reason in `data.reason`, and it comes before an upload
 * is stored or a row is written: the controller asks this class right after the page, the section and the operation were
 * authorized. A refusal is audited (F26: refusals only) on the page the request was aimed at, on top of the rows the
 * group check leaves; the audit is written in its own transaction, so it is not undone with anything.
 *
 * The answer does not tell a person who may not manage a participant whether that participant exists: an id that is
 * not a user is "not managed" for everybody but the superuser, who gets `404 user_not_found`.
 *
 * Naming oneself is an ordinary write of the person's own record (no participant), once the form has said yes: a picker
 * that lists the person among the managed users needs no special case.
 */
final class OnBehalfGuard
{
    /** The right that gates the picker (`GET /users/managed`) and the write. */
    public const PERMISSION = 'form.on_behalf';

    public const REASON_NOT_ALLOWED = 'on_behalf_not_allowed';
    public const REASON_NOT_PERMITTED = 'on_behalf_not_permitted';
    public const REASON_NOT_MANAGED = 'not_managed';

    public function __construct(
        private readonly UserContextService $userContext,
        private readonly CallerHoldingsService $holdings,
        private readonly PluginUserScopeInterface $userScope,
        private readonly DataAccessSecurityService $dataAccess,
        private readonly Connection $connection,
    ) {
    }

    /**
     * The participant a form write is made for.
     *
     * @param int|null $requested the `on_behalf_of_user_id` of the request (already read strictly), null when it carries none
     * @return int|null the participant; null when the request names none or names the signed-in person (the write is the person's own)
     *
     * @throws ServiceException 401 nobody is signed in
     * @throws UserNotManagedException 403 `user_not_managed` with `data.reason` `on_behalf_not_allowed`, `on_behalf_not_permitted` or `not_managed`
     * @throws ServiceException 404 `user_not_found` (the superuser named an id that is no user)
     */
    public function participantOf(?int $requested, FormWriteScope $scope): ?int
    {
        if ($requested === null) {
            return null;
        }

        $callerId = $this->userContext->getCurrentUser()?->getId();
        if ($callerId === null) {
            throw ServiceException::withText('authentication_required', 'Authentication required', Response::HTTP_UNAUTHORIZED);
        }

        if (!$scope->allowOnBehalf) {
            $this->refuse($callerId, $requested, $scope, self::REASON_NOT_ALLOWED);
        }
        if ($requested === $callerId) {
            return null;
        }
        if (!$this->holdings->holdsPermission($callerId, self::PERMISSION)) {
            $this->refuse($callerId, $requested, $scope, self::REASON_NOT_PERMITTED);
        }
        if (!$this->userScope->mayManage($callerId, $requested)) {
            $this->refuse($callerId, $requested, $scope, self::REASON_NOT_MANAGED);
        }
        if ($this->connection->fetchOne('SELECT 1 FROM users WHERE id = :id', ['id' => $requested]) === false) {
            throw new ServiceException('user_not_found', Response::HTTP_NOT_FOUND);
        }

        return $requested;
    }

    /**
     * Audit the refusal on the page of the request, then refuse.
     *
     * @return never
     */
    private function refuse(int $callerId, int $participantId, FormWriteScope $scope, string $reason): never
    {
        $this->dataAccess->auditRefusedRequest(
            $callerId,
            LookupService::RESOURCE_TYPES_PAGES,
            (int) $scope->page->getId(),
            $this->permissionBitOf($scope->operation),
            sprintf('Form write on behalf of user %d refused (%s): %s on section %d', $participantId, $reason, $scope->operation, (int) $scope->section->getId()),
        );

        throw new UserNotManagedException($callerId, $participantId, $reason);
    }

    private function permissionBitOf(string $operation): int
    {
        return match ($operation) {
            FormListGuard::OP_DELETE => DataAccessSecurityService::PERMISSION_DELETE,
            FormListGuard::OP_UPDATE => DataAccessSecurityService::PERMISSION_UPDATE,
            default => DataAccessSecurityService::PERMISSION_CREATE,
        };
    }
}

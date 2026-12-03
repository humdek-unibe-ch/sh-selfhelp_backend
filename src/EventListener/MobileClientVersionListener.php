<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\EventListener;

use App\Exception\ServiceException;
use App\Service\System\MobileClientVersionService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

final class MobileClientVersionListener implements EventSubscriberInterface
{
    private const CLIENT_TYPE = 'X-Client-Type';
    private const CLIENT_VERSION = 'X-Client-Version';
    private const CLIENT_UPDATE = 'X-Client-Update';

    public function __construct(private readonly MobileClientVersionService $versions) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 9],
            KernelEvents::EXCEPTION => ['onRoutingException', 1],
            KernelEvents::RESPONSE => ['onKernelResponse', -20],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $refusal = $this->refusal($event->getRequest());
        if ($refusal !== null) {
            throw $refusal;
        }
    }

    public function onRoutingException(ExceptionEvent $event): void
    {
        // The router can end request dispatch before the version listener runs.
        $cause = $event->getThrowable()->getPrevious();
        if (!$cause instanceof ResourceNotFoundException && !$cause instanceof MethodNotAllowedException) {
            return;
        }
        $refusal = $this->refusal($event->getRequest());
        if ($refusal !== null) {
            $event->setThrowable($refusal);
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/cms-api/')) {
            return;
        }

        $response = $event->getResponse();
        $response->setVary([self::CLIENT_TYPE, self::CLIENT_VERSION], false);
        if ($this->isMobile($request) && $this->versions->hasRecommendedUpdate($request->headers->get(self::CLIENT_VERSION))) {
            $response->headers->set(self::CLIENT_UPDATE, 'available');
        } else {
            $response->headers->remove(self::CLIENT_UPDATE);
        }
    }

    private function refusal(Request $request): ?ServiceException
    {
        if (!str_starts_with($request->getPathInfo(), '/cms-api/')
            || !$this->isMobile($request)
            || $request->isMethod('OPTIONS')
            || $this->isHealthRoute($request->attributes->get('_route'))
            || !$this->versions->requiresUpdate($request->headers->get(self::CLIENT_VERSION))) {
            return null;
        }

        $languageId = filter_var($request->query->all()['language_id'] ?? null, FILTER_VALIDATE_INT);
        return new ServiceException(
            MobileClientVersionService::ERROR_UPDATE_REQUIRED,
            Response::HTTP_UPGRADE_REQUIRED,
            $this->versions->getInfo($languageId === false ? null : $languageId),
        );
    }

    private function isHealthRoute(mixed $route): bool
    {
        return is_string($route) && preg_match('/\Ahealth(_v\d+)?\z/', $route) === 1;
    }

    private function isMobile(Request $request): bool
    {
        return strcasecmp($request->headers->get(self::CLIENT_TYPE, ''), 'mobile') === 0;
    }
}

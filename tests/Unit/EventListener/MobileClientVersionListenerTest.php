<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\EventListener\MobileClientVersionListener;
use App\Exception\ServiceException;
use App\Service\CMS\Frontend\PageService;
use App\Service\System\MobileAppTextService;
use App\Service\System\MobileClientVersionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class MobileClientVersionListenerTest extends TestCase
{
    private const API = '/cms-api/v1/languages';
    private const GERMAN = 1;
    /** The minimum and recommended mobile release of `config/services.yaml`. */
    private const MINIMUM = '0.3.0';

    /** The English texts of the update screens (wire name => text), as `config/texts/mobile.yaml` ships them. */
    private const ENGLISH_TEXTS = [
        'update_required_title' => 'Update required',
        'update_required_text' => 'Please update the app to continue.',
        'update_required_checking' => 'Checking for an update…',
        'update_required_store_button' => 'Open store',
        'update_required_try_again_button' => 'Try again',
        'update_available_title' => 'Update available',
        'update_available_text' => 'A new version of the app is available.',
        'update_available_store_button' => 'Open store',
        'update_available_dismiss_button' => 'Dismiss for this session',
    ];

    /** @return iterable<string, array{?string, bool}> */
    public static function versions(): iterable
    {
        yield 'missing' => [null, false];
        yield 'malformed' => ['abc', false];
        yield 'abbreviated' => ['0.3', false];
        yield 'build metadata' => ['0.3.0+build', false];
        yield 'leading zero' => ['00.3.0', false];
        yield 'prerelease leading zero' => ['0.3.1-rc.01', false];
        yield 'below floor' => ['0.2.9', false];
        yield 'prerelease before a final floor' => ['0.3.0-rc.1', false];
        yield 'floor' => ['0.3.0', true];
        yield 'newer patch' => ['0.3.1', true];
        yield 'newer major' => ['1.0.0', true];
    }

    #[DataProvider('versions')]
    public function testVersionFloor(?string $version, bool $accepted): void
    {
        $request = Request::create(self::API, server: ['HTTP_X_CLIENT_TYPE' => 'MOBILE']);
        if ($version !== null) {
            $request->headers->set('X-Client-Version', $version);
        }

        self::assertSame($accepted ? null : '0.3.0', $this->refusedMinimum($this->listener(), $request));
    }

    /**
     * The 426 carries the nine texts under their wire names in the requested language: the listener passes the query's
     * `language_id` to the text service (which reads the system texts `mobile.*`, {@see MobileAppTextService}).
     */
    public function testOutdatedClientGetsLocalizedTexts(): void
    {
        $request = Request::create(self::API . '?language_id=' . self::GERMAN, server: [
            'HTTP_X_CLIENT_TYPE' => 'mobile',
            'HTTP_X_CLIENT_VERSION' => '0.1.9',
        ]);

        try {
            $this->listener()->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
            self::fail('An outdated client is refused.');
        } catch (ServiceException $exception) {
            self::assertSame(Response::HTTP_UPGRADE_REQUIRED, $exception->getCode());
            self::assertSame('client_update_required', $exception->getMessage());
            $texts = $exception->getData()['texts'] ?? null;
            self::assertIsArray($texts);
            self::assertSame('Update nötig', $texts['update_required_title']);
            self::assertSame(array_keys(self::ENGLISH_TEXTS), array_keys($texts), 'All nine wire names, in order.');
        }
    }

    public function testCurrentClientPasses(): void
    {
        $request = Request::create(self::API . '?language_id=' . self::GERMAN, server: [
            'HTTP_X_CLIENT_TYPE' => 'mobile',
            'HTTP_X_CLIENT_VERSION' => '0.3.0',
        ]);

        self::assertNull($this->refusedMinimum($this->listener(), $request));
    }

    public function testOnlyMobileApiRequestsAreCheckedAndHealthAndPreflightStayReachable(): void
    {
        $listener = $this->listener(recommended: '0.4.0');
        $mobile = ['HTTP_X_CLIENT_TYPE' => 'mobile'];
        $healthV1 = Request::create('/cms-api/v1/health', server: $mobile);
        $healthV1->attributes->set('_route', 'health_v1');
        $healthV2 = Request::create('/cms-api/v2/health', server: $mobile);
        $healthV2->attributes->set('_route', 'health_v2');
        $healthBare = Request::create('/cms-api/v1/health', server: $mobile);
        $healthBare->attributes->set('_route', 'health');

        foreach ([
            $healthV1,
            $healthV2,
            $healthBare,
            Request::create(self::API, 'OPTIONS', server: $mobile),
            Request::create('/other/path', server: $mobile),
            Request::create(self::API, server: ['HTTP_X_CLIENT_TYPE' => 'web']),
            Request::create(self::API),
        ] as $request) {
            self::assertNull($this->refusedMinimum($listener, $request));
            self::assertNull($this->hint($listener, $request));
        }

        $lookalike = Request::create('/cms-api/v1/health-check', server: $mobile);
        $lookalike->attributes->set('_route', 'health_check_v1');
        self::assertSame('0.3.0', $this->refusedMinimum($listener, $lookalike));
        $other = Request::create(self::API, server: $mobile);
        $other->attributes->set('_route', 'languages_get');
        self::assertSame('0.3.0', $this->refusedMinimum($listener, $other));
    }

    public function testOverridesAreRaiseOnlyAndGarbageIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with('Ignoring malformed mobile app version override.', ['variable' => 'SELFHELP_MOBILE_APP_MINIMUM_VERSION']);
        $request = Request::create(self::API, server: [
            'HTTP_X_CLIENT_TYPE' => 'mobile',
            'HTTP_X_CLIENT_VERSION' => '0.3.5',
        ]);

        self::assertSame('0.4.0', $this->refusedMinimum($this->listener(minimum: '0.4.0'), $request));

        foreach ([$this->listener(minimum: '0.1.0'), $this->listener(minimum: 'garbage', logger: $logger)] as $listener) {
            self::assertNull($this->refusedMinimum($listener, $request));
            $request->headers->set('X-Client-Version', '0.2.9');
            self::assertSame('0.3.0', $this->refusedMinimum($listener, $request));
            $request->headers->set('X-Client-Version', '0.3.5');
        }
        self::assertNull($this->hint($this->listener(minimum: '0.3.5', recommended: '0.3.1'), $request));
    }

    public function testHintTracksTheRecommendedVersionIncludingNumericPrereleases(): void
    {
        $listener = $this->listener(recommended: '0.4.0-rc.10');
        $request = Request::create(self::API, server: ['HTTP_X_CLIENT_TYPE' => 'mobile']);

        foreach (['0.3.0', '0.4.0-rc.2', '0.4.0-rc.9'] as $version) {
            $request->headers->set('X-Client-Version', $version);
            self::assertSame('available', $this->hint($listener, $request));
        }
        foreach (['0.2.9', '0.4.0-rc.10', '0.4.0-rc.alpha', '0.4.0', '0.4.0-01'] as $version) {
            $request->headers->set('X-Client-Version', $version);
            self::assertNull($this->hint($listener, $request));
        }

        $request->headers->set('X-Client-Version', '0.3.0');
        foreach (['web', ''] as $clientType) {
            $request->headers->set('X-Client-Type', $clientType);
            self::assertNull($this->hint($listener, $request));
        }
    }

    private function listener(string $minimum = '', string $recommended = '', ?LoggerInterface $logger = null): MobileClientVersionListener
    {
        $texts = $this->createStub(MobileAppTextService::class);
        $texts->method('getTexts')->willReturnCallback(
            static fn (int $languageId): array => $languageId === self::GERMAN
                ? ['update_required_title' => 'Update nötig'] + self::ENGLISH_TEXTS
                : self::ENGLISH_TEXTS,
        );
        $pages = $this->createStub(PageService::class);
        $pages->method('determineLanguageId')->willReturnCallback(static fn (?int $languageId): int => $languageId ?? 2);

        return new MobileClientVersionListener(new MobileClientVersionService(
            self::MINIMUM, self::MINIMUM, $minimum, $recommended,
            $texts, $pages, $logger ?? new NullLogger(),
        ));
    }

    private function refusedMinimum(MobileClientVersionListener $listener, Request $request): ?string
    {
        try {
            $listener->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
        } catch (ServiceException $exception) {
            self::assertSame(Response::HTTP_UPGRADE_REQUIRED, $exception->getCode());
            self::assertSame('client_update_required', $exception->getMessage());
            $minimum = $exception->getData()['minimum_version'] ?? null;
            self::assertIsString($minimum);

            return $minimum;
        }

        return null;
    }

    private function hint(MobileClientVersionListener $listener, Request $request): ?string
    {
        $response = new Response();
        $listener->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response->headers->get('X-Client-Update');
    }
}

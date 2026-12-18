<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Http;

use App\Http\RequestContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The request context hands services the plain values of the current request (rule 1.4b) and answers "none"
 * outside a request: the token payload, the client address (behind a trusted proxy the forwarded one), the
 * client-type and referrer headers, the user agent and the path without its query.
 */
final class RequestContextTest extends TestCase
{
    /** @var list<string> */
    private array $trustedProxies = [];

    protected function setUp(): void
    {
        // Request keeps the trusted proxies in a process-wide static.
        $this->trustedProxies = array_values(Request::getTrustedProxies());
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        // So are the trusted hosts, which a kernel of an earlier test may have set.
        Request::setTrustedHosts([]);
    }

    protected function tearDown(): void
    {
        // The framework's default header set; a booting kernel sets its own again.
        Request::setTrustedProxies(
            $this->trustedProxies,
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO
        );
    }

    public function testWithoutARequestEveryValueIsNone(): void
    {
        $context = new RequestContext(new RequestStack());

        self::assertFalse($context->hasRequest());
        self::assertNull($context->tokenPayload());
        self::assertNull($context->impersonatorUserId());
        self::assertNull($context->method());
        self::assertNull($context->path());
        self::assertNull($context->pathInfo());
        self::assertNull($context->host());
        self::assertNull($context->body());
        self::assertNull($context->clientAddress());
        self::assertNull($context->userAgent());
        self::assertNull($context->clientType());
        self::assertNull($context->clientVersion());
        self::assertNull($context->referrerHost());
    }

    public function testAnswersTheValuesOfTheCurrentRequest(): void
    {
        $payload = ['sub' => '3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00', 'impersonation' => true, 'act' => ['sub' => '4a2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b01']];
        $request = Request::create(
            '/app/index.php/cms-api/v1/pages/home?guest_key=qa-secret',
            'POST',
            [],
            [],
            [],
            [
                'SCRIPT_NAME' => '/app/index.php',
                'SCRIPT_FILENAME' => '/var/www/app/index.php',
                'REMOTE_ADDR' => '203.0.113.7',
                'HTTP_USER_AGENT' => 'QaAgent/1.0',
                'HTTP_X_CLIENT_TYPE' => 'mobile',
                'HTTP_X_CLIENT_VERSION' => '0.1.0',
                'HTTP_X_REFERRER_HOST' => 'qa-search.example',
                'HTTP_HOST' => 'api.tpfwb.test',
            ],
            '{"qa":"body"}',
        );
        $request->attributes->set(RequestContext::TOKEN_PAYLOAD_ATTRIBUTE, $payload);
        $request->attributes->set(RequestContext::IMPERSONATOR_ID_ATTRIBUTE, 9);

        $context = $this->contextOf($request);

        self::assertTrue($context->hasRequest());
        self::assertSame($payload, $context->tokenPayload());
        self::assertSame(9, $context->impersonatorUserId());
        self::assertSame('POST', $context->method());
        self::assertSame('/app/index.php/cms-api/v1/pages/home', $context->path(), 'Base URL and path, never the query string.');
        self::assertSame('/cms-api/v1/pages/home', $context->pathInfo());
        self::assertSame('api.tpfwb.test', $context->host());
        self::assertSame('{"qa":"body"}', $context->body());
        self::assertSame('203.0.113.7', $context->clientAddress());
        self::assertSame('QaAgent/1.0', $context->userAgent());
        self::assertSame('mobile', $context->clientType());
        self::assertSame('0.1.0', $context->clientVersion());
        self::assertSame('qa-search.example', $context->referrerHost());
    }

    public function testAMissingHeaderAndAMissingTokenAreNone(): void
    {
        $context = $this->contextOf(Request::create('/cms-api/v1/pages/home'));

        self::assertTrue($context->hasRequest());
        self::assertNull($context->tokenPayload(), 'The token authenticator never ran.');
        self::assertNull($context->clientType());
        self::assertNull($context->clientVersion());
        self::assertNull($context->referrerHost());
    }

    public function testATokenAttributeThatIsNotAnArrayIsNone(): void
    {
        $request = Request::create('/cms-api/v1/pages/home');
        $request->attributes->set(RequestContext::TOKEN_PAYLOAD_ATTRIBUTE, 'not-a-payload');

        self::assertNull($this->contextOf($request)->tokenPayload());
    }

    public function testBehindATrustedProxyTheClientAddressIsTheForwardedOne(): void
    {
        Request::setTrustedProxies(['10.0.0.0/8'], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/cms-api/v1/pages/home', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.5',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        ]);

        self::assertSame('203.0.113.9', $this->contextOf($request)->clientAddress());
    }

    public function testAForwardingHeaderOfAnUntrustedPeerIsIgnored(): void
    {
        Request::setTrustedProxies(['10.0.0.0/8'], Request::HEADER_X_FORWARDED_FOR);
        $request = Request::create('/cms-api/v1/pages/home', 'GET', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.20',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        ]);

        self::assertSame('198.51.100.20', $this->contextOf($request)->clientAddress());
    }

    public function testItReadsTheCurrentRequestOfTheStack(): void
    {
        $stack = new RequestStack();
        $context = new RequestContext($stack);

        $main = Request::create('/cms-api/v1/main', 'GET', [], [], [], ['HTTP_X_CLIENT_TYPE' => 'web']);
        $sub = Request::create('/cms-api/v1/sub', 'GET', [], [], [], ['HTTP_X_CLIENT_TYPE' => 'mobile']);
        $stack->push($main);
        $stack->push($sub);

        self::assertSame('/cms-api/v1/sub', $context->pathInfo(), 'The current (innermost) request answers.');
        self::assertSame('mobile', $context->clientType());

        $stack->pop();
        self::assertSame('/cms-api/v1/main', $context->pathInfo());
        self::assertSame('web', $context->clientType());

        $stack->pop();
        self::assertFalse($context->hasRequest(), 'Nothing left on the stack: no request.');
        self::assertNull($context->pathInfo());
    }

    private function contextOf(Request $request): RequestContext
    {
        $stack = new RequestStack();
        $stack->push($request);

        return new RequestContext($stack);
    }
}
